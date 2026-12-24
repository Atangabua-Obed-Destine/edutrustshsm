<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\StudentCredit;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Applies credit a student is holding against fees they owe.
 *
 * Applying a credit records a Payment with method `student_credit`, which the
 * allocation observer posts as DR advances liability → CR revenue rather than
 * as a fresh cash receipt. The cash already arrived when the credit was
 * created; recording it again would double the school's takings.
 */
class StudentCreditService
{
    public function __construct(private PaymentRecorder $recorder)
    {
    }

    /**
     * Apply available credit to a student's outstanding fees.
     *
     * @param  int|null  $targetFeeId  settle this fee first, then spill over
     * @param  float|null  $amount     cap; defaults to everything available
     */
    public function apply(StudentEnrollment $enrollment, ?int $targetFeeId = null, ?float $amount = null): Payment
    {
        // The receipt goes on the enrolment the pupil is on now, even when
        // the credit was made on an earlier one.
        $enrollment = $enrollment->student?->payingEnrollment() ?? $enrollment;

        // Looked at, spent and written in one go, with the pupil's enrolment
        // and credits locked: two people using the same credit at the same
        // moment both saw it available, and the fees were paid twice with it.
        return DB::transaction(function () use ($enrollment, $targetFeeId, $amount) {
            StudentEnrollment::whereKey($enrollment->id)->lockForUpdate()->first();
            StudentCredit::ofPupil($enrollment->id)->lockForUpdate()->get();

            return $this->applyLocked($enrollment, $targetFeeId, $amount);
        });
    }

    private function applyLocked(StudentEnrollment $enrollment, ?int $targetFeeId, ?float $amount): Payment
    {
        $available = StudentCredit::availableFor($enrollment->id);

        if ($available < 0.01) {
            throw new RuntimeException(__('This student has no credit available.'));
        }

        // All the pupil owes, any year: the recorder settles the same fees.
        $outstanding = (float) StudentFee::whereIn(
            'student_enrollment_id',
            StudentEnrollment::where('student_id', $enrollment->student_id)->select('id')
        )->where('balance', '>', 0)->sum('balance');

        if ($outstanding < 0.01) {
            throw new RuntimeException(__('This student has no outstanding fees to apply credit to.'));
        }

        // Never draw more than is available, more than was asked for, or more
        // than is actually owed — otherwise applying credit would create a new
        // credit from its own overflow.
        $toApply = round(min($available, $amount ?? $available, $outstanding), 2);

        if ($toApply < 0.01) {
            throw new RuntimeException(__('There is nothing to apply.'));
        }

        return $this->pay($enrollment, $toApply, ['target_fee_id' => $targetFeeId, 'notes' => __('Applied from student credit')]);
    }

    /**
     * Apply credit to exactly these fees, for exactly these amounts.
     *
     * @param  array<int, float>  $amounts  student fee => amount
     */
    public function applyTo(StudentEnrollment $enrollment, array $amounts, string $note): Payment
    {
        $enrollment = $enrollment->student?->payingEnrollment() ?? $enrollment;

        return DB::transaction(function () use ($enrollment, $amounts, $note) {
            StudentEnrollment::whereKey($enrollment->id)->lockForUpdate()->first();
            StudentCredit::ofPupil($enrollment->id)->lockForUpdate()->get();

            return $this->pay($enrollment, round(array_sum($amounts), 2), [
                'allocations' => collect($amounts)->map(fn ($amount, $fee) => ['fee_id' => $fee, 'amount' => $amount])->values()->all(),
                'notes' => $note,
            ]);
        });
    }

    /** The receipt, and the credit drawn down by as much. */
    private function pay(StudentEnrollment $enrollment, float $amount, array $how): Payment
    {
        $payment = $this->recorder->record($how + [
            'student_enrollment_id' => $enrollment->id,
            'amount' => $amount,
            'payment_method' => 'student_credit',
            'payment_date' => now()->toDateString(),
        ]);

        // Less drawn than the receipt says: the credit was not there. Nothing
        // is kept, receipt included.
        if ($this->drawDown($enrollment->id, $amount) < $amount - 0.005) {
            throw new RuntimeException(__('This credit has just been used by someone else. Open the pupil again to see what is left.'));
        }

        return $payment;
    }

    /**
     * Draw an amount across a student's credits, oldest first.
     *
     * @return float the amount actually drawn
     */
    public function drawDown(int $enrollmentId, float $amount): float
    {
        $remaining = $amount;

        $credits = StudentCredit::ofPupil($enrollmentId)
            ->available()
            ->orderBy('id')
            ->get();

        foreach ($credits as $credit) {
            if ($remaining < 0.01) {
                break;
            }

            $remaining -= $credit->draw($remaining);
        }

        return round($amount - $remaining, 2);
    }
}
