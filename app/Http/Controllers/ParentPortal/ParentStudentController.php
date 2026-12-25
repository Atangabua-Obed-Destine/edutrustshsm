<?php

namespace App\Http\Controllers\ParentPortal;

use App\Http\Controllers\Controller;
use App\Models\ResultHold;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\TermResult;
use App\Support\ParentContext;
use App\Support\ResultsWhenOwing;

class ParentStudentController extends Controller
{
    /** Overview / profile page for one child (also sets the active selection). */
    public function show(int $student)
    {
        $studentModel = ParentContext::authorizeStudent($student);

        $studentModel->load([
            'guardian',
            'currentEnrollment.classSection.form',
            'currentEnrollment.classSection.classTeacher',
            'currentEnrollment.stream',
            'currentEnrollment.academicSession',
        ]);

        $enrollment = $studentModel->currentEnrollment;

        // Quick fee snapshot for the header cards.
        $feeBalance = 0;
        $subjectCount = 0;
        if ($owing = $studentModel->payingEnrollment()) {
            $feeBalance = StudentFee::owedOn($owing)->sum('balance');
        }
        if ($enrollment) {
            $subjectCount = $enrollment->studentSubjects()->count();
        }

        // Enrollment history (lifecycle). The place made in June for a year
        // still to come is not listed: it says what was decided, and the new
        // class is read here once that year starts.
        $history = $studentModel->enrollments()
            ->with(['academicSession', 'classSection.form', 'stream', 'term'])
            ->get()
            ->reject(fn (StudentEnrollment $place) => $place->academicSession
                && ! $place->academicSession->is_current
                && $place->academicSession->start_date?->isFuture())
            ->values();

        // Promoted, repeated or finished is a result too. The family reads it
        // for a year whose last report card it may open: published, not
        // withheld, and nothing kept back for fees (ResultsWhenOwing).
        // Otherwise that year reads "Enrolled". Only the latest year waits: what
        // was decided for an older one shows in the class of the year after it.
        $lastTerm = Term::orderByDesc('term_number')->value('id');
        $kept = ResultsWhenOwing::keptFor([$studentModel->id]) !== [];
        $withheld = ResultHold::active()->where('student_id', $studentModel->id)->where('term_id', $lastTerm)->pluck('academic_session_id');
        $published = TermResult::whereIn('student_enrollment_id', $history->pluck('id'))
            ->where('term_id', $lastTerm)->where('is_published', true)->pluck('student_enrollment_id');
        $latest = $history->sortBy(fn (StudentEnrollment $place) => $place->academicSession?->start_date?->timestamp ?? 0)->last()?->academic_session_id;
        foreach ($history->groupBy('academic_session_id') as $yearId => $places) {
            $open = (int) $yearId !== (int) $latest
                || (! $kept && ! $withheld->contains($yearId) && $places->whereIn('id', $published)->isNotEmpty());
            // A term that ended is "completed" on every row but the year's
            // last, where it means the pupil has finished school.
            $last = $places->sortBy(fn (StudentEnrollment $place) => [(int) $place->term?->term_number, $place->id])->last();
            foreach ($places as $place) {
                $decided = in_array($place->status, ['promoted', 'repeated'], true) || ($place->status === 'completed' && $place->is($last));
                $place->setAttribute('status_shown', $decided && ! $open ? 'enrolled' : $place->status);
            }
        }

        // "Graduated" at the top, and the class gone from it, say the same as
        // the year's own line: they wait for the results too.
        $waiting = $studentModel->status === 'graduated'
            ? $history->first(fn (StudentEnrollment $place) => $place->status === 'completed' && $place->status_shown === 'enrolled')
            : null;
        $statusShown = $waiting ? 'active' : $studentModel->status;
        if ($waiting && ! $enrollment) {
            $enrollment = $waiting;
            $subjectCount = $enrollment->studentSubjects()->count();
        }

        return view('parent.student.show', compact(
            'studentModel', 'enrollment', 'feeBalance', 'subjectCount', 'history', 'statusShown'
        ));
    }
}
