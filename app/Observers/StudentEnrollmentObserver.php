<?php

namespace App\Observers;

use App\Models\StudentEnrollment;
use App\Services\BillReview;
use Illuminate\Support\Facades\Log;

class StudentEnrollmentObserver
{
    /**
     * Handle the StudentEnrollment "created" event.
     * Auto-assigns fees from configured fee structures.
     */
    public function created(StudentEnrollment $enrollment): void
    {
        if ($enrollment->status !== 'active') {
            return;
        }

        // Fees are billed for the year; a pupil gets a new enrolment row
        // each term. When this is a later term of the same year, the year's
        // fees and discounts move with the pupil. Otherwise the new row was
        // billed the year's tuition again, and last term's unpaid balance sat
        // on an enrolment the collection screen no longer shows. Payments
        // keep pointing at the enrolment they were taken on; their
        // allocations point at the fees, which is what moves.
        $earlier = StudentEnrollment::where('student_id', $enrollment->student_id)
            ->where('academic_session_id', $enrollment->academic_session_id)
            ->where('id', '!=', $enrollment->id)
            ->pluck('id');

        $question = null;
        if ($earlier->isNotEmpty()) {
            // Another class or residence than last term's, or a question
            // about the bill still open from then (round 4, M2).
            $last = StudentEnrollment::whereIn('id', $earlier)->latestOfYear()->first()
                ?? StudentEnrollment::whereIn('id', $earlier)->orderByDesc('id')->first();
            $question = StudentEnrollment::whereIn('id', $earlier)->billToReview()->latest('id')->first()?->bill_review;
            if (! $question && BillReview::placeOf($last->getAttributes()) !== BillReview::placeOf($enrollment->getAttributes())) {
                $question = BillReview::placeOf($last->getAttributes());
            }
            StudentEnrollment::whereIn('id', $earlier)->billToReview()->update(['bill_review' => null]);

            \App\Models\StudentFee::whereIn('student_enrollment_id', $earlier)->update(['student_enrollment_id' => $enrollment->id]);
            \App\Models\FeeDiscount::whereIn('student_enrollment_id', $earlier)->update(['student_enrollment_id' => $enrollment->id]);
            \App\Models\FeeDiscountRequest::whereIn('student_enrollment_id', $earlier)->update(['student_enrollment_id' => $enrollment->id]);
            // A family's advance moves too, or it sits on a past term where
            // nothing can apply it to this term's fees.
            \App\Models\StudentCredit::whereIn('student_enrollment_id', $earlier)->update(['student_enrollment_id' => $enrollment->id]);
        }

        if ($question) {
            app(BillReview::class)->raise($enrollment, $question);

            return;
        }

        try {
            $result = $enrollment->syncFees();

            // Nothing billed and nothing already there: the class has no fee
            // structure for this year. Say so rather than bill nobody quietly.
            if ($result['assigned'] === 0 && $result['skipped'] === 0
                && ! \App\Models\StudentFee::where('student_enrollment_id', $enrollment->id)->exists()) {
                $enrollment->loadMissing('classSection.form', 'academicSession');
                $this->notBilled($enrollment, __('no fee structure for :class in :year', [
                    'class' => $enrollment->classSection?->form?->name ?? $enrollment->classSection?->name ?? '?',
                    'year' => $enrollment->academicSession?->name ?? '',
                ]));
            }

            if ($result['assigned'] > 0) {
                Log::info('Auto-assigned fees for enrollment', [
                    'enrollment_id' => $enrollment->id,
                    'student_id' => $enrollment->student_id,
                    'session_id' => $enrollment->academic_session_id,
                    'assigned' => $result['assigned'],
                    'skipped' => $result['skipped'],
                    'categories' => $result['categories'],
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to auto-assign fees for enrollment', [
                'enrollment_id' => $enrollment->id,
                'student_id' => $enrollment->student_id,
                'error' => $e->getMessage(),
            ]);
            // The enrolment stands; the person who made it must know the
            // pupil was not billed (paxhitestbed round 4, point 3).
            // The detail (it can be raw SQL) stays in the log above.
            $this->notBilled($enrollment, __('billing failed, see Configuration Health'));
        }
    }

    /**
     * The pupil changed class, stream or residence: the subjects follow (A10),
     * and a bill that no longer fits is put up for review (M2). Here, so that
     * no screen that moves a pupil can forget it.
     */
    public function updated(StudentEnrollment $enrollment): void
    {
        if ($enrollment->status !== 'active' || ! $enrollment->wasChanged(['class_section_id', 'stream_id', 'residence_type'])) {
            return;
        }
        if ($enrollment->wasChanged(['class_section_id', 'stream_id'])) {
            $enrollment->followCurriculum();
        }
        app(BillReview::class)->raise($enrollment, BillReview::placeOf($enrollment->getRawOriginal()));
    }

    /**
     * Gather every pupil this request enrolled without billing into one
     * warning for whoever enrolled or promoted them. Configuration Health
     * lists them afterwards too, in case the warning is missed.
     */
    private function notBilled(StudentEnrollment $enrollment, string $reason): void
    {
        $name = $enrollment->student?->full_name ?? ('#'.$enrollment->student_id);
        $byReason = request()->attributes->get('unbilled_enrolments', []);
        $byReason[$reason][] = $name;
        request()->attributes->set('unbilled_enrolments', $byReason);

        // Only for a person's own action in a web request: not for a console
        // import, a seeder or a test's setup, where nobody reads the toast and
        // it would surface on whatever page is opened next.
        if (app()->bound('session') && request()->route() !== null && request()->hasSession()) {
            // Grouped by reason, at most ten names each: a class of sixty
            // moved at once is normal.
            $total = array_sum(array_map('count', $byReason));
            $lines = [];
            foreach ($byReason as $why => $names) {
                $shown = implode(', ', array_slice($names, 0, 10));
                if (count($names) > 10) {
                    $shown .= ' '.__('and :count more', ['count' => count($names) - 10]);
                }
                $lines[] = ucfirst($why).': '.$shown.'.';
            }
            session()->flash('warning', trans_choice(':count pupil enrolled but not billed.|:count pupils enrolled but not billed.', $total, ['count' => $total])
                ."\n".implode("\n", $lines)."\n".__('Set the fee structure, then bill them from Fee Structures; Configuration Health lists every pupil with no fee.'));
        }
    }
}
