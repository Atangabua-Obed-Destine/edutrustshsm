<?php

namespace App\Services\Migration;

use App\Models\ClassSection;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Term;

/**
 * A pupil's place in a term of this year that ended before the school joined.
 * Made closed (completed), in the same class, with the subjects the pupil
 * takes now: a closed place bills nothing (StudentEnrollmentObserver).
 */
class TermPlace
{
    /** @return array{0: StudentEnrollment, 1: bool} the pupil's place in the term, and whether it was made now */
    public static function for(int $studentId, ClassSection $class, Term $term, int $sessionId): array
    {
        $year = StudentEnrollment::where('student_id', $studentId)->where('academic_session_id', $sessionId)->where('class_section_id', $class->id);
        $place = (clone $year)->where('term_id', $term->id)->first();
        if ($place) {
            return [$place, false];
        }
        $now = (clone $year)->orderByDesc('id')->first();
        $place = StudentEnrollment::create([
            'student_id' => $studentId, 'academic_session_id' => $sessionId, 'term_id' => $term->id, 'class_section_id' => $class->id,
            'stream_id' => $now?->stream_id, 'residence_type' => $now?->residence_type ?? 'day',
            'enrollment_date' => $term->start_date ?? now()->toDateString(), 'status' => 'completed',
        ]);
        $subjects = $now ? StudentSubject::where('student_enrollment_id', $now->id)->get(['subject_id', 'coefficient']) : collect();
        foreach ($subjects as $s) {
            StudentSubject::create(['branch_id' => $place->branch_id, 'student_enrollment_id' => $place->id, 'subject_id' => $s->subject_id, 'coefficient' => $s->coefficient]);
        }
        if ($subjects->isEmpty()) {
            $place->syncCoreSubjects();
        }

        return [$place, true];
    }

}
