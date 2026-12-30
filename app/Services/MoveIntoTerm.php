<?php

namespace App\Services;

use App\Models\ClassSection;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;

/**
 * Puts students in a class for a term of a year: a new enrolment, the one
 * they leave completed, their subjects carried over when the class is the
 * same. Group Enrol does it for the students ticked; the change of term does
 * it for every class at once. Run it inside a transaction.
 */
class MoveIntoTerm
{
    /**
     * @param  array<int, int>  $studentIds
     * @return array{created: int, skipped: int, notMoved: array<int, string>}
     */
    public function move(array $studentIds, int $sessionId, ClassSection $section, ?int $streamId, int $termId): array
    {
        $created = 0;
        $skipped = 0;
        $notMoved = [];   // "Name (why)": left exactly where they were

        foreach ($studentIds as $studentId) {
            // Already enrolled in the exact same target (session + section + term).
            $exists = StudentEnrollment::where('student_id', $studentId)
                ->where('academic_session_id', $sessionId)
                ->where('class_section_id', $section->id)
                ->where('term_id', $termId)
                ->exists();

            if ($exists) {
                $skipped++;
                continue;
            }

            $student = Student::find($studentId);
            $name = $student?->full_name ?? '#'.$studentId;

            // Left since this page was opened: coming back is a decision
            // of its own, with their fees looked at (round 4, P3).
            if ($student?->hasLeft()) {
                $notMoved[] = __(':name (has left the school: open their page and choose ":button")', ['name' => $name, 'button' => __('Bring back into a class')]);
                continue;
            }

            // Already enrolled for this very term in another class: one
            // enrolment per pupil, year and term (the unique key). Said in
            // words, never as a database error (paxhitestbed round 4, U5).
            $sameTerm = StudentEnrollment::with('classSection')->where('student_id', $studentId)
                ->where('academic_session_id', $sessionId)
                ->where('term_id', $termId)
                ->first();
            if ($sameTerm) {
                $notMoved[] = __(':name (already enrolled for this term in :class)', ['name' => $name, 'class' => $sameTerm->classSection?->name ?? '?']);
                continue;
            }

            // The enrolment they leave: completed only once the new one
            // exists, so a pupil who cannot be moved keeps their class.
            $previousEnrollment = StudentEnrollment::where('student_id', $studentId)
                ->where('academic_session_id', $sessionId)
                ->where('status', 'active')
                ->first();

            // Promoted, repeating or graduated already: a new row this
            // year would reopen a year that is decided (round 4).
            if (! $previousEnrollment && ($decided = StudentEnrollment::where('student_id', $studentId)
                ->onRoll($sessionId)->first())) {
                $notMoved[] = $name.' ('.$decided->closedReason().')';
                continue;
            }

            // Room in the class, before anything changes.
            if ($section->max_students) {
                $currentCount = StudentEnrollment::where('class_section_id', $section->id)
                    ->onRoll($sessionId)
                    ->when($previousEnrollment, fn ($q) => $q->where('id', '!=', $previousEnrollment->id))
                    ->count();

                if ($currentCount >= $section->max_students) {
                    $notMoved[] = __(':name (:class is full: :max places)', ['name' => $name, 'class' => $section->name, 'max' => $section->max_students]);
                    continue;
                }
            }

            $enrollment = StudentEnrollment::create([
                'student_id' => $studentId,
                'academic_session_id' => $sessionId,
                'term_id' => $termId,
                'class_section_id' => $section->id,
                'stream_id' => $streamId,
                // A boarder stays a boarder from one term to the next.
                'residence_type' => $previousEnrollment?->residence_type ?? 'day',
                'enrollment_date' => now()->toDateString(),
                'status' => 'active',
            ]);

            // Kept for the marks and report history of the term it covers.
            $previousEnrollment?->update(['status' => 'completed']);

            // Same class (only the term changed): carry over the subjects it had.
            if ($previousEnrollment && (int) $previousEnrollment->class_section_id === (int) $section->id) {
                $prevSubjects = DB::table('student_subjects')
                    ->where('student_enrollment_id', $previousEnrollment->id)
                    ->get(['subject_id', 'coefficient']);

                if ($prevSubjects->isNotEmpty()) {
                    $now = now();
                    // With its branch: a row without one is invisible to
                    // every branch-scoped query, so the marks grid saw no
                    // subjects, added them again and hit the unique key.
                    DB::table('student_subjects')->insert($prevSubjects->map(fn ($ps) => [
                        'branch_id' => $enrollment->branch_id,
                        'student_enrollment_id' => $enrollment->id,
                        'subject_id' => $ps->subject_id,
                        'coefficient' => $ps->coefficient,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                } else {
                    $enrollment->syncCoreSubjects();
                }
            } else {
                // Different class or no previous enrolment: the class's core subjects.
                $enrollment->syncCoreSubjects();
            }

            $created++;
        }

        return compact('created', 'skipped', 'notMoved');
    }
}
