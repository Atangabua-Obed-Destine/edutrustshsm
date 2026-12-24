<?php

namespace App\Observers;

use App\Models\PaymentAllocation;
use App\Services\TransactionAutoMapService;

/**
 * Posts fee revenue to the ledger one ALLOCATION at a time.
 *
 * A Payment can be split across several fee categories, so posting the payment
 * as a whole (the previous behaviour) could only ever use one catch-all rule —
 * the ledger could not tell tuition from a PTA levy or boarding, which makes
 * per-category revenue and any receivables ageing impossible.
 *
 * Each allocation carries exactly one fee category, so each maps cleanly:
 * DR Cash/Bank → CR that category's revenue account, falling back to the
 * catch-all rule when a category has none configured.
 *
 * Note this posts only what was ALLOCATED. If a payment exceeds everything the
 * student owes, the remainder is not revenue and is deliberately left unposted
 * until it can be recorded as a student credit.
 */
class PaymentAllocationObserver
{
    public function __construct(private TransactionAutoMapService $mapper)
    {
    }

    public function created(PaymentAllocation $allocation): void
    {
        if ($this->fromOldSystem($allocation)) {
            return;
        }

        $this->mapper->autoMap(
            $this->mappingType($allocation),
            $allocation->id,
            $allocation->studentFee?->fee_category_id,
            $this->data($allocation)
        );
    }

    public function updated(PaymentAllocation $allocation): void
    {
        if ($allocation->wasChanged('amount') && ! $this->fromOldSystem($allocation)) {
            $this->mapper->remap(
                $this->mappingType($allocation),
                $allocation->id,
                $allocation->studentFee?->fee_category_id,
                $this->data($allocation)
            );
        }
    }

    public function deleted(PaymentAllocation $allocation): void
    {
        if ($this->fromOldSystem($allocation)) {
            return;
        }

        $this->mapper->reverse($this->mappingType($allocation), $allocation->id);
    }

    /**
     * Paid before the school moved to this system: the cash was received,
     * banked and booked there. The year's opening entry carries it, so a
     * posting here would count it twice.
     */
    private function fromOldSystem(PaymentAllocation $allocation): bool
    {
        return $allocation->payment?->payment_method === 'prior_system';
    }

    /**
     * Which posting rule this allocation follows.
     *
     * Money funded by an existing student credit is NOT a fresh cash receipt —
     * the cash arrived when the credit was created. It clears the advances
     * liability instead: DR 419 → CR revenue. Posting it as a normal fee
     * payment would record the same cash twice.
     */
    private function mappingType(PaymentAllocation $allocation): string
    {
        if ($allocation->payment?->payment_method === 'student_credit') {
            return 'credit_applied';
        }

        // A fee billed in a year from before the system was that year's
        // revenue, carried into the opening balances as money owed to the
        // school. Collecting it clears the receivable (DR Cash -> CR 411);
        // crediting revenue again would count it twice.
        return $allocation->studentFee?->enrollment?->academicSession?->is_recorded
            ? 'arrears_collected'
            : 'fee_payment';
    }

    /** @return array{amount: mixed, date: string, description: string} */
    private function data(PaymentAllocation $allocation): array
    {
        $payment = $allocation->payment;
        $category = $allocation->studentFee?->feeCategory?->name;

        return [
            'amount' => $allocation->amount,
            'date' => optional($payment?->payment_date)->toDateString() ?? now()->toDateString(),
            'payment_account_id' => $payment?->payment_account_id,
            'description' => trim(sprintf(
                '%s - %s',
                $category ? __('Fee payment').' ('.$category.')' : __('Fee payment'),
                $payment?->receipt_number ?? ''
            ), ' -'),
        ];
    }
}
