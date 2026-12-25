<?php

namespace App\Services;

use App\Models\ClassSection;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use Illuminate\Support\Facades\DB;

/**
 * A pupil leaving the school.
 *
 * Until now there was no way to leave. `students.status` offered graduated,
 * withdrawn and expelled, but only the edit form ever touched it and nothing
 * wrote a date or a reason — so a pupil who left either stayed on the roll
 * forever or changed status with no record of why.
 *
 * The important half is not the student row. Class lists and attendance
 * percentages all count the enrolment, so an exit has to close it too. That
 * is what actually takes a departed pupil out of this term's numbers. What
 * they owe stays owed and stays on the fee reports; what was billed for a
 * year they never start does not (round 4).
 */
class StudentExitService
{
    /**
     * What the last exit did with fees of a year not started, and what it
     * could not do, in words for whoever recorded it.
     *
     * @var array{done: list<string>, left: list<string>}
     */
    public array $nextYear = ['done' => [], 'left' => []];

    public function __construct(private FeeAdjustment $fees)
    {
    }

    public const GRADUATED = 'graduated';
    public const TRANSFERRED = 'transferred';
    public const WITHDRAWN = 'withdrawn';
    public const EXPELLED = 'expelled';

    /**
     * How each kind of exit closes the enrolment.
     *
     * The enrolment vocabulary already existed and already meant the right
     * things; nothing had ever used it.
     */
    private const ENROLMENT_STATUS = [
        self::GRADUATED => 'completed',
        self::TRANSFERRED => 'transferred',
        self::WITHDRAWN => 'withdrawn',
        self::EXPELLED => 'withdrawn',
    ];

    /** @return array<string, string> type => label */
    public static function types(): array
    {
        return [
            self::GRADUATED => __('Graduated'),
            self::TRANSFERRED => __('Transferred to another school'),
            self::WITHDRAWN => __('Withdrawn'),
            self::EXPELLED => __('Expelled'),
        ];
    }

    /**
     * Record that a pupil has left.
     *
     * Deliberately does not refuse over unpaid fees. A school may not hold a
     * child's record hostage to a debt, and in practice the leaving and the
     * debt are settled by different people on different days — the balance is
     * surfaced to whoever records the exit instead.
     */
    public function record(Student $student, string $type, string $date, ?string $reason = null, ?string $destination = null): Student
    {
        $this->nextYear = ['done' => [], 'left' => []];

        return DB::transaction(function () use ($student, $type, $date, $reason, $destination) {
            $student->update([
                'status' => $type === self::TRANSFERRED ? self::WITHDRAWN : $type,
                'withdrawal_date' => $date,
                'withdrawal_reason' => $reason,
                'destination_school' => $type === self::TRANSFERRED ? $destination : null,
                'exit_recorded_by' => auth()->id(),
            ]);

            // The year they will never start: its fees come off, the place is
            // given up. Before the rest, so that a graduate is not left
            // "completed" in a year they were never in.
            $this->giveUpPlacesNotStarted($student, $date);

            // The part that takes them off the lists. A pupil already promoted
            // finished this year and keeps the decision in their record; the
            // lists of today leave them out because they have left
            // (StudentEnrollment::scopeStillHere).
            $open = StudentEnrollment::where('student_id', $student->id)->where('status', 'active')->get();
            StudentEnrollment::whereIn('id', $open->pluck('id'))->update(['status' => self::ENROLMENT_STATUS[$type] ?? 'withdrawn']);

            // Ranks worked out with them in the class are no longer the class's.
            // Someone who graduates finished the year and keeps their rank.
            if ($type !== self::GRADUATED) {
                foreach ($open as $enrollment) {
                    \App\Support\ResultsOutOfDate::rosterChanged((int) $enrollment->class_section_id, $enrollment->academic_session_id, $enrollment->term_id,
                        __(':name left the class', ['name' => $student->full_name]));
                }
            }

            // And out of the boarding house: a pupil who has left holds no bed.
            app(BoardingService::class)->release($student, __('Left the school'), $date);

            return $student->fresh();
        });
    }

    /**
     * Places in a school year that starts after the pupil's last day.
     * Anything recorded in class there means the school started earlier than
     * its dates say, and they did attend.
     *
     * @return \Illuminate\Support\Collection<int, StudentEnrollment>
     */
    private function placesNotStarted(Student $student, string $date)
    {
        return StudentEnrollment::with(['academicSession', 'fees.feeCategory'])
            ->where('student_id', $student->id)->where('status', 'active')
            ->whereHas('academicSession', fn ($q) => $q->whereDate('start_date', '>', $date))
            ->whereDoesntHave('marks')->whereDoesntHave('attendances')->whereDoesntHave('termResults')
            ->get();
    }

    /**
     * What is billed for years the pupil may never have started, for the form
     * to show before anybody confirms: what comes off, what is owed then, and
     * what becomes their credit. A year that has begun is among them while
     * nothing was recorded for them in it: whether its fees come off depends
     * on the last day the form is given.
     *
     * @return \Illuminate\Support\Collection<int, array{year: ?string, starts: string, begun: bool, owes_after: float, credit_after: float, fees: list<array{name: ?string, net: float, paid: float, why_not: ?string}>}>
     */
    public function billedAhead(Student $student): \Illuminate\Support\Collection
    {
        return $this->placesNotStarted($student, '1900-01-01')->map(function (StudentEnrollment $place) use ($student) {
            [$stays, $goes] = $place->fees->partition(fn (StudentFee $fee) => $this->fees->onActivePlan($fee));

            // Money paid early settles what else they owe first (reprice()).
            $paid = (float) $goes->sum('paid_amount');
            $settles = min($paid, (float) StudentFee::owedOn($place)->where('balance', '>', 0)->whereNotIn('id', $goes->pluck('id'))->get()
                ->reject(fn (StudentFee $fee) => $this->fees->onActivePlan($fee))->sum('balance'));

            return [
                'year' => $place->academicSession?->name,
                'starts' => $place->academicSession?->start_date?->toDateString(),
                'begun' => $place->academicSession?->start_date?->lte(today()) ?? false,
                'owes_after' => round($this->outstandingBalance($student) - (float) $goes->sum('balance') - $settles, 2),
                'credit_after' => round($paid - $settles, 2),
                'fees' => $place->fees->map(fn (StudentFee $fee) => [
                    'name' => $fee->feeCategory?->name, 'net' => (float) $fee->net_amount, 'paid' => (float) $fee->paid_amount,
                    'why_not' => $stays->contains($fee) ? __('This fee is on a payment plan. Cancel the plan first.') : null,
                ])->values()->all(),
            ];
        })->filter(fn ($place) => $place['fees'] !== [])->values();
    }

    /**
     * No fee is owed for a year never attended. One nobody paid goes; money
     * paid early first settles what the pupil still owes, and the rest is
     * held as their credit, to be refunded. A fee that cannot go (a payment
     * plan, money that came from credit) stays, and is named: leaving is
     * never refused over it.
     */
    private function giveUpPlacesNotStarted(Student $student, string $date): void
    {
        foreach ($this->placesNotStarted($student, $date) as $place) {
            $year = $place->academicSession?->name;
            $why = __('Left the school on :date, before :year', ['date' => \Illuminate\Support\Carbon::parse($date)->format('d/m/Y'), 'year' => $year]);

            foreach ($place->fees->sortBy(fn (StudentFee $f) => (float) $f->paid_amount) as $fee) {
                $fee = $fee->fresh(['feeCategory', 'enrollment.student']);
                $line = ($fee->feeCategory?->name ?? __('Fee')).' '.$year;
                [$net, $paid] = [(float) $fee->net_amount, (float) $fee->paid_amount];
                try {
                    $this->fees->reprice($fee, 0, $why);
                    $this->nextYear['done'][] = $line.': '.number_format($net, 0, '.', ' ')
                        .($paid > 0 ? ' ('.__(':amount already paid went to what was owed, or is held as credit', ['amount' => number_format($paid, 0, '.', ' ')]).')' : '');
                } catch (\RuntimeException $e) {
                    $this->nextYear['left'][] = $line.': '.\App\Support\Refusal::says($e);
                }
            }
            $place->update(['status' => 'withdrawn', 'bill_review' => null]);
        }
    }

    /**
     * The exit is taken off the pupil's record. Alone it puts nobody back in
     * a class: readmit() does, and so does undoing a graduation.
     */
    public function clearExit(Student $student): Student
    {
        $student->update([
            'status' => $student->hasLeft() ? 'active' : $student->status,
            'withdrawal_date' => null,
            'withdrawal_reason' => null,
            'destination_school' => null,
            'exit_recorded_by' => null,
        ]);

        return $student->fresh();
    }

    /**
     * Where a pupil coming back goes: this year, in the term now running; or
     * next year, when this year's decision was taken before they left.
     *
     * @return array{year: ?\App\Models\AcademicSession, term: ?\App\Models\Term, row: ?StudentEnrollment, last: ?StudentEnrollment}
     */
    public function placeToReturnTo(Student $student): array
    {
        $eligibility = app(PromotionEligibilityService::class);
        $rowOf = fn ($year) => $year ? StudentEnrollment::with(['classSection.form', 'term'])->where('student_id', $student->id)
            ->where('academic_session_id', $year->id)->latestOfYear()->first() : null;

        $year = \App\Models\AcademicSession::current();
        $term = \App\Models\Term::where('is_current', true)->first() ?? $eligibility->landingTerm();
        $row = $rowOf($year);
        if ($row && in_array($row->status, ['promoted', 'repeated'], true)) {
            $year = $eligibility->nextSession($year);
            $term = $eligibility->landingTerm();
            $row = $rowOf($year);
        }

        return ['year' => $year, 'term' => $term, 'row' => $row, 'last' => $row ?? $student->lastEnrollment()->with('classSection.form')->first()];
    }

    /**
     * Bring a pupil back into a class (round 4). The class is asked for: a
     * pupil made active with no place was on no list at all. Also places an
     * active pupil who has none.
     */
    public function readmit(Student $student, ClassSection $class, string $residence, ?int $streamId = null): StudentEnrollment
    {
        return DB::transaction(function () use ($student, $class, $residence, $streamId) {
            ['year' => $year, 'term' => $term, 'row' => $row] = $this->placeToReturnTo($student);
            if (! $year || ! $term) {
                throw new \RuntimeException(__('Set the current school year and its terms first: there is no year to put the pupil in.'));
            }
            // A place they gave up before its year began, whose fees went.
            $givenUp = $row?->status === 'withdrawn' && $student->withdrawal_date && $row->academicSession?->start_date?->gt($student->withdrawal_date);
            $this->clearExit($student);
            $place = ['class_section_id' => $class->id, 'stream_id' => $class->stream_id ?? $streamId, 'residence_type' => $residence];

            if ($row && $row->term && $row->term->term_number < $term->term_number) {
                // They were in class in the earlier term if anything says so;
                // that term counts for them again.
                if ($row->status === 'withdrawn' || $row->status === 'transferred') {
                    $sat = $row->marks()->exists() || $row->termResults()->exists() || $row->attendances()->exists();
                    $row->update(['status' => $sat ? 'completed' : $row->status]);
                }
                $before = $row;
                $row = null;
            }

            if ($row) {
                $row->update($place + ['status' => 'active']);
                // Same place as before: only what is missing is billed. In
                // another class the bill becomes a question (observer).
                if (! $row->wasChanged(['class_section_id', 'stream_id', 'residence_type'])) {
                    $row->syncFees();
                }
                $row->syncCoreSubjects();
            } else {
                $row = StudentEnrollment::create($place + [
                    'branch_id' => $student->branch_id, 'student_id' => $student->id,
                    'academic_session_id' => $year->id, 'term_id' => $term->id,
                    'enrollment_date' => now()->toDateString(), 'status' => 'active',
                ]);
                // The optional subjects they had, when the class is the same.
                if (isset($before) && (int) $before->class_section_id === $class->id) {
                    foreach ($before->studentSubjects as $had) {
                        $row->studentSubjects()->create(['branch_id' => $row->branch_id, 'subject_id' => $had->subject_id, 'coefficient' => $had->coefficient]);
                    }
                }
                $row->syncCoreSubjects();
            }

            if ($givenUp) {
                $this->billAgain($row);
            }

            // The class is one pupil larger: its ranks are of another class.
            foreach (array_filter([$row, $before ?? null]) as $of) {
                \App\Support\ResultsOutOfDate::rosterChanged((int) $of->class_section_id, $of->academic_session_id, $of->term_id,
                    __(':name joined the class', ['name' => $student->full_name]));
            }

            return $row->load(['classSection', 'academicSession', 'term']);
        });
    }

    /**
     * The fees of a place taken up again. One that carried a receipt, even a
     * reversed one, was kept at nothing when they left, and nothing bills a
     * fee that is already there: they would have been in school for free.
     */
    private function billAgain(StudentEnrollment $place): void
    {
        $prices = StudentEnrollment::pricesFor($place->academic_session_id, $place->class_section_id, $place->stream_id, $place->residence_type);
        foreach ($place->fees()->where('original_amount', 0)->get() as $fee) {
            if ($price = $prices->get($fee->fee_category_id)) {
                $this->fees->reprice($fee, (float) $price->amount, __('Back at school on :date', ['date' => now()->format('d/m/Y')]));
            }
        }
        $place->syncFees();

        // Nothing was owed for it, so another class leaves nothing to decide.
        $bills = app(BillReview::class);
        if ($place->bill_review && $bills->lines($place)->isEmpty()) {
            $bills->store($place, null);
        }
    }

    /** Whether this pupil has left, by any route. */
    public function hasLeft(Student $student): bool
    {
        return $student->hasLeft();
    }

    /**
     * What the pupil still owes, for the person recording the exit to see.
     *
     * Not a blocker — a fact worth knowing before the family walks out.
     */
    public function outstandingBalance(Student $student): float
    {
        return (float) StudentFee::whereHas('enrollment', fn ($q) => $q->where('student_id', $student->id))
            ->selectRaw('COALESCE(SUM(net_amount - paid_amount), 0) as balance')
            ->value('balance');
    }
}
