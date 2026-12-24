<?php

namespace App\Support;

use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\TermResult;
use Illuminate\Support\Facades\DB;

/**
 * Marks report cards as out of date (paxhitestbed round 4, A1).
 *
 * Every change that alters what a card would say sets the flag on the cards
 * already calculated: a subject approved, returned or unpublished, a mark
 * corrected, a subject added or dropped, the sequences of a term changed, a
 * pupil gone from the class or moved into it.
 * Calculating the cards again clears it; publishing refuses while it is set.
 * A year recorded from paper is never touched.
 */
class ResultsOutOfDate
{
    /** @param  list<int>|null  $termIds  null: every term */
    public static function forClass(int $classSectionId, ?int $sessionId, ?array $termIds, string $reason): int
    {
        if ($termIds === []) {
            return 0;
        }

        return self::stamp(
            TermResult::whereHas('enrollment', fn ($q) => $q->where('class_section_id', $classSectionId)
                ->when($sessionId, fn ($q) => $q->where('academic_session_id', $sessionId)))
                ->when($termIds !== null, fn ($q) => $q->whereIn('term_id', $termIds)),
            $reason
        );
    }

    /**
     * The class changed under cards not yet published: a pupil left, or moved
     * in or out, so every rank and class average is of another class. Cards
     * already with the parents say what was proclaimed, and stand.
     */
    public static function rosterChanged(int $classSectionId, ?int $sessionId, ?int $termId, string $reason): int
    {
        return self::stamp(
            TermResult::where('is_published', false)->when($termId, fn ($q) => $q->where('term_id', $termId))
                ->whereHas('enrollment', fn ($q) => $q->where('class_section_id', $classSectionId)->where('academic_session_id', $sessionId)),
            $reason
        );
    }

    /** Every class of a form, in the current school year. */
    public static function forForm(int $formId, ?array $termIds, string $reason): int
    {
        $sessionId = AcademicSession::current()?->id;
        $done = 0;
        foreach (ClassSection::where('form_id', $formId)->pluck('id') as $classId) {
            $done += self::forClass((int) $classId, $sessionId, $termIds, $reason);
        }

        return $done;
    }

    /** One pupil's cards for that school year. */
    public static function forEnrolment(int $enrollmentId, string $reason): int
    {
        return self::stamp(TermResult::where('student_enrollment_id', $enrollmentId), $reason);
    }

    /** The terms a sequence counts in, for a form. */
    public static function termsOfSequence(int $formId, int $sequenceId): array
    {
        return DB::table('form_sequence')->where('form_id', $formId)->where('sequence_id', $sequenceId)
            ->distinct()->pluck('term_id')->map(fn ($id) => (int) $id)->all();
    }

    private static function stamp($query, string $reason): int
    {
        return $query->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'recorded'))
            ->update(['marks_changed_at' => now(), 'marks_changed_reason' => mb_substr($reason, 0, 190)]);
    }
}
