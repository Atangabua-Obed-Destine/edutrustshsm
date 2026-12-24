<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\StaffLoan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Giving and cancelling staff loans and salary advances (paxhitestbed
 * parity, 2026-11-23). Repayment happens on the payslips: each month's
 * instalment is a deduction line that, when the salary is paid, credits the
 * staff advances account back (PayrollAccountingService).
 *
 * Giving a loan:  the money leaves its payment account (cash book), and the
 * books record DR 425 Staff advances / CR that account's cash or bank.
 */
class StaffLoanService
{
    public function __construct(
        private PaymentAccountService $accounts,
        private TransactionAutoMapService $mapper,
    ) {
    }

    /** @param array{kind: string, title?: ?string, amount: float, instalment: float, start_month: string, given_on: string, payment_account_id?: ?int, note?: ?string} $data */
    public function give(User $staff, array $data): StaffLoan
    {
        $advances = ChartOfAccount::postable()->where('account_code', \App\Console\Commands\ChartSyscohada::current('425'))->first()
            ?? ChartOfAccount::postable()->where('account_code', 'like', '425%')->first();
        if (! $advances) {
            throw new RuntimeException(__('The staff advances account (425) is missing from the chart of accounts.'));
        }

        return DB::transaction(function () use ($staff, $data, $advances) {
            $loan = StaffLoan::create([
                'user_id' => $staff->id,
                'kind' => $data['kind'],
                'title' => ($data['title'] ?? null) ?: __(StaffLoan::KINDS[$data['kind']]),
                'amount' => $data['amount'],
                'instalment' => $data['instalment'],
                'start_month' => $data['start_month'].'-01',
                'given_on' => $data['given_on'],
                'status' => StaffLoan::STATUS_ACTIVE,
                'payment_account_id' => $data['payment_account_id'] ?? null,
                'note' => $data['note'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $cashId = null;
            if ($loan->payment_account_id) {
                $account = PaymentAccount::active()->whereKey($loan->payment_account_id)->lockForUpdate()->firstOrFail();
                $this->accounts->debit($account, $loan->amount, [
                    'transaction_date' => $data['given_on'],
                    'title' => __(':kind to :name', ['kind' => __(StaffLoan::KINDS[$loan->kind]), 'name' => $staff->full_name]),
                    'reference_type' => PaymentAccountTransaction::REF_STAFF_LOAN,
                    'reference_id' => $loan->id,
                ]);
                $cashId = PaymentAccount::ledgerAccountIdFor($account->id);
            }
            $cashId ??= ChartOfAccount::postable()->whereIn('account_code', ['571', '521'])->orderByDesc('account_code')->value('id');
            if (! $cashId) {
                throw new RuntimeException(__('No cash or bank account to pay the loan from.'));
            }

            $this->mapper->postBetween('staff_loan', $loan->id, $advances->id, (int) $cashId, [
                'amount' => $loan->amount,
                'date' => $data['given_on'],
                'description' => __(':kind to :name', ['kind' => __(StaffLoan::KINDS[$loan->kind]), 'name' => $staff->full_name]),
            ]);
            $loan->update(['journal_entry_id' => \App\Models\TransactionMapping::where('transaction_type', 'staff_loan')->where('transaction_id', $loan->id)->value('journal_entry_id')]);

            return $loan;
        });
    }

    /**
     * Cancel a loan given in error. Only while no payslip carries a
     * repayment of it: after that, it is repaid, not cancelled.
     */
    public function cancel(StaffLoan $loan): void
    {
        if ($loan->status !== StaffLoan::STATUS_ACTIVE) {
            throw new RuntimeException(__('This loan is already cancelled.'));
        }
        if ($loan->lines()->exists()) {
            throw new RuntimeException(__('A payslip already repays part of this loan, so it cannot be cancelled.'));
        }
        \App\Support\ClosedMonth::keep($loan->given_on);

        DB::transaction(function () use ($loan) {
            $this->accounts->reverseFor(PaymentAccountTransaction::REF_STAFF_LOAN, $loan->id);
            $this->mapper->reverse('staff_loan', $loan->id);
            $loan->update([
                'status' => StaffLoan::STATUS_CANCELLED,
                'reversal_entry_id' => \App\Models\JournalEntry::where('reference_type', 'staff_loan')->where('reference_id', $loan->id)
                    ->whereNotNull('reversed_entry_id')->latest('id')->value('id'),
            ]);
        });
    }
}
