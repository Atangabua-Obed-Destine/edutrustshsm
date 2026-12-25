<?php

namespace App\Services;

use App\Models\ClassSection;
use App\Models\GradeScale;
use App\Models\Mark;
use App\Models\MarkCorrection;
use App\Models\MarksSubmission;
use App\Models\MarksWorkflowLog;
use App\Models\SchoolSetting;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\TermResult;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * One mark changed after the sheet was approved or published, the reference
 * system's way: the sheet does not go back to the teacher, but the change is
 * never silent. The old and the new mark, the reason and who made it are
 * kept; the sheet's figures are worked out again; and any report card already
 * calculated for the class is recalculated (staying published if it was), so
 * the parent never reads a card that disagrees with the mark.
 */
class MarkCorrectionService
{
    public const MIN_REASON = 10;

    /** How many terms' report cards the last correction recalculated. */
    public int $recalculatedTerms = 0;

    /** Subjects not approved in this class, so the cards were left to be generated again. */
    public ?string $waitingFor = null;

    public function __construct(private TermResultCalculator $calculator) {}

    /**
     * @throws RuntimeException with a message for the person correcting
     */
    public function correct(MarksSubmission $submission, int $enrollmentId, ?float $score, bool $absent, string $reason): MarkCorrection
    {
        if (! in_array($submission->status, ['approved', 'published'], true)) {
            throw new RuntimeException(__('These marks have not been approved yet. Change them on the sheet itself.'));
        }

        $out = $this->subjectsOut($submission);
        if ($out !== null && $this->cardsOf($submission)->where('is_published', true)->exists()) {
            throw new RuntimeException(__('Not corrected: :list not approved in this class. Correcting now would recalculate the report cards without them. Approve them first, then correct.', ['list' => $out]));
        }

        if (mb_strlen(trim($reason)) < self::MIN_REASON) {
            throw new RuntimeException(__('Say why the mark is being corrected (at least :n characters).', ['n' => self::MIN_REASON]));
        }

        $max = (float) (SchoolSetting::current()?->max_mark ?? 20);
        if (! $absent && ($score === null || $score < 0 || $score > $max)) {
            throw new RuntimeException(__('The mark must be between 0 and :max, or the pupil marked absent.', ['max' => rtrim(rtrim(number_format($max, 2, '.', ''), '0'), '.')]));
        }

        if (! $absent && ! \App\Support\MarkStep::fits((float) $score)) {
            throw new RuntimeException(\App\Support\MarkStep::refusal(rtrim(rtrim(number_format((float) $score, 2, '.', ''), '0'), '.')));
        }

        $enrollment = StudentEnrollment::whereKey($enrollmentId)
            ->where('class_section_id', $submission->class_section_id)
            ->when($submission->academic_session_id, fn ($q) => $q->where('academic_session_id', $submission->academic_session_id))
            ->first();

        if (! $enrollment) {
            throw new RuntimeException(__('That pupil is not in this class.'));
        }

        $score = $absent ? null : round((float) $score, 2);

        $correction = DB::transaction(function () use ($submission, $enrollment, $score, $absent, $reason) {
            $mark = Mark::where('student_enrollment_id', $enrollment->id)
                ->where('subject_id', $submission->subject_id)
                ->where('sequence_id', $submission->sequence_id)
                ->lockForUpdate()
                ->first();

            $oldScore = $mark && ! $mark->is_absent ? $mark->score : null;
            $oldAbsent = (bool) $mark?->is_absent;

            if ($oldAbsent === $absent && ($absent || ($oldScore !== null && abs((float) $oldScore - (float) $score) < 0.001))) {
                throw new RuntimeException(__('That is already the mark on the sheet.'));
            }

            $mark ??= new Mark([
                'student_enrollment_id' => $enrollment->id,
                'subject_id' => $submission->subject_id,
                'sequence_id' => $submission->sequence_id,
                'entered_by' => auth()->id(),
            ]);

            $mark->fill([
                'score' => $score,
                'is_absent' => $absent,
                'grade' => $score === null ? null : $this->gradeFor($score),
                // The corrected mark keeps the sheet's standing.
                'status' => $submission->status,
                'approved_by' => $mark->approved_by ?? $submission->approved_by,
                'approved_at' => $mark->approved_at ?? $submission->approved_at,
            ])->save();

            $correction = MarkCorrection::create([
                'branch_id' => $submission->branch_id,
                'mark_id' => $mark->id,
                'marks_submission_id' => $submission->id,
                'old_score' => $oldScore,
                'old_absent' => $oldAbsent,
                'new_score' => $score,
                'new_absent' => $absent,
                'reason' => trim($reason),
                'corrected_by' => auth()->id(),
            ]);

            MarksWorkflowLog::create([
                'marks_submission_id' => $submission->id,
                'from_status' => $submission->status,
                'to_status' => $submission->status,
                'user_id' => auth()->id(),
                'note' => mb_substr(__('Mark corrected for :name: :old → :new. :reason', [
                    'name' => $enrollment->student?->full_name ?? '#'.$enrollment->id,
                    'old' => MarkCorrection::describe($oldScore, $oldAbsent),
                    'new' => MarkCorrection::describe($score, $absent),
                    'reason' => trim($reason),
                ]), 0, 500),
                'created_at' => now(),
            ]);

            $this->refreshSheetFigures($submission);

            return $correction;
        });

        // The cards are not with the parents yet: correct the mark, leave the
        // averages as they are and mark them to be generated again.
        if (($this->waitingFor = $out) !== null) {
            $this->recalculatedTerms = 0;
            $class = ClassSection::findOrFail($submission->class_section_id);
            \App\Support\ResultsOutOfDate::forClass((int) $class->id, $submission->academic_session_id,
                \App\Support\ResultsOutOfDate::termsOfSequence((int) $class->form_id, (int) $submission->sequence_id),
                __(':subject mark corrected', ['subject' => $submission->subject?->name ?? '?']));

            return $correction;
        }

        $this->recalculatedTerms = $this->recalculateReportCards($submission);

        return $correction;
    }

    /**
     * The subjects of this class still with a teacher (returned, draft or
     * submitted) in the terms this mark counts in, or null. Recalculating the
     * cards then would leave those subjects out: a published class silently
     * lost English (paxhitestbed round 4, A2).
     */
    private function subjectsOut(MarksSubmission $submission): ?string
    {
        $class = ClassSection::find($submission->class_section_id);
        if (! $class || ! $submission->academic_session_id || ! $this->cardsOf($submission)->exists()) {
            return null;   // nothing is recalculated
        }
        $termIds = \App\Support\ResultsOutOfDate::termsOfSequence((int) $class->form_id, (int) $submission->sequence_id);
        $sequenceIds = DB::table('form_sequence')->where('form_id', $class->form_id)->whereIn('term_id', $termIds)->pluck('sequence_id')->unique();

        return MarksSubmission::with(['subject:id,name', 'sequence:id,name'])
            ->where('class_section_id', $class->id)->where('academic_session_id', $submission->academic_session_id)
            ->whereIn('sequence_id', $sequenceIds)->whereKeyNot($submission->id)
            ->whereNotIn('status', ['approved', 'published'])->get()
            ->map(fn ($s) => ($s->subject?->name ?? '?').' ('.($s->sequence?->name ?? '?').', '.__($s->status).')')
            ->implode(', ') ?: null;
    }

    /** The class's report cards in the terms this mark counts in. */
    private function cardsOf(MarksSubmission $submission)
    {
        $formId = (int) ClassSection::whereKey($submission->class_section_id)->value('form_id');

        return TermResult::whereIn('term_id', \App\Support\ResultsOutOfDate::termsOfSequence($formId, (int) $submission->sequence_id))
            ->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $submission->class_section_id)->where('academic_session_id', $submission->academic_session_id));
    }

    /** Count, average, highest, lowest and pass rate, from the marks as they now stand. */
    private function refreshSheetFigures(MarksSubmission $submission): void
    {
        $marks = Mark::where('subject_id', $submission->subject_id)
            ->where('sequence_id', $submission->sequence_id)
            ->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $submission->class_section_id)
                ->when($submission->academic_session_id, fn ($q) => $q->where('academic_session_id', $submission->academic_session_id)))
            ->get(['score', 'is_absent']);

        $scores = $marks->where('is_absent', false)->whereNotNull('score')->pluck('score')->map(fn ($s) => (float) $s);
        $pass = (float) (SchoolSetting::current()?->pass_mark ?? 10);

        $submission->update([
            'marks_entered' => $marks->filter(fn ($m) => $m->is_absent || $m->score !== null)->count(),
            'class_average' => $scores->isEmpty() ? null : round($scores->avg(), 2),
            'highest_mark' => $scores->isEmpty() ? null : $scores->max(),
            'lowest_mark' => $scores->isEmpty() ? null : $scores->min(),
            'pass_rate' => $scores->isEmpty() ? null : round($scores->filter(fn ($s) => $s >= $pass)->count() / $scores->count() * 100, 2),
        ]);
    }

    /**
     * Recalculate the class's report cards for every term this sequence
     * counts in, where cards have already been calculated. A year recorded
     * from paper is never recalculated.
     */
    private function recalculateReportCards(MarksSubmission $submission): int
    {
        $class = ClassSection::find($submission->class_section_id);
        if (! $class || ! $submission->academic_session_id) {
            return 0;
        }

        $done = 0;

        $termIds = DB::table('form_sequence')
            ->where('form_id', $class->form_id)
            ->where('sequence_id', $submission->sequence_id)
            ->distinct()
            ->pluck('term_id');

        foreach (Term::whereIn('id', $termIds)->get() as $term) {
            $cards = TermResult::where('term_id', $term->id)
                ->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $class->id)
                    ->where('academic_session_id', $submission->academic_session_id));

            if ($cards->exists() && ! (clone $cards)->where('source', 'recorded')->exists()) {
                $this->calculator->persist($class, $term, (int) $submission->academic_session_id);
                $done++;
            }
        }

        return $done;
    }

    private function gradeFor(float $score): ?string
    {
        // Scales are ordered highest first: the first band reached is the band.
        foreach (GradeScale::orderByDesc('min_mark')->get() as $band) {
            if ($score >= $band->min_mark) {
                return $band->grade;
            }
        }

        return null;
    }
}
