<?php

namespace App\Services\Migration;

use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Guardian;
use App\Models\JournalEntry;
use App\Models\MarksSubmission;
use App\Models\NurseryAssessment;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\Setting;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\BudgetLineTemplate;
use App\Services\NurseryAssessmentService;
use App\Services\TermResultCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Before a school stops using its old books: is everything here, and do the
 * figures agree with the school's own? Each check says what it found, whether
 * that is right, and where to put it right. The figures are what the head and
 * the bursar compare with their registers and cash books before signing.
 *
 * A school can join in any term: every term of this year that is over must
 * have its marks (sequence by sequence) and its results here, or the year's
 * averages at the end will be wrong.
 */
class GoLiveCheck
{
    public const SIGNED = 'go_live_signed_off';

    public function __construct(private MarkSheetImport $sheets, private TermResultCalculator $results) {}

    /** @return \Illuminate\Support\Collection<int, Term> the terms of this year that are over */
    public function earlierTerms(): \Illuminate\Support\Collection
    {
        $now = Term::current();

        return $now ? Term::where('term_number', '<', $now->term_number)->orderBy('term_number')->get() : collect();
    }

    /**
     * For each earlier term and class: the sheets expected, those here, those
     * approved, and whether results are worked out. Nursery classes count
     * children rated instead.
     *
     * @return list<array{term: Term, class: ClassSection, nursery: bool, pupils: int, expected: int, here: int, approved: int, results: int}>
     */
    public function termWork(int $sessionId): array
    {
        $rows = [];
        $classes = ClassSection::with('form')->orderBy('name')->get();
        foreach ($this->earlierTerms() as $term) {
            foreach ($classes as $class) {
                $pupils = $this->sheets->pupils($class, $term, $sessionId);
                if ($pupils->isEmpty()) {
                    continue;
                }
                $places = StudentEnrollment::where('academic_session_id', $sessionId)->where('term_id', $term->id)->where('class_section_id', $class->id)->pluck('id');
                $nursery = NurseryAssessmentService::isNursery($class->form);
                if ($nursery) {
                    $rated = NurseryAssessment::where('term_id', $term->id)->whereIn('student_enrollment_id', $places)->distinct()->count('student_enrollment_id');
                    $rows[] = ['term' => $term, 'class' => $class, 'nursery' => true, 'pupils' => $pupils->count(), 'expected' => $pupils->count(), 'here' => $rated, 'approved' => $rated,
                        'results' => TermResult::where('term_id', $term->id)->whereIn('student_enrollment_id', $places)->count()];

                    continue;
                }
                $sequences = $this->results->sequencesFor($class->form_id, $term->id)->pluck('id');
                $subjects = $this->sheets->subjects($class)->pluck('id');
                $sheets = MarksSubmission::forSession($sessionId)->where('class_section_id', $class->id)->whereIn('sequence_id', $sequences)->whereIn('subject_id', $subjects)->get();
                $rows[] = ['term' => $term, 'class' => $class, 'nursery' => false, 'pupils' => $pupils->count(),
                    'expected' => $sequences->count() * $subjects->count(),
                    'here' => $sheets->whereIn('status', ['submitted', 'approved', 'published'])->count(),
                    'approved' => $sheets->whereIn('status', ['approved', 'published'])->count(),
                    'results' => TermResult::where('term_id', $term->id)->whereIn('student_enrollment_id', $places)->count()];
            }
        }

        return $rows;
    }

    /** The figures the school compares with its own books. */
    public function figures(int $sessionId): array
    {
        $now = Term::current();
        $roll = StudentEnrollment::query()->where('student_enrollments.academic_session_id', $sessionId)->where('student_enrollments.status', 'active')
            ->when($now, fn ($q) => $q->where('student_enrollments.term_id', $now->id));
        $byClass = (clone $roll)->join('class_sections', 'class_sections.id', '=', 'student_enrollments.class_section_id')
            ->join('students', 'students.id', '=', 'student_enrollments.student_id')
            ->groupBy('class_sections.id', 'class_sections.name')->orderBy('class_sections.name')
            ->selectRaw("class_sections.name as class, count(*) as pupils, sum(case when students.gender = 'male' then 1 else 0 end) as boys, sum(case when students.gender = 'female' then 1 else 0 end) as girls")
            ->get();
        $fees = StudentFee::query()->join('student_enrollments', 'student_enrollments.id', '=', 'student_fees.student_enrollment_id')
            ->where('student_enrollments.academic_session_id', $sessionId);
        $prior = Payment::where('payment_method', 'prior_system')->where('verification_status', 'verified')
            ->whereHas('enrollment', fn ($q) => $q->where('academic_session_id', $sessionId));
        $earlierYears = StudentFee::query()->join('student_enrollments', 'student_enrollments.id', '=', 'student_fees.student_enrollment_id')
            ->where('student_enrollments.academic_session_id', '!=', $sessionId)->where('student_fees.balance', '>', 0);

        return [
            'classes' => $byClass,
            'pupils' => (int) $byClass->sum('pupils'), 'boys' => (int) $byClass->sum('boys'), 'girls' => (int) $byClass->sum('girls'),
            'expected' => (float) (clone $fees)->sum('student_fees.net_amount'),
            'paid' => (float) (clone $fees)->sum('student_fees.paid_amount'),
            'owed' => (float) (clone $fees)->sum('student_fees.balance'),
            'prior_count' => (clone $prior)->count(), 'prior_total' => (float) (clone $prior)->sum('amount'),
            'earlier_owed' => (float) $earlierYears->sum('student_fees.balance'),
            'staff' => User::where('is_active', true)->whereHas('roles', fn ($q) => $q->whereNotIn('name', ['super_admin']))->count(),
            'cash' => PaymentAccount::get()->sum(fn ($a) => (float) $a->current_balance),
        ];
    }

    /**
     * @return list<array{key: string, label: string, state: string, detail: string, route: ?string}> state: ok | warn | todo
     */
    public function checks(): array
    {
        $session = AcademicSession::current();
        $term = Term::current();
        $out = [];
        $add = function (string $key, string $label, string $state, string $detail, ?string $route = null) use (&$out) {
            $out[] = compact('key', 'label', 'state', 'detail', 'route');
        };

        $add('year', __('School year and term'), $session && $term ? 'ok' : 'todo',
            $session && $term ? __(':year, :term', ['year' => $session->name, 'term' => $term->name]) : __('Set the current school year and term.'), 'admin.terms.index');
        if (! $session || ! $term) {
            return $out;
        }

        $classes = ClassSection::count();
        $add('classes', __('Classes'), $classes ? 'ok' : 'todo', trans_choice('{0} No classes yet.|{1} 1 class.|[2,*] :count classes.', $classes, ['count' => $classes]), 'admin.class-sections.index');

        $onRoll = StudentEnrollment::where('academic_session_id', $session->id)->where('term_id', $term->id)->where('status', 'active');
        $pupils = (clone $onRoll)->count();
        $empty = ClassSection::whereNotIn('id', (clone $onRoll)->select('class_section_id'))->count();
        $add('pupils', __('Pupils on the roll this term'), $pupils === 0 ? 'todo' : ($empty ? 'warn' : 'ok'),
            trans_choice('{0} No pupils yet.|{1} 1 pupil.|[2,*] :count pupils.', $pupils, ['count' => $pupils])
            .($empty ? ' '.trans_choice('{1} 1 class has nobody in it.|[2,*] :count classes have nobody in them.', $empty, ['count' => $empty]) : ''), 'admin.bulk-upload.index');

        $noParent = DB::table('students')->whereIn('id', (clone $onRoll)->select('student_id'))->whereNull('guardian_id')
            ->whereNotExists(fn ($q) => $q->from('guardian_student')->whereColumn('guardian_student.student_id', 'students.id'))->count();
        $add('parents', __('A parent for every pupil'), $noParent ? 'warn' : 'ok',
            $noParent ? trans_choice('{1} 1 pupil has no parent or guardian.|[2,*] :count pupils have no parent or guardian.', $noParent, ['count' => $noParent]) : __('Every pupil has someone to call.'), 'admin.students.index');

        $unbilled = (clone $onRoll)->whereDoesntHave('fees')->count();
        $add('fees', __('Fees billed'), $pupils && ! $unbilled ? 'ok' : ($unbilled ? 'warn' : 'todo'),
            $unbilled ? trans_choice('{1} 1 pupil has no fees: set the class fees.|[2,*] :count pupils have no fees: set the class fees.', $unbilled, ['count' => $unbilled]) : __('Every pupil has their fees.'), 'admin.fee-structures.index');

        $prior = Payment::where('payment_method', 'prior_system')->whereHas('enrollment', fn ($q) => $q->where('academic_session_id', $session->id))->count();
        $add('prior', __('Fees paid before the switch'), $prior ? 'ok' : 'warn',
            $prior ? trans_choice('{1} 1 old receipt recorded.|[2,*] :count old receipts recorded.', $prior, ['count' => $prior]) : __('None recorded. If parents have paid anything this year, record it, or they will be asked again.'), 'admin.prior-payments.index');

        $unfiled = app(BudgetLineTemplate::class)->unfiled()->count();
        $add('budget', __('Kinds of fee, income and expense filed under the budget'), $unfiled ? 'warn' : 'ok',
            $unfiled ? trans_choice('{1} 1 kind is not filed under a budget line.|[2,*] :count kinds are not filed under a budget line.', $unfiled, ['count' => $unfiled]) : __('Every kind is filed under its budget line.'), 'admin.budget-line.index');

        foreach ($this->earlierTerms() as $t) {
            $rows = collect($this->termWork($session->id))->filter(fn ($r) => $r['term']->id === $t->id);
            $missing = $rows->sum(fn ($r) => max(0, $r['expected'] - $r['here']));
            $unapproved = $rows->sum(fn ($r) => max(0, $r['here'] - $r['approved']));
            $noResults = $rows->filter(fn ($r) => $r['results'] === 0)->count();
            $state = $rows->isEmpty() || $missing ? 'todo' : ($unapproved || $noResults ? 'warn' : 'ok');
            $detail = match (true) {
                $rows->isEmpty() => __('Nothing yet: import each class\'s mark sheets, sequence by sequence.'),
                $missing > 0 => trans_choice('{1} 1 mark sheet is still missing.|[2,*] :count mark sheets are still missing.', $missing, ['count' => $missing]),
                $unapproved > 0 => trans_choice('{1} 1 sheet waits to be checked and approved.|[2,*] :count sheets wait to be checked and approved.', $unapproved, ['count' => $unapproved]),
                $noResults > 0 => trans_choice('{1} 1 class has no results yet: work them out.|[2,*] :count classes have no results yet: work them out.', $noResults, ['count' => $noResults]),
                default => __('Every class has its marks and results.'),
            };
            $add('term-'.$t->id, __(':term: marks and results', ['term' => $t->name]), $state, $detail, 'admin.data-migration.marks');
        }

        $teachers = User::where('is_active', true)->whereHas('roles', fn ($q) => $q->where('name', 'teacher'))->count();
        $add('staff', __('Staff'), $teachers ? 'ok' : 'todo', trans_choice('{0} No teachers yet.|{1} 1 teacher.|[2,*] :count teachers.', $teachers, ['count' => $teachers]), 'admin.data-migration.staff');

        $untaught = ClassSection::whereDoesntHave('teacherAssignments')->count();
        $add('teaching', __('Who teaches what'), $untaught ? 'warn' : 'ok',
            $untaught ? trans_choice('{1} 1 class has no teacher for any subject.|[2,*] :count classes have no teacher for any subject.', $untaught, ['count' => $untaught]) : __('Every class has its teachers.'), 'admin.teaching-assignments.index');

        $guardians = Guardian::count();
        $reached = Guardian::where(fn ($q) => $q->whereNotNull('password')->orWhere(fn ($q) => $q->whereNotNull('invite_token')->where('invite_expires_at', '>', now())))->count();
        $add('logins', __('Parent logins'), $guardians && $reached === $guardians ? 'ok' : 'warn',
            __(':reached of :all parents have a login or a slip waiting.', ['reached' => $reached, 'all' => $guardians]), 'admin.data-migration.parents');

        $accounts = PaymentAccount::count();
        $linked = PaymentAccount::whereNotNull('chart_of_account_id')->count();
        $add('accounts', __('Cash boxes and banks'), ! $accounts ? 'todo' : ($linked < $accounts ? 'warn' : 'ok'),
            $accounts ? __(':linked of :all are linked to their ledger account.', ['linked' => $linked, 'all' => $accounts]) : __('Add the school\'s cash boxes and bank accounts.'), 'admin.payment-account.index');

        $opening = JournalEntry::where('journal_type', 'opening')->where('is_posted', true)->exists();
        $add('opening', __('Opening balances in the ledger'), $opening ? 'ok' : 'warn',
            $opening ? __('An opening entry is posted.') : __('The accountant posts one opening entry: the cash and bank on the day, money owed to and by the school.'), 'admin.journal-entries.create');

        return $out;
    }

    /** @return array{by: ?string, at: ?string, note: ?string, figures: array}|null */
    public static function signed(): ?array
    {
        $raw = Setting::get(self::SIGNED);

        return $raw ? (is_array($raw) ? $raw : json_decode((string) $raw, true)) : null;
    }

    public function signOff(int $sessionId, string $note, User $by): void
    {
        $f = $this->figures($sessionId);
        unset($f['classes']);
        $record = ['by' => $by->full_name ?: trim($by->first_name.' '.$by->last_name), 'by_id' => $by->id, 'at' => now()->toDateTimeString(), 'note' => $note, 'figures' => $f];
        Setting::put(self::SIGNED, json_encode($record), 'migration');
        \App\Models\AuditLog::log('went_live', AcademicSession::class, $sessionId, null, $record);
    }
}
