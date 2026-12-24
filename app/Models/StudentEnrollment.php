<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class StudentEnrollment extends Model
{
    /**
     * Who was in the class that year, whatever was decided at its end: a
     * pupil promoted or held back still counts in that year's ranks and
     * averages (paxhitestbed round 4, A7). Withdrawn and transferred do not.
     */
    public const YEAR_ROLL_STATUSES = ['active', 'completed', 'promoted', 'repeated'];

    use Auditable, BelongsToBranch;

    /**
     * The pupil's latest enrolment of its school year. A pupil has one
     * enrolment per term; "latest" goes by the term's number, not its id:
     * terms are not always created in the order of the year (round 4).
     */
    public function scopeLatestOfYear($query, ?int $upToTerm = null)
    {
        $number = fn (string $row) => "COALESCE((SELECT t.term_number FROM terms t WHERE t.id = {$row}.term_id), 0)";
        $own = $number('student_enrollments');
        $other = $number('later');

        return $query
            ->when($upToTerm !== null, fn ($q) => $q->whereRaw("{$own} <= ?", [$upToTerm]))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('student_enrollments as later')
                ->whereColumn('later.student_id', 'student_enrollments.student_id')
                ->whereColumn('later.academic_session_id', 'student_enrollments.academic_session_id')
                ->when($upToTerm !== null, fn ($q) => $q->whereRaw("{$other} <= ?", [$upToTerm]))
                ->whereRaw("({$other} > {$own} OR ({$other} = {$own} AND later.id > student_enrollments.id))"));
    }

    /**
     * Who is in class in a school year (the current one by default), once
     * each: decided pupils included, pupils who left not. Next year's places,
     * made in June, are never on this year's roll.
     */
    public function scopeOnRoll($query, ?int $sessionId = null)
    {
        $current = AcademicSession::current();
        $sessionId ??= $current?->id;

        return $query->where('student_enrollments.academic_session_id', $sessionId)
            ->latestOfYear()
            ->whereIn('student_enrollments.status', self::YEAR_ROLL_STATUSES)
            // Someone decided in June who leaves in August finished the year:
            // its ranks keep them (inTerm, YEAR_ROLL_STATUSES), a register
            // taken today does not. A year that is over keeps its list as it
            // ended.
            ->when($sessionId === $current?->id || ($current && AcademicSession::whereKey($sessionId)->where('start_date', '>', $current->start_date)->exists()),
                fn ($q) => $q->stillHere());
    }

    /**
     * Not of a pupil who has left. A graduate finished with their class and
     * stays on its list until the year changes.
     */
    public function scopeStillHere($query)
    {
        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('students as gone')
            ->whereColumn('gone.id', 'student_enrollments.student_id')
            ->whereIn('gone.status', ['withdrawn', 'expelled']));
    }

    /**
     * Who was in class in one term of a year, once each, on the enrolment
     * that term's marks, ratings and report card hang on. Moving a class to
     * the next term closes the old rows, and a screen that asked for "active"
     * ones then showed the finished term as empty (round 4, A9). Where the
     * class was never moved on, the row they already had serves.
     */
    public function scopeInTerm($query, Term $term, ?int $sessionId = null)
    {
        return $query->where('student_enrollments.academic_session_id', $sessionId ?? AcademicSession::current()?->id)
            ->latestOfYear((int) $term->term_number)
            ->whereIn('student_enrollments.status', self::YEAR_ROLL_STATUSES);
    }

    /**
     * Why this enrolment can no longer be changed, or null. Once the year-end
     * decision is taken, a class or subject changed here would not follow the
     * pupil into the place already made for next year.
     */
    public function closedReason(): ?string
    {
        return match ($this->status) {
            'active' => null,
            'promoted', 'repeated' => __('The year-end decision is already taken for this pupil. Undo it on the Promotion screen first.'),
            default => __('This enrolment is closed, so it can no longer be changed.'),
        };
    }

    protected $fillable = [
        'branch_id',
        'student_id', 'academic_session_id', 'term_id', 'class_section_id',
        'stream_id', 'residence_type', 'bill_review', 'enrollment_date', 'status',
        'final_average', 'final_rank', 'final_written',
    ];

    protected function casts(): array
    {
        return [
            'enrollment_date' => 'date',
            'bill_review' => 'array',
            'final_average' => 'decimal:2',
            'final_written' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // A class that is one stream (Lower Sixth Science) gives its pupils
        // that stream, whichever way they were put in it: registration, the
        // spreadsheet import, a term move, promotion. Their subjects and fees
        // follow from it. A class with no stream leaves the choice per pupil.
        static::saving(function (StudentEnrollment $enrollment) {
            if (! $enrollment->class_section_id || ! ($enrollment->isDirty('class_section_id') || $enrollment->isDirty('stream_id'))) {
                return;
            }
            $stream = ClassSection::withoutGlobalScopes()->whereKey($enrollment->class_section_id)->value('stream_id');
            if ($stream) {
                $enrollment->stream_id = $stream;
            }
        });
    }

    public function student() { return $this->belongsTo(Student::class); }
    public function academicSession() { return $this->belongsTo(AcademicSession::class); }
    public function term() { return $this->belongsTo(Term::class); }
    public function classSection() { return $this->belongsTo(ClassSection::class); }
    public function stream() { return $this->belongsTo(Stream::class); }
    public function studentSubjects() { return $this->hasMany(StudentSubject::class); }
    public function marks() { return $this->hasMany(Mark::class); }
    public function termResults() { return $this->hasMany(TermResult::class); }
    public function attendances() { return $this->hasMany(Attendance::class); }
    public function fees() { return $this->hasMany(StudentFee::class); }

    /**
     * Ensure all core subjects from the curriculum are registered in student_subjects.
     */
    public function syncCoreSubjects(): void
    {
        $formId = $this->classSection->form_id ?? ClassSection::find($this->class_section_id)?->form_id;
        $streamId = $this->stream_id;

        if (!$formId) return;

        $coreSubjects = \Illuminate\Support\Facades\DB::table('form_subject')
            ->where('form_id', $formId)
            ->where('stream_id', $streamId)
            ->where('type', 'core')
            ->get(['subject_id', 'coefficient']);

        $existing = StudentSubject::where('student_enrollment_id', $this->id)
            ->pluck('subject_id')
            ->toArray();

        $toInsert = [];
        $now = now();
        foreach ($coreSubjects as $cs) {
            if (!in_array($cs->subject_id, $existing)) {
                $toInsert[] = [
                    'branch_id' => $this->branch_id,
                    'student_enrollment_id' => $this->id,
                    'subject_id' => $cs->subject_id,
                    'coefficient' => $cs->coefficient,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (!empty($toInsert)) {
            \Illuminate\Support\Facades\DB::table('student_subjects')->insert($toInsert);
        }
    }

    public static function syncCoreSubjectsForClass(int $classSectionId, int $sessionId): void
    {
        $enrollments = static::with('classSection')
            ->where('class_section_id', $classSectionId)
            ->where('academic_session_id', $sessionId)
            ->where('status', 'active')
            ->get();

        foreach ($enrollments as $enrollment) {
            $enrollment->syncCoreSubjects();
        }
    }

    /**
     * What following the class changed in this pupil's subjects, for the
     * message to whoever moved them. Not stored.
     *
     * @var array{added: list<string>, dropped: list<string>}|null
     */
    public ?array $subjectsChanged = null;

    /**
     * The subjects of the class the pupil is in now (round 4, A10). Those the
     * new class does not teach go, those it does teach take its coefficient,
     * its core subjects are added. The marks already given stay on record and
     * count again if the pupil moves back.
     */
    public function followCurriculum(): void
    {
        $this->unsetRelation('classSection');
        $programme = \Illuminate\Support\Facades\DB::table('form_subject')
            ->where('form_id', $this->classSection?->form_id)->where('stream_id', $this->stream_id)
            ->pluck('coefficient', 'subject_id');
        // A class with no programme set says nothing about the subjects.
        if ($programme->isEmpty()) {
            return;
        }

        $names = fn () => $this->studentSubjects()->with('subject')->get()->map(fn ($s) => $s->subject?->name)->filter();
        $before = $names();

        foreach ($this->studentSubjects()->get() as $taken) {
            if (! $programme->has($taken->subject_id)) {
                $taken->delete();
            } elseif ((float) $taken->coefficient !== (float) $programme[$taken->subject_id]) {
                $taken->update(['coefficient' => $programme[$taken->subject_id]]);
            }
        }
        $this->syncCoreSubjects();
        $this->unsetRelation('studentSubjects');

        $after = $names();
        $this->subjectsChanged = ['added' => $after->diff($before)->values()->all(), 'dropped' => $before->diff($after)->values()->all()];
    }

    /**
     * What a class charges in a year, by fee category: the stream's own price
     * before the class's, and no boarding fee for a day pupil.
     *
     * @return \Illuminate\Support\Collection<int, FeeStructure>
     */
    public static function pricesFor(?int $sessionId, ?int $classSectionId, ?int $streamId, ?string $residence): \Illuminate\Support\Collection
    {
        $formId = $classSectionId ? ClassSection::whereKey($classSectionId)->value('form_id') : null;
        if (! $sessionId || ! $formId) {
            return collect();
        }

        return FeeStructure::where('academic_session_id', $sessionId)
            ->where('form_id', $formId)
            ->where(fn ($q) => $q->where('stream_id', $streamId)->orWhereNull('stream_id'))
            ->whereHas('feeCategory', fn ($q) => $q->where('is_active', true))
            ->with('feeCategory')
            ->orderByRaw('stream_id IS NULL ASC')
            ->get()
            ->unique('fee_category_id')->keyBy('fee_category_id')
            ->reject(fn (FeeStructure $s) => $s->feeCategory->is_boarding && $residence === 'day');
    }

    /** Pupils whose class or residence changed and whose bill nobody has looked at. */
    public function scopeBillToReview($query)
    {
        return $query->whereNotNull('student_enrollments.bill_review');
    }

    /**
     * Auto-assign fees from fee structures for this enrollment.
     *
     * @return array{assigned: int, skipped: int, categories: array}
     */
    public function syncFees(): array
    {
        $result = ['assigned' => 0, 'skipped' => 0, 'categories' => []];
        $structuresByCategory = static::pricesFor($this->academic_session_id, $this->class_section_id, $this->stream_id, null);

        $existingCategoryIds = StudentFee::where('student_enrollment_id', $this->id)
            ->pluck('fee_category_id')
            ->toArray();
        $discounts = null;

        foreach ($structuresByCategory as $categoryId => $structure) {
            if ($structure->feeCategory->is_boarding && $this->residence_type === 'day') {
                $result['skipped']++;
                continue;
            }

            if (in_array($categoryId, $existingCategoryIds)) {
                $result['skipped']++;
                continue;
            }

            $fee = new StudentFee([
                'branch_id'             => $this->branch_id,
                'student_enrollment_id' => $this->id,
                'fee_category_id'       => $categoryId,
                'original_amount'       => $structure->amount,
                'waiver_amount'         => 0,
                'paid_amount'           => 0,
                'instalments'           => \App\Support\FeeCalendar::from($structure->instalments, $this),
                'notes'                 => 'Auto-assigned from fee structure',
            ]);
            // The discounts the pupil already holds.
            $discounts ??= FeeDiscount::where('student_enrollment_id', $this->id)->get();
            $fee->discount_amount = FeeDiscount::takenOff($fee, (float) $structure->amount, $discounts) ?? 0;
            $fee->recalculate()->save();

            $result['assigned']++;
            $result['categories'][] = $structure->feeCategory->name;
        }

        return $result;
    }

    public static function syncFeesForClass(int $classSectionId, int $sessionId): array
    {
        // A pupil already promoted still owes this year's fees. One who
        // graduated has left and is not billed again.
        $enrollments = static::with('classSection')
            ->where('class_section_id', $classSectionId)
            ->onRoll($sessionId)
            ->where('student_enrollments.status', '!=', 'completed')
            ->get();

        $totalAssigned = 0;
        $totalSkipped = 0;

        foreach ($enrollments as $enrollment) {
            $r = $enrollment->syncFees();
            $totalAssigned += $r['assigned'];
            $totalSkipped += $r['skipped'];
        }

        return ['assigned' => $totalAssigned, 'skipped' => $totalSkipped];
    }
}
