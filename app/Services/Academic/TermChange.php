<?php

namespace App\Services\Academic;

use App\Models\AcademicSession;
use App\Models\ClassCouncil;
use App\Models\ClassSection;
use App\Models\FeeStructure;
use App\Models\FiscalYear;
use App\Models\MarksSubmission;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\TeacherSubjectAssignment;
use App\Models\Term;
use App\Models\TermResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * When a term or the school year comes to its end, and what has to be done
 * before and after the change.
 *
 * Nothing changed on its own: a school could go on in the First Term well
 * into January, with marks going to the wrong term. This says when the
 * change is near or overdue, and checks what it can itself (marks approved,
 * report cards published, the next term's dates and sequences, students
 * moved into the new term, year-end decisions, next year made ready), each
 * with the screen that settles it.
 */
class TermChange
{
    /** Days before a term's last day when the reminder starts. */
    public const LEAD_DAYS = 14;

    private ?AcademicSession $year;
    private ?Term $term;
    private Collection $terms;
    private Carbon $today;

    public function __construct()
    {
        $this->year = AcademicSession::current();
        $this->term = Term::current();
        $this->terms = Term::orderBy('term_number')->get();
        $this->today = today();
    }

    public function year(): ?AcademicSession { return $this->year; }

    public function term(): ?Term { return $this->term; }

    /** The term after the current one, or null when the current one is the last. */
    public function nextTerm(): ?Term
    {
        return $this->term ? $this->terms->first(fn ($t) => $t->term_number > $this->term->term_number) : null;
    }

    public function isLastTerm(): bool
    {
        return $this->term !== null && $this->nextTerm() === null;
    }

    /** The year after the current one, if it has been made. */
    public function nextYear(): ?AcademicSession
    {
        return $this->year ? AcademicSession::where('is_recorded', false)->whereKeyNot($this->year->id)
            ->whereDate('start_date', '>', $this->year->start_date->toDateString())->orderBy('start_date')->first() : null;
    }

    /** The current term still carries an earlier year's dates: the year changed, the terms did not. */
    public function termsFromAnotherYear(): bool
    {
        return $this->year && $this->term && $this->term->end_date->lt($this->year->start_date);
    }

    /**
     * What the dashboard says, or null when nothing is near.
     *
     * @return array{kind: string, tone: string, text: string}|null
     */
    public function reminder(): ?array
    {
        if (! $this->year) {
            return null;
        }
        if (! $this->term) {
            return ['kind' => 'term', 'tone' => 'due', 'text' => __('No term is marked current. Marks entry, registration and the dashboards all start from the current term.')];
        }
        if ($this->termsFromAnotherYear()) {
            return ['kind' => 'term', 'tone' => 'due', 'text' => __(':year is the current year, but the terms still carry last year\'s dates. Give the terms this year\'s dates and make the First Term current.', ['year' => $this->year->name])];
        }

        $end = $this->term->end_date->copy()->startOfDay();
        $next = $this->nextTerm();

        // The term has changed but its students were never moved into it.
        $unmoved = $this->studentsToMove();
        if ($unmoved > 0 && $this->today->gte($this->term->start_date)) {
            return ['kind' => 'term', 'tone' => 'due', 'text' => trans_choice(
                '{1} :term is current, but :count student is still on an earlier term. Move every class into :term.|[2,*] :term is current, but :count students are still on an earlier term. Move every class into :term.',
                $unmoved, ['term' => $this->term->name, 'count' => $unmoved])];
        }

        if ($next) {
            $started = $this->today->gt($end) || ($next->start_date->gte($this->term->end_date) && $this->today->gte($next->start_date));
            if ($started) {
                return ['kind' => 'term', 'tone' => 'due', 'text' => __(':term ended on :end, but it is still the current term. Make :next current once its work is done.', [
                    'term' => $this->term->name, 'end' => $end->translatedFormat('j M Y'), 'next' => $next->name])];
            }
            if ($this->today->gte($end->copy()->subDays(self::LEAD_DAYS))) {
                return ['kind' => 'term', 'tone' => 'soon', 'text' => trans_choice(
                    '{0} :term ends today. Check what is still to do before :next.|{1} :term ends tomorrow. Check what is still to do before :next.|[2,*] :term ends in :days days (:end). Check what is still to do before :next.',
                    (int) $this->today->diffInDays($end), ['term' => $this->term->name, 'days' => (int) $this->today->diffInDays($end), 'end' => $end->translatedFormat('j M Y'), 'next' => $next->name])];
            }

            return null;
        }

        // The last term: the school year ends with it.
        if ($this->today->gt($end)) {
            return ['kind' => 'year', 'tone' => 'due', 'text' => __(':term ended on :end. The school year :year is over: finish the year-end work and open the next year.', [
                'term' => $this->term->name, 'end' => $end->translatedFormat('j M Y'), 'year' => $this->year->name])];
        }
        if ($this->today->gte($end->copy()->subDays(self::LEAD_DAYS))) {
            return ['kind' => 'year', 'tone' => 'soon', 'text' => trans_choice(
                '{0} The school year :year ends today. Check what is still to do before the next year.|{1} The school year :year ends tomorrow. Check what is still to do before the next year.|[2,*] The school year :year ends in :days days (:end). Check what is still to do before the next year.',
                (int) $this->today->diffInDays($end), ['year' => $this->year->name, 'days' => (int) $this->today->diffInDays($end), 'end' => $end->translatedFormat('j M Y')])];
        }

        return null;
    }

    /**
     * Before leaving the current term.
     *
     * @return array<int, array{label: string, ok: bool, detail: ?string, route: ?string, advice: bool}>
     */
    public function termChecks(): array
    {
        if (! $this->year || ! $this->term) {
            return [];
        }
        $checks = $this->closingChecks($this->term);

        if ($next = $this->nextTerm()) {
            $datesOk = $next->start_date->gt($this->term->end_date)
                && $next->start_date->gte($this->year->start_date) && $next->end_date->lte($this->year->end_date);
            $checks[] = $this->item(__(':next has its dates for :year', ['next' => $next->name, 'year' => $this->year->name]), $datesOk,
                __(':next is set for :start – :end, which is not after :term inside :year.', ['next' => $next->name, 'term' => $this->term->name, 'year' => $this->year->name,
                    'start' => $next->start_date->translatedFormat('j M Y'), 'end' => $next->end_date->translatedFormat('j M Y')]),
                route('admin.terms.edit', $next));

            $without = $this->formsWithPupils()->filter(fn ($f) => ! DB::table('form_sequence')->where('form_id', $f->id)->where('term_id', $next->id)->exists());
            $checks[] = $this->item(__('Every class has its sequences for :next', ['next' => $next->name]), $without->isEmpty(),
                __('No sequences yet for :next in: :classes.', ['next' => $next->name, 'classes' => $without->pluck('name')->join(', ')]),
                route('admin.sequence-enrollments.index'));
        }

        return $checks;
    }

    /**
     * Before opening the next school year.
     *
     * @return array<int, array{label: string, ok: bool, detail: ?string, route: ?string, advice: bool}>
     */
    public function yearChecks(): array
    {
        if (! $this->year || ! $this->term) {
            return [];
        }
        $checks = $this->closingChecks($this->term);

        $waiting = StudentEnrollment::where('academic_session_id', $this->year->id)->where('status', 'active')->distinct()->count('student_id');
        $checks[] = $this->item(__('Every student has a year-end decision (promote, repeat or graduate)'), $waiting === 0,
            trans_choice('{1} :count student has no year-end decision yet.|[2,*] :count students have no year-end decision yet.', $waiting, ['count' => $waiting]),
            route('admin.promotion.index'));

        $next = $this->nextYear();
        $checks[] = $this->item(__('The next school year is created'), $next !== null,
            __('Create the next school year with its dates.'), route('admin.sessions.index'));

        if ($next) {
            $fees = FeeStructure::where('academic_session_id', $next->id)->exists();
            $checks[] = $this->item(__('Fees are set for :year', ['year' => $next->name]), $fees,
                __('No class fees are set for :year yet.', ['year' => $next->name]), route('admin.fee-structures.index'), true);
            $who = TeacherSubjectAssignment::where('academic_session_id', $next->id)->exists();
            $checks[] = $this->item(__('Who Teaches What is filled in for :year', ['year' => $next->name]), $who,
                __('It is filled in once :year is current. Until then teachers keep this year\'s classes.', ['year' => $next->name]), null, true);
        }

        $books = FiscalYear::whereDate('start_date', '<=', $this->year->end_date->toDateString())
            ->whereDate('end_date', '>=', $this->year->end_date->toDateString())->first();
        if ($books) {
            $checks[] = $this->item(__('The accounting year :name is closed', ['name' => $books->name]), (bool) $books->is_closed,
                __('The bursar closes it with its own checklist, when the books for the year are complete.'), route('admin.fiscal-years.index'), true);
        }

        return $checks;
    }

    /** Students on the roll whose place is still on an earlier term than the current one. */
    public function studentsToMove(): int
    {
        if (! $this->year || ! $this->term) {
            return 0;
        }

        return StudentEnrollment::where('student_enrollments.academic_session_id', $this->year->id)
            ->where('student_enrollments.status', 'active')
            ->join('terms', 'terms.id', '=', 'student_enrollments.term_id')
            ->where('terms.term_number', '<', $this->term->term_number)
            ->stillHere()
            ->count();
    }

    /**
     * Every class with students still on an earlier term, moved into the
     * current one, each in its own class and stream.
     *
     * @return array{created: int, notMoved: array<int, string>}
     */
    public function moveEveryClass(): array
    {
        $rows = StudentEnrollment::where('student_enrollments.academic_session_id', $this->year->id)
            ->where('student_enrollments.status', 'active')
            ->join('terms', 'terms.id', '=', 'student_enrollments.term_id')
            ->where('terms.term_number', '<', $this->term->term_number)
            ->stillHere()
            ->get(['student_enrollments.student_id', 'student_enrollments.class_section_id', 'student_enrollments.stream_id']);

        $created = 0;
        $notMoved = [];
        $mover = app(\App\Services\MoveIntoTerm::class);

        DB::transaction(function () use ($rows, $mover, &$created, &$notMoved) {
            foreach ($rows->groupBy(fn ($r) => $r->class_section_id.'|'.$r->stream_id) as $group) {
                $section = ClassSection::find($group->first()->class_section_id);
                if (! $section) {
                    continue;
                }
                $done = $mover->move($group->pluck('student_id')->map(fn ($v) => (int) $v)->all(), $this->year->id, $section,
                    $group->first()->stream_id ? (int) $group->first()->stream_id : null, $this->term->id);
                $created += $done['created'];
                $notMoved = array_merge($notMoved, $done['notMoved']);
            }
        });

        return compact('created', 'notMoved');
    }

    /**
     * Marks approved and report cards published for a term, and the class
     * councils held (advice: not every school holds one every term).
     *
     * @return array<int, array{label: string, ok: bool, detail: ?string, route: ?string, advice: bool}>
     */
    private function closingChecks(Term $term): array
    {
        $sections = $this->sectionsWithPupils();
        $marked = $sections->filter(fn ($s) => $s->form->level !== 'nursery');

        // Every subject × sequence of the term at every marked class.
        $missing = 0;
        $short = collect();
        if ($marked->isNotEmpty()) {
            $approved = MarksSubmission::forSession($this->year->id)->whereIn('class_section_id', $marked->pluck('id'))
                ->whereIn('status', ['approved', 'published'])->get()->groupBy('class_section_id');
            $taken = DB::table('student_subjects as ss')
                ->join('student_enrollments as se', 'se.id', '=', 'ss.student_enrollment_id')
                ->where('se.academic_session_id', $this->year->id)->whereIn('se.status', StudentEnrollment::YEAR_ROLL_STATUSES)
                ->whereIn('se.class_section_id', $marked->pluck('id'))
                ->selectRaw('se.class_section_id, ss.subject_id')->distinct()->get()->groupBy('class_section_id');
            foreach ($marked as $s) {
                $seqs = DB::table('form_sequence')->where('form_id', $s->form_id)->where('term_id', $term->id)->pluck('sequence_id');
                $subjects = $taken->get($s->id, collect())->count();
                $done = ($approved->get($s->id) ?? collect())->whereIn('sequence_id', $seqs)->count();
                $gap = max(0, $seqs->count() * $subjects - $done);
                if ($gap > 0) {
                    $missing += $gap;
                    $short->push($s->name);
                }
            }
        }

        $unpublished = $sections->filter(function ($s) use ($term) {
            $ids = StudentEnrollment::where('class_section_id', $s->id)->inTerm($term, $this->year->id)->pluck('id');

            return $ids->isNotEmpty() && TermResult::whereIn('student_enrollment_id', $ids)->where('term_id', $term->id)->where('is_published', true)->count() < $ids->count();
        });

        $noCouncil = $marked->reject(fn ($s) => ClassCouncil::where('class_section_id', $s->id)->where('term_id', $term->id)
            ->where('academic_session_id', $this->year->id)->exists());

        return [
            $this->item(__('Every mark sheet of :term is approved', ['term' => $term->name]), $missing === 0,
                trans_choice('{1} :count mark sheet is not yet approved (:classes).|[2,*] :count mark sheets are not yet approved (:classes).', $missing,
                    ['count' => $missing, 'classes' => $short->take(6)->join(', ').($short->count() > 6 ? '…' : '')]),
                route('admin.exam-publishing.index')),
            $this->item(__('The report cards of :term are published', ['term' => $term->name]), $unpublished->isEmpty(),
                __('Not yet published for: :classes.', ['classes' => $unpublished->pluck('name')->take(8)->join(', ').($unpublished->count() > 8 ? '…' : '')]),
                route('admin.report-cards.index')),
            $this->item(__('The class councils of :term are held', ['term' => $term->name]), $noCouncil->isEmpty(),
                __('No council yet for: :classes.', ['classes' => $noCouncil->pluck('name')->take(8)->join(', ').($noCouncil->count() > 8 ? '…' : '')]),
                route('admin.councils.index'), true),
        ];
    }

    /** Active classes of this school (every level it runs) that have students this year. */
    private function sectionsWithPupils(): Collection
    {
        $with = StudentEnrollment::onRoll($this->year->id)->distinct()->pluck('class_section_id');

        return ClassSection::with('form')->where('is_active', true)->whereIn('id', $with)->get()
            ->sortBy(fn ($s) => [$s->form?->display_order, $s->name])->values();
    }

    private function formsWithPupils(): Collection
    {
        return $this->sectionsWithPupils()->pluck('form')->filter()->unique('id')->values();
    }

    /** @return array{label: string, ok: bool, detail: ?string, route: ?string, advice: bool} */
    private function item(string $label, bool $ok, ?string $detail, ?string $route, bool $advice = false): array
    {
        return ['label' => $label, 'ok' => $ok, 'detail' => $ok ? null : $detail, 'route' => $route, 'advice' => $advice];
    }
}
