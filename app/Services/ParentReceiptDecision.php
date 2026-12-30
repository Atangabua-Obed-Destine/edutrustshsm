<?php

namespace App\Services;

use App\Exceptions\AlreadyReviewed;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Support\ClosedMonth;
use App\Support\MoneyPlace;
use App\Support\PaymentReference;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Whether a receipt a parent sent in becomes a payment. The Payment
 * Submissions screen and the activity bubble's "Check parents' receipts" both
 * decide through here, so the two cannot drift apart.
 */
class ParentReceiptDecision
{
    public function __construct(private PaymentRecorder $recorder)
    {
    }

    /**
     * Receipts and other parent submissions carrying the same transaction
     * reference. Short references ("1", "ok") say nothing and are ignored.
     *
     * @return Collection<int, string> one line per earlier use
     */
    public function sameReference(ParentPaymentSubmission $submission): Collection
    {
        return PaymentReference::uses($submission->transaction_ref, $submission->payment_id, $submission->id)->pluck('text');
    }

    /** Where the money would go if it were approved now, and what would be left as credit. */
    public function plan(ParentPaymentSubmission $submission): array
    {
        return $submission->isPending() && $submission->enrollment
            ? $this->recorder->plan($submission->student_enrollment_id, (float) $submission->amount, $submission->student_fee_id)
            : ['lines' => [], 'allocated' => 0.0, 'credit' => 0.0];
    }

    /**
     * Record the official payment and allocate it.
     *
     * @param  array{payment_account_id?: ?int, accept_credit?: bool, reference_checked?: bool, place_checked?: bool}  $answers
     *
     * @throws AlreadyReviewed somebody else decided it first
     */
    public function approve(ParentPaymentSubmission $submission, array $answers, int $by): Payment
    {
        $accountId = $answers['payment_account_id'] ?? null;
        MoneyPlace::check($submission->payment_method, $accountId, (bool) ($answers['place_checked'] ?? false));

        // The same bank or mobile-money reference already paid for something:
        // most often one transfer sent in twice. The reviewer checks the
        // statement and says so before it can count again.
        if (! ($answers['reference_checked'] ?? false) && $this->sameReference($submission)->isNotEmpty()) {
            throw ValidationException::withMessages(['reference_checked' => __('This reference has already been used. Check the bank or mobile-money statement, then tick the box to confirm it is a different payment.')]);
        }

        // One transaction, with the pending check re-read under a row lock. The
        // payment used to be created in its own transaction and the submission
        // updated outside it, so a failure there left an orphaned receipt on a
        // still-pending submission, and a double-click recorded it twice.
        return DB::transaction(function () use ($submission, $answers, $accountId, $by) {
            $locked = $this->pending($submission);

            // Sent in for a month that has been closed since: the money is
            // recorded today, and the date on the proof stays in words.
            $closed = ClosedMonth::of($locked->payment_date);
            $payment = $this->recorder->record([
                'branch_id'             => $locked->branch_id,
                'student_enrollment_id' => $locked->student_enrollment_id,
                'target_fee_id'         => $locked->student_fee_id,
                'amount'                => $locked->amount,
                'payment_method'        => $locked->payment_method,
                'payment_date'          => $closed ? now()->toDateString() : $locked->payment_date,
                'payer_name'            => $locked->guardian->display_name,
                'payer_phone'           => $locked->guardian->primary_phone,
                'bank_name'             => $locked->bank_name,
                'transaction_ref'       => $locked->transaction_ref,
                'proof_document'        => $locked->receipt_path,
                'received_by'           => $by,
                'notes'                 => __('Approved from parent portal submission #:id', ['id' => $locked->id])
                    .($closed ? '. '.__('Paid on :date; :month is closed.', ['date' => format_date($locked->payment_date), 'month' => $closed]) : ''),
                'payment_account_id'    => $accountId,
                'accept_credit'         => (bool) ($answers['accept_credit'] ?? false),
            ]);

            $locked->update([
                'status'      => 'approved',
                'reviewed_by' => $by,
                'reviewed_at' => now(),
                'payment_id'  => $payment->id,
            ]);

            return $payment;
        });
    }

    /** @throws AlreadyReviewed somebody else decided it first */
    public function reject(ParentPaymentSubmission $submission, string $why, int $by): void
    {
        DB::transaction(fn () => $this->pending($submission)->update([
            'status'       => 'rejected',
            'reviewed_by'  => $by,
            'reviewed_at'  => now(),
            'review_notes' => $why,
        ]));
    }

    private function pending(ParentPaymentSubmission $submission): ParentPaymentSubmission
    {
        $locked = ParentPaymentSubmission::whereKey($submission->getKey())->lockForUpdate()->firstOrFail();

        return $locked->isPending() ? $locked : throw new AlreadyReviewed();
    }
}
