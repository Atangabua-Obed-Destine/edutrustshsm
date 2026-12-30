<?php

namespace App\Services\Activity;

use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\BankReconciliation;
use App\Models\Budget;
use App\Models\ClassCouncil;
use App\Models\ClassSection;
use App\Models\FeeDiscountRequest;
use App\Models\JournalEntry;
use App\Models\Leave;
use App\Models\MarksEntryDeadline;
use App\Models\MarksSubmission;
use App\Models\ParentPaymentSubmission;
use App\Models\Payroll;
use App\Models\RecordedSheet;
use App\Models\RecurringJournalEntry;
use App\Models\StudentCreditRefund;
use App\Models\StudentEnrollment;
use App\Models\SupplierBill;
use App\Models\Term;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppMessage;
use App\Services\TeacherSubjects;
use App\Services\TeachingScope;
use App\Support\LevelContext;
use App\Support\ScreenAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What a member of staff has waiting: the queues their role lets them act on,
 * their own classes and their own unfinished things. Each queue is shown only
 * to someone who holds the right its action needs and can open its screen, so
 * nobody is told of work they cannot do.
 */
class StaffActivity
{
    /** A date this near needs the person now; the last two days, urgently. */
    public const SOON_DAYS = 7;
    public const IMMINENT_DAYS = 2;

    /** After a date has passed it is spoken of this long. */
    public const OLD_DAYS = 14;

    /** What takes many questions to the database, and moves slowly, is kept this long. */
    private const SLOW_SECONDS = 300;

    private const SOURCES = [
        'marks', 'leftOpen', 'marksDeadlines', 'teachingGaps', 'applications', 'marksToApprove', 'pastYears', 'receipts',
        'discounts', 'refunds', 'bills', 'leave', 'payroll', 'budgets', 'journal', 'recurring', 'supplierBills', 'reconciliations',
        'councils', 'registers', 'whatsapp', 'today', 'notices',
    ];

    public function items(User $user): array
    {
        return Activity::gather($this, self::SOURCES, fn (string $source) => $this->{$source}($user));
    }

    /** Shortcuts in the bubble's footer: the person's own screens. */
    public function links(User $user): array
    {
        $links = [];
        if (ScreenAccess::may($user, 'admin.dashboard')) {
            $links[] = [route('admin.dashboard'), 'home', __('Dashboard')];
        }
        if ($user->isTeacher() && ScreenAccess::may($user, 'admin.marks.index')) {
            $links[] = [route('admin.marks.index'), 'pencil', __('Marks Entry')];
        }
        if (setting('payroll.staff_payslips_enabled', false)) {
            $links[] = [route('admin.my-payslips.index'), 'cash', __('My payslips')];
        }
        $links[] = [route('account.show'), 'user', __('My account')];

        return $links;
    }

    /** Holds the right, and the screen opens to them. */
    private function may(User $user, string $right, string $screen): bool
    {
        return $user->can($right) && ScreenAccess::may($user, $screen);
    }

    /* ------------------------------------------------------------ whatsapp */

    /** Lists nobody let go yet, and what parents wrote back. */
    protected function whatsapp(User $user): array
    {
        if (! $this->may($user, 'whatsapp.send', 'admin.whatsapp.index')) {
            return [];
        }
        $items = [];
        $lists = WhatsAppBatch::toCheck()->withCount('messages')->orderBy('id')->get();
        if ($n = $lists->count()) {
            $people = $lists->sum('messages_count');
            $items[] = Activity::item('whatsapp_lists', 'now', 'megaphone', '#0f7a41',
                trans_choice('{1} 1 WhatsApp list to check|[2,*] :count WhatsApp lists to check', $n, ['count' => $n]),
                $n === 1 ? $lists[0]->title : trans_choice('{1} 1 message|[2,*] :count messages', $people, ['count' => $people]),
                __('Check'), $n === 1 ? route('admin.whatsapp.batch', $lists[0]) : route('admin.whatsapp.index'), $n);
        }
        $replies = WhatsAppMessage::where('direction', 'in')->where('kind', 'reply')->whereNull('seen_at')->latest('id')->get();
        if ($n = $replies->count()) {
            $items[] = Activity::item('whatsapp_replies', 'now', 'megaphone', '#0f7a41',
                trans_choice('{1} 1 person wrote back on WhatsApp|[2,*] :count people wrote back on WhatsApp', $n, ['count' => $n]),
                trim($replies[0]->personName().': '.\Illuminate\Support\Str::limit($replies[0]->body, 60), ': '), __('Read'), route('admin.whatsapp.index').'#replies', $n);
        }

        return $items;
    }

    /* ------------------------------------------------------------ teaching */

    /** The teacher's own mark sheets: sent back, due by a date, or started and not sent in. */
    protected function marks(User $user): array
    {
        $session = AcademicSession::current();
        $term = Term::current();
        if (! $session || ! $term || ! $this->may($user, 'marks-entry.enter', 'admin.marks.index')) {
            return [];
        }

        $cards = app(TeacherSubjects::class)->cards($user, $session, $term)->filter(fn ($c) => $c['pupils'] > 0);
        $items = [];

        $sheets = $cards->where('nursery', false)->flatMap(fn ($card) => array_map(
            fn ($cell) => $cell + ['name' => $card['section']->name.' '.$card['subject']->name], $card['sequences']));

        $back = $sheets->where('status', 'returned');
        if ($back->isNotEmpty()) {
            $items[] = Activity::item('marks_back', 'now', 'pencil', '#d92d20',
                trans_choice('{1} 1 mark sheet sent back to you|[2,*] :count mark sheets sent back to you', $back->count(), ['count' => $back->count()]),
                $this->names($back->pluck('name')), __('Correct'), $back->first()['url'], $back->count(), __('Marks sent back'));
        }

        $deadlines = MarksEntryDeadline::where('academic_session_id', $session->id)->get()->keyBy('sequence_id');
        $undated = false;
        foreach ($sheets->whereIn('status', ['none', 'draft'])->groupBy(fn ($s) => $s['sequence']->id) as $sequenceId => $left) {
            $n = $left->count();
            $title = ['count' => $n, 'title' => $left->first()['sequence']->name];
            $drafts = $left->where('status', 'draft')->count();
            $started = trans_choice('{0} |{1} 1 started|[2,*] :count started', $drafts, ['count' => $drafts]);
            $deadline = $deadlines->get($sequenceId);

            // No date was set: only the sequence they are at, and gently.
            if ($deadline === null) {
                if (! $undated) {
                    $items[] = Activity::item('marks_open_'.$sequenceId, $drafts ? 'unfinished' : 'remind', 'pencil', '#475467',
                        trans_choice('{1} :title marks: 1 sheet to send in|[2,*] :title marks: :count sheets to send in', $n, $title),
                        $drafts ? $started : $this->names($left->pluck('name')),
                        __('Enter marks'), ($left->firstWhere('status', 'draft') ?? $left->first())['url'], $n, null, ! $drafts);
                }
                $undated = true;

                continue;
            }

            $days = $this->daysTo($deadline->closes_on);
            if ($days < -self::OLD_DAYS) {
                continue;   // old news, left to the office
            }
            // Closed for everyone but those who may move the date.
            if ($days < 0 && ! $user->can('results-control.deadline')) {
                $items[] = Activity::item('marks_closed_'.$deadline->id, 'now', 'calendar', '#d92d20',
                    trans_choice('{1} :title marks closed: 1 sheet not sent in|[2,*] :title marks closed: :count sheets not sent in', $n, $title),
                    $this->names($left->pluck('name')).' · '.__('ask the principal or deputy for more time'), __('See'), $left->first()['url'], $n, null, true);

                continue;
            }

            $near = $days <= self::SOON_DAYS;
            $items[] = Activity::item('marks_due_'.$deadline->id, $near ? 'now' : 'remind', 'pencil', $days <= self::IMMINENT_DAYS ? '#d92d20' : '#b54708',
                trans_choice('{1} :title marks: 1 sheet to send in|[2,*] :title marks: :count sheets to send in', $n, $title),
                __('By :date, :left', ['date' => $deadline->closes_on->format('d/m'), 'left' => $this->inWords($days)]).' · '.($drafts ? $started : $this->names($left->pluck('name'))),
                __('Enter marks'), $left->first()['url'], $n, $near ? __('Marks due soon') : null, ! $near);
        }

        foreach ($cards->where('nursery', true)->where('done', false) as $card) {
            $items[] = Activity::item('nursery_'.$card['section']->id, $card['sheets_done'] ? 'unfinished' : 'remind', 'clipboard', '#7c3aed',
                __('Assessment of :class', ['class' => $card['section']->name]),
                __(':done of :total children assessed this term', ['done' => $card['sheets_done'], 'total' => $card['pupils']]),
                __('Open'), route('admin.nursery.index'), null, null, ! $card['sheets_done']);
        }

        return $items;
    }

    /** Sheets of an earlier term that never reached the head. */
    protected function leftOpen(User $user): array
    {
        if (! $this->may($user, 'marks-entry.enter', 'admin.marks.index')) {
            return [];
        }
        $left = $this->slowly('left:'.$user->id, fn () => app(TeacherSubjects::class)->leftOpen($user, AcademicSession::current(), Term::current())
            ->map(fn ($s) => ['name' => $s['class'].' '.$s['subject'], 'url' => $s['url']])->values()->all());

        return $left === [] ? [] : [Activity::item('marks_left', 'unfinished', 'pencil', '#b54708',
            trans_choice('{1} :count sheet of an earlier term is not finished|[2,*] :count sheets of an earlier term are not finished', count($left), ['count' => count($left)]),
            $this->names(collect($left)->pluck('name')), __('Open'), $left[0]['url'], count($left))];
    }

    /** For whoever sets the dates for marks: how many sheets are in, as a date comes near and just after. */
    protected function marksDeadlines(User $user): array
    {
        $session = AcademicSession::current();
        $screen = $this->firstOpen($user, ['admin.exam-publishing.index', 'admin.sequences.index']);
        if (! $session || ! $screen || ! $user->can('results-control.deadline')) {
            return [];
        }

        $items = [];
        $near = MarksEntryDeadline::with('sequence')->where('academic_session_id', $session->id)
            ->whereDate('closes_on', '>=', today()->subDays(self::OLD_DAYS))->whereDate('closes_on', '<=', today()->addDays(self::SOON_DAYS))
            ->orderBy('closes_on')->get();
        foreach ($near as $deadline) {
            [$done, $total] = $this->sheets($session, (int) $deadline->sequence_id);
            if ($total === 0 || $done >= $total) {
                continue;
            }
            $days = $this->daysTo($deadline->closes_on);
            $items[] = Activity::item('marks_deadline_'.$deadline->id, 'progress', 'calendar', '#0e7490',
                __(':title marks: :done of :total sheets in', ['title' => $deadline->sequence?->name, 'done' => $done, 'total' => $total]),
                $days < 0 ? __('Closed on :date', ['date' => $deadline->closes_on->format('d/m')])
                    : __('By :date, :left', ['date' => $deadline->closes_on->format('d/m'), 'left' => $this->inWords($days)]),
                __('See who'), route($screen));
        }

        return $items;
    }

    /**
     * Mark sheets of a sequence sent in, and expected: every subject the
     * pupils of each class take, in the classes that sit it.
     *
     * @return array{0: int, 1: int}
     */
    private function sheets(AcademicSession $session, int $sequenceId): array
    {
        $sits = DB::table('form_sequence')->where('sequence_id', $sequenceId)->pluck('term_id', 'form_id');
        $classes = ClassSection::with('form')->where('is_active', true)->whereIn('form_id', $sits->keys())
            ->whereHas('form', fn ($q) => $q->where('level', '!=', 'nursery'))
            ->whereIn('id', StudentEnrollment::onRoll($session->id)->pluck('student_enrollments.class_section_id')->unique())->get();
        $taken = DB::table('student_subjects as ss')->join('student_enrollments as se', 'se.id', '=', 'ss.student_enrollment_id')
            ->where('se.academic_session_id', $session->id)->whereIn('se.status', StudentEnrollment::YEAR_ROLL_STATUSES)
            ->whereIn('se.term_id', $sits->filter()->unique()->values())->whereIn('se.class_section_id', $classes->pluck('id'))
            ->selectRaw('se.class_section_id, COUNT(DISTINCT ss.subject_id) as n')->groupBy('se.class_section_id')->pluck('n', 'se.class_section_id');
        $in = MarksSubmission::forSession($session->id)->where('sequence_id', $sequenceId)->whereIn('class_section_id', $classes->pluck('id'))
            ->whereIn('status', ['submitted', 'approved', 'published'])->selectRaw('class_section_id, COUNT(DISTINCT subject_id) as n')
            ->groupBy('class_section_id')->pluck('n', 'class_section_id');

        $done = $total = 0;
        foreach ($classes as $class) {
            $expected = (int) ($taken[$class->id] ?? $class->curriculum()->count());
            $total += $expected;
            $done += min($expected, (int) ($in[$class->id] ?? 0));
        }

        return [$done, $total];
    }

    /** Classes whose marks nobody can enter: the teacher has to be found before the date. */
    protected function teachingGaps(User $user): array
    {
        $session = AcademicSession::current();
        if (! $session || ! $this->may($user, 'class-section.edit', 'admin.teaching-assignments.index')) {
            return [];
        }
        $n = $this->slowly('gaps:'.$session->id.':'.LevelContext::current(), fn () => app(TeachingScope::class)->withGaps(
            ClassSection::with('form')->where('is_active', true)->whereHas('form', fn ($q) => $q->forCurrentLevel()->where('is_active', true))->get(), $session)->count());

        return $n ? [Activity::item('teaching_gaps', 'progress', 'user-add', '#b45309',
            trans_choice('{1} 1 class has marks nobody is named to enter|[2,*] :count classes have marks nobody is named to enter', $n, ['count' => $n]),
            __('A subject with no teacher, or no class teacher'), __('Add teachers'), route('admin.teaching-assignments.index'))] : [];
    }

    /** The class teacher's register of today, on a school day. */
    protected function registers(User $user): array
    {
        $session = AcademicSession::current();
        $schoolDay = $session && today()->isWeekday() && now()->hour >= 7
            && (! $session->start_date || today()->gte($session->start_date)) && (! $session->end_date || today()->lte($session->end_date));
        if (! $schoolDay || ! $this->may($user, 'attendance.mark', 'admin.attendance.index')) {
            return [];
        }

        $items = [];
        foreach (ClassSection::whereIn('id', app(TeachingScope::class)->classTeacherOf($user) ?: [0])->orderBy('name')->get() as $class) {
            $taken = Attendance::whereDate('date', today())->whereHas('enrollment', fn ($q) => $q
                ->where('class_section_id', $class->id)->where('academic_session_id', $session->id))->exists();
            if ($taken || ! StudentEnrollment::where('class_section_id', $class->id)->onRoll($session->id)->exists()) {
                continue;
            }
            $items[] = Activity::item('register_'.$class->id, 'remind', 'clipboard', '#b54708', __('The register of :class is not taken', ['class' => $class->name]),
                __('Today, :date', ['date' => format_date(today())]), __('Take it'),
                route('admin.attendance.index', ['class_section_id' => $class->id, 'date' => today()->toDateString()]), null, null, true);
        }

        return $items;
    }

    /** The teacher's periods of today, and the next one. */
    protected function today(User $user): array
    {
        $session = AcademicSession::current();
        if (! $session || ! ScreenAccess::may($user, 'admin.timetable.teacher-schedule')) {
            return [];
        }
        $start = fn (TimetableEntry $e) => substr((string) ($e->start_time ?? $e->slot?->start_time), 0, 5);
        $periods = TimetableEntry::with(['subject', 'classSection', 'room', 'slot'])->where('teacher_id', $user->id)
            ->where('academic_session_id', $session->id)->where('day_of_week', strtolower(now()->englishDayOfWeek))->get()->sortBy($start)->values();
        if ($periods->isEmpty()) {
            return [];
        }
        $next = $periods->first(fn ($e) => $start($e) > now()->format('H:i'));

        return [Activity::item('today', 'progress', 'calendar', '#0e7490',
            trans_choice('{1} 1 period today|[2,*] :count periods today', $periods->count(), ['count' => $periods->count()]),
            $next ? __('Next: :what at :time', ['what' => trim($next->subject?->name.' '.$next->classSection?->name).($next->room ? ' · '.$next->room->name : ''), 'time' => $start($next)])
                : __('No more periods today'),
            __('Timetable'), route('admin.timetable.teacher-schedule'))];
    }

    /* ------------------------------------------------------------ the office */

    /** Applications waiting for this person, by the step each has reached. */
    protected function applications(User $user): array
    {
        $screen = 'admin.admissions.applications.index';
        $items = [];

        if ($this->may($user, 'admission.accept', $screen)) {
            $waiting = AdmissionApplication::whereIn('status', ['pending', 'under_review'])->with('admissionSteps')->get()
                ->groupBy(fn (AdmissionApplication $a) => $a->nextStep() ?? 'decision');
            foreach ($waiting as $step => $apps) {
                $n = $apps->count();
                $statuses = $apps->pluck('status')->unique();
                $items[] = Activity::item('app_'.$step, 'now', 'academic', '#7c3aed',
                    trans_choice('{1} 1 application waiting for you|[2,*] :count applications waiting for you', $n, ['count' => $n]),
                    $step === 'decision' ? __('Ready for a decision') : __('Step: :step', ['step' => AdmissionApplication::stepLabels()[$step]]),
                    __('Review'), $n === 1 ? route('admin.admissions.applications.show', $apps->first())
                        : route($screen, $statuses->count() === 1 ? ['status' => $statuses->first()] : []), $n, __('Application to review'));
            }
        }

        if ($this->may($user, 'admission.enrol', $screen)) {
            $accepted = AdmissionApplication::where('status', 'accepted')->orderBy('id')->pluck('id');
            if ($n = $accepted->count()) {
                $items[] = Activity::item('app_enrol', 'progress', 'user-add', '#15803d',
                    trans_choice('{1} 1 accepted applicant to enrol|[2,*] :count accepted applicants to enrol', $n, ['count' => $n]),
                    __('Accepted and not yet in a class'), __('Open'),
                    $n === 1 ? route('admin.admissions.applications.show', $accepted->first()) : route($screen, ['status' => 'accepted']), $n);
            }
        }

        return $items;
    }

    /** Mark sheets the teachers have sent in. */
    protected function marksToApprove(User $user): array
    {
        $session = AcademicSession::current();
        $screen = $this->firstOpen($user, ['admin.exam-publishing.index', 'admin.marks.index']);
        if (! $session || ! $screen || ! $user->can('marks-entry.edit') || app(TeachingScope::class)->restricted($user)) {
            return [];
        }
        $sheets = MarksSubmission::with(['classSection.form', 'sequence'])->forSession($session->id)->where('status', 'submitted')->orderBy('submitted_at')->get();
        if ($sheets->isEmpty()) {
            return [];
        }

        // All of one class and sequence: straight to it.
        $places = $sheets->unique(fn ($s) => $s->class_section_id.':'.$s->sequence_id);
        $one = $places->count() === 1 ? $places->first() : null;
        $where = $one && $one->classSection ? [
            'academic_session_id' => $session->id, 'education_system' => $one->classSection->form?->education_system, 'form_id' => $one->classSection->form_id,
            'class_section_id' => $one->class_section_id, 'sequence_id' => $one->sequence_id,
            'term_id' => DB::table('form_sequence')->where('form_id', $one->classSection->form_id)->where('sequence_id', $one->sequence_id)->value('term_id'),
        ] : [];
        $n = $sheets->count();

        return [Activity::item('marks_approve', 'now', 'check', '#0e7490',
            trans_choice('{1} 1 mark sheet to approve|[2,*] :count mark sheets to approve', $n, ['count' => $n]),
            $this->names($places->map(fn ($s) => trim($s->classSection?->name.' '.$s->sequence?->name))), __('Open'), route($screen, $where), $n, __('Marks to approve'))];
    }

    /** Results of an earlier year copied from paper by someone else, for a second person to check. */
    protected function pastYears(User $user): array
    {
        if (! $this->may($user, 'past-year.verify', 'admin.past-years.index')) {
            return [];
        }
        $sheets = RecordedSheet::where('status', '!=', 'verified')->whereNotNull('entered_by')->where('entered_by', '!=', $user->id)->orderBy('id')->get();
        $n = $sheets->count();
        $first = $sheets->first();

        return $n ? [Activity::item('past_years', 'now', 'folder', '#7c3aed',
            trans_choice('{1} 1 sheet of a past year to check|[2,*] :count sheets of past years to check', $n, ['count' => $n]),
            __('Copied by a colleague; a second person checks it against the paper'), __('Check'),
            $n === 1 ? route('admin.past-years.sheet', [$first->academic_session_id, $first->class_section_id, $first->term_id]) : route('admin.past-years.index'), $n)] : [];
    }

    /** Proof of payment sent in by parents. */
    protected function receipts(User $user): array
    {
        if (! $this->may($user, 'parent-payment.approve', 'admin.parent-payments.index')) {
            return [];
        }
        $waiting = ParentPaymentSubmission::where('status', 'pending');
        $n = (clone $waiting)->count();
        if (! $n) {
            return [];
        }
        $days = (int) Carbon::parse((clone $waiting)->min('created_at'))->startOfDay()->diffInDays(today());

        return [Activity::item('receipts', 'now', 'receipt', '#15803d',
            trans_choice('{1} 1 parent payment to check|[2,*] :count parent payments to check', $n, ['count' => $n]),
            $days ? trans_choice('{1} The oldest has waited 1 day|[2,*] The oldest has waited :count days', $days, ['count' => $days]) : __('Receipts sent by parents'),
            __('Check'), route('admin.parent-payments.index'), $n, __('Payment to check'), false, 'receipts')];
    }

    /** Discounts asked for. Whoever asked does not also say yes, except an administrator (App\Services\FeeDiscounts). */
    protected function discounts(User $user): array
    {
        if (! $this->may($user, 'fee-discount.approve', 'admin.fee-discounts.index')) {
            return [];
        }
        $n = $this->notTheirOwn(FeeDiscountRequest::waiting(), $user)->count();

        return $n ? [Activity::item('discounts', 'now', 'tag', '#b54708',
            trans_choice('{1} 1 discount to decide|[2,*] :count discounts to decide', $n, ['count' => $n]),
            __('Asked for, with the reason'), __('Review'), route('admin.fee-discounts.index'), $n, __('Discount asked for'))] : [];
    }

    /** Credit to give back to families: to approve, then to pay out. */
    protected function refunds(User $user): array
    {
        $items = [];
        $where = fn (Collection $ids) => $ids->unique()->count() === 1 ? route('admin.student-credits.show', $ids->first()) : route('admin.student-credits.index');

        if ($this->may($user, 'student-credit.approve-refund', 'admin.student-credits.index')) {
            $asked = $this->notTheirOwn(StudentCreditRefund::where('status', StudentCreditRefund::STATUS_REQUESTED), $user)->pluck('student_credit_id');
            if ($n = $asked->count()) {
                $items[] = Activity::item('refunds_approve', 'now', 'cash', '#b54708',
                    trans_choice('{1} 1 refund to approve|[2,*] :count refunds to approve', $n, ['count' => $n]),
                    __('Credit a family has asked to have back'), __('Review'), $where($asked), $n, __('Refund asked for'));
            }
        }
        if ($this->may($user, 'student-credit.process-refund', 'admin.student-credits.index')) {
            $approved = StudentCreditRefund::where('status', StudentCreditRefund::STATUS_APPROVED)->pluck('student_credit_id');
            if ($n = $approved->count()) {
                $items[] = Activity::item('refunds_pay', 'now', 'cash', '#15803d',
                    trans_choice('{1} 1 approved refund to pay out|[2,*] :count approved refunds to pay out', $n, ['count' => $n]),
                    __('The family is waiting for its money'), __('Open'), $where($approved), $n);
            }
        }

        return $items;
    }

    /** Pupils who changed class or began to board: what they are billed is to be looked at again. */
    protected function bills(User $user): array
    {
        if (! $this->may($user, 'assignment-history.edit', 'admin.assignment-history.index')) {
            return [];
        }
        $places = StudentEnrollment::billToReview()->orderBy('id')->pluck('id');
        $n = $places->count();

        return $n ? [Activity::item('bills', 'unfinished', 'receipt', '#b54708',
            trans_choice('{1} The fees of 1 pupil to review|[2,*] The fees of :count pupils to review', $n, ['count' => $n]),
            __('Their class, stream or boarding changed'), __('Review'),
            $n === 1 ? route('admin.bill-review.edit', $places->first()) : route('admin.assignment-history.index'), $n)] : [];
    }

    protected function leave(User $user): array
    {
        if (! $this->may($user, 'staff-leave.approve', 'admin.leaves.index')) {
            return [];
        }
        $first = Leave::pending()->orderBy('from_date')->first();
        if (! $first) {
            return [];
        }
        $n = Leave::pending()->count();

        // The list shows one year at a time: the year of the oldest request.
        return [Activity::item('leave', 'now', 'user-minus', '#b54708',
            trans_choice('{1} 1 staff leave request|[2,*] :count staff leave requests', $n, ['count' => $n]),
            __('Waiting for a decision'), __('Review'), route('admin.leaves.index', ['status' => 'pending', 'year' => Carbon::parse($first->from_date)->year]), $n, __('Leave asked for'))];
    }

    /** Only where the school approves payslips before paying them. Never one's own. */
    protected function payroll(User $user): array
    {
        if (! setting('payroll.require_approval', false) || ! $this->may($user, 'payroll.approve', 'admin.payroll.index')) {
            return [];
        }

        return Payroll::where('status', Payroll::STATUS_UNPAID)->whereNull('approved_at')->where('user_id', '!=', $user->id)
            ->selectRaw('salary_month, COUNT(*) as n')->groupBy('salary_month')->orderByDesc('salary_month')->limit(6)->get()
            ->map(function ($group) {
                $month = Carbon::createFromFormat('!Y-m', substr((string) $group->salary_month, 0, 7));

                return Activity::item('payroll_'.$month->format('Ym'), 'now', 'cash', '#15803d',
                    trans_choice('{1} 1 payslip to approve|[2,*] :count payslips to approve', (int) $group->n, ['count' => (int) $group->n]),
                    $month->translatedFormat('F Y'), __('Open'), route('admin.payroll.index', ['month' => $month->month, 'year' => $month->year]), (int) $group->n);
            })->all();
    }

    protected function budgets(User $user): array
    {
        if (! $this->may($user, 'budget.approve', 'admin.budget.index')) {
            return [];
        }
        $ids = Budget::where('status', 'pending_approval')->pluck('id');
        $n = $ids->count();

        return $n ? [Activity::item('budgets', 'now', 'chart', '#15803d',
            trans_choice('{1} 1 budget to approve|[2,*] :count budgets to approve', $n, ['count' => $n]),
            __('Sent in for approval'), __('Review'),
            $n === 1 ? route('admin.budget.show', $ids->first()) : route('admin.budget.index', ['status' => 'pending_approval']), $n)] : [];
    }

    protected function journal(User $user): array
    {
        if (! $this->may($user, 'journal-entry.post', 'admin.journal-entries.index')) {
            return [];
        }
        $n = JournalEntry::draft()->count();

        return $n ? [Activity::item('journal', 'unfinished', 'book', '#475467',
            trans_choice('{1} 1 journal entry not posted|[2,*] :count journal entries not posted', $n, ['count' => $n]),
            __('Not in the books until posted'), __('Open'), route('admin.journal-entries.index', ['status' => 'draft']), $n)] : [];
    }

    protected function recurring(User $user): array
    {
        if (! $this->may($user, 'recurring-entry.process', 'admin.recurring-entries.index')) {
            return [];
        }
        $n = RecurringJournalEntry::due()->count();

        return $n ? [Activity::item('recurring', 'unfinished', 'refresh', '#475467',
            trans_choice('{1} 1 recurring entry is due|[2,*] :count recurring entries are due', $n, ['count' => $n]),
            __('To be written into the journal'), __('Open'), route('admin.recurring-entries.index'), $n)] : [];
    }

    protected function supplierBills(User $user): array
    {
        if (! $this->may($user, 'supplier-bill.approve', 'admin.supplier-bills.index')) {
            return [];
        }
        $n = SupplierBill::where('status', SupplierBill::DRAFT)->count();

        return $n ? [Activity::item('supplier_bills', 'now', 'receipt', '#15803d',
            trans_choice('{1} 1 supplier bill to approve|[2,*] :count supplier bills to approve', $n, ['count' => $n]),
            __('Not owed in the books until approved'), __('Review'), route('admin.supplier-bills.index', ['status' => 'draft']), $n)] : [];
    }

    protected function reconciliations(User $user): array
    {
        if (! $this->may($user, 'bank-reconciliation.complete', 'admin.bank-reconciliations.index')) {
            return [];
        }
        $ids = BankReconciliation::where('status', BankReconciliation::STATUS_IN_PROGRESS)->pluck('id');
        $n = $ids->count();

        return $n ? [Activity::item('reconciliations', 'unfinished', 'scale', '#475467',
            trans_choice('{1} 1 bank statement still being checked|[2,*] :count bank statements still being checked', $n, ['count' => $n]),
            __('Not finished until it is completed'), __('Open'),
            $n === 1 ? route('admin.bank-reconciliations.show', $ids->first()) : route('admin.bank-reconciliations.index'), $n)] : [];
    }

    protected function councils(User $user): array
    {
        $session = AcademicSession::current();
        if (! $session || ! $this->may($user, 'class-council.conclude', 'admin.councils.index')) {
            return [];
        }
        $open = ClassCouncil::open()->where('academic_session_id', $session->id)->orderBy('id')->get(['id', 'term_id']);
        $n = $open->count();

        return $n ? [Activity::item('councils', 'progress', 'users', '#7c3aed',
            trans_choice('{1} 1 class council not concluded|[2,*] :count class councils not concluded', $n, ['count' => $n]),
            __('Its decisions are final once it is concluded'), __('Open'),
            $n === 1 ? route('admin.councils.show', $open->first()->id) : route('admin.councils.index', ['term_id' => $open->first()->term_id]), $n)] : [];
    }

    /** What the school told its staff in the last three days. The dashboard shows it in full. */
    protected function notices(User $user): array
    {
        if (! ScreenAccess::may($user, 'admin.dashboard')) {
            return [];
        }

        return Announcement::published()->forStaff()->where('published_at', '>=', now()->subDays(3))->orderByDesc('published_at')->limit(2)->get()
            ->map(fn (Announcement $a) => Activity::item('notice_'.$a->id, 'remind', 'megaphone', '#475467', $a->title,
                __('Notice to staff').' · '.$a->published_at->diffForHumans(), __('Read'), route('admin.dashboard'), null, null, true))->all();
    }

    /* ------------------------------------------------------------ helpers */

    /** @param  list<string>  $screens */
    private function firstOpen(User $user, array $screens): ?string
    {
        return collect($screens)->first(fn ($screen) => ScreenAccess::may($user, $screen));
    }

    /** An administrator may answer their own request; anyone else leaves it to another. */
    private function notTheirOwn($query, User $user)
    {
        return $user->isAdmin() ? $query : $query->where(fn ($q) => $q->whereNull('requested_by')->orWhere('requested_by', '!=', $user->id));
    }

    private function slowly(string $key, \Closure $find): mixed
    {
        return Cache::remember('activity:slow:'.$key, self::SLOW_SECONDS, $find);
    }

    /** The first three, and an ellipsis for the rest. */
    private function names(Collection $names): string
    {
        $names = $names->filter()->unique()->values();

        return $names->take(3)->implode(', ').($names->count() > 3 ? '…' : '');
    }

    private function daysTo(\DateTimeInterface $day): int
    {
        return (int) round(today()->diffInDays(Carbon::instance($day)->startOfDay(), false));
    }

    private function inWords(int $days): string
    {
        return match (true) {
            $days < 0 => __('closed'),
            $days === 0 => __('today is the last day'),
            default => trans_choice('{1} 1 day left|[2,*] :count days left', $days, ['count' => $days]),
        };
    }
}
