<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetAllocation;
use App\Models\Expense;
use App\Models\Income;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Records an income or an expense the one way the Income and Expense screens
 * do, so anything else that records one (a bank charge or bank interest from
 * a bank reconciliation) has the same effects:
 *
 *   - the row is saved, and its observer posts the ledger entry through the
 *     category's mapping (TransactionAutoMapService);
 *   - the payment account (cash book) is credited or debited, refusing to
 *     overdraw it;
 *   - an expense is put on its budget line and the budget's spend recomputed.
 *
 * Every write runs in one transaction: a refusal undoes all of it.
 */
class IncomeExpenseRecorder
{
    public function __construct(private PaymentAccountService $accounts, private BudgetMatcher $budgets)
    {
    }

    /**
     * @param  array<string, mixed>  $data  validated expense attributes
     *
     * @throws RuntimeException when the allocation is overspent or the cash book is short
     */
    public function recordExpense(array $data, ?int $userId, ?UploadedFile $attach = null): Expense
    {
        $derived = $this->placeOnBudget($data);

        return DB::transaction(function () use ($data, $userId, $attach, $derived) {
            if (! $derived) {
                $this->assertAllocationFunds($data['budget_allocation_id'] ?? null, $data['amount']);
            }

            $expense = new Expense($data);
            $expense->status = true;
            $expense->created_by = $userId;
            if ($attach) {
                $expense->attach = $attach->store('accounts/expense', 'local');
            }
            $expense->save();

            $this->debitAccount($expense);
            $this->recomputeBudget($expense->budget_id, $expense->budget_allocation_id);

            return $expense;
        });
    }

    /**
     * @param  array<string, mixed>  $data  validated income attributes
     */
    public function recordIncome(array $data, ?int $userId, ?UploadedFile $attach = null): Income
    {
        return DB::transaction(function () use ($data, $userId, $attach) {
            $income = new Income($data);
            $income->status = true;
            $income->created_by = $userId;
            if ($attach) {
                $income->attach = $attach->store('accounts/income', 'local');
            }
            $income->save();

            $this->creditAccount($income);

            return $income;
        });
    }

    /**
     * Put the expense on its budget line.
     *
     * An allocation chosen by hand wins and is held to its remaining funds.
     * Otherwise the line is derived from the category and the date, and a
     * derived line is never a reason to refuse money already spent: it shows
     * as over-used instead.
     *
     * @return bool whether the line was derived rather than chosen
     */
    public function placeOnBudget(array &$data): bool
    {
        if (! empty($data['budget_allocation_id'])) {
            $alloc = BudgetAllocation::find($data['budget_allocation_id']);
            if ($alloc) {
                $data['budget_id'] = $alloc->budget_id;
            }

            return false;
        }

        return $this->budgets->fill($data);
    }

    /** An expense cannot exceed its allocation's remaining funds. */
    public function assertAllocationFunds(?int $allocationId, $amount, ?int $excludeExpenseId = null): void
    {
        if (! $allocationId) {
            return;
        }

        $alloc = BudgetAllocation::findOrFail($allocationId);
        $spentExcluding = $alloc->expenses()
            ->where('approval_status', '!=', 'rejected')
            ->when($excludeExpenseId, fn ($q) => $q->where('id', '!=', $excludeExpenseId))
            ->sum('amount');
        $available = bcsub((string) $alloc->allocated_amount, (string) $spentExcluding, 2);

        if (bccomp((string) $amount, $available, 2) > 0) {
            throw new RuntimeException(__('Expense exceeds the allocation\'s remaining funds (:amt).', ['amt' => number_format((float) $available, 2)]));
        }
    }

    /** Recompute spend on the affected allocation (cascades to its budget) and/or budget. */
    public function recomputeBudget(?int $budgetId, ?int $allocationId): void
    {
        if ($allocationId && $alloc = BudgetAllocation::find($allocationId)) {
            $alloc->updateSpentAmount();
        }
        if ($budgetId && $budget = Budget::find($budgetId)) {
            $budget->updateSpentAmount();
        }
    }

    /**
     * Debit the expense's payment account, if it has one. Throws when the
     * account has insufficient funds, rolling back the caller's transaction.
     */
    public function debitAccount(Expense $expense): void
    {
        if (! $expense->payment_account_id) {
            return;
        }

        $account = PaymentAccount::findOrFail($expense->payment_account_id);

        $this->accounts->debit($account, $expense->amount, [
            'transaction_date' => $expense->date,
            'title' => 'Expense - '.$expense->title,
            'reference_type' => PaymentAccountTransaction::REF_EXPENSE,
            'reference_id' => $expense->id,
            'payment_method' => $expense->payment_method,
            'payment_reference' => $expense->reference,
        ]);
    }

    /** Credit the income's payment account, if it has one. */
    public function creditAccount(Income $income): void
    {
        if (! $income->payment_account_id) {
            return;
        }

        $account = PaymentAccount::findOrFail($income->payment_account_id);

        $this->accounts->credit($account, $income->amount, [
            'transaction_date' => $income->date,
            'title' => 'Income - '.$income->title,
            'reference_type' => PaymentAccountTransaction::REF_INCOME,
            'reference_id' => $income->id,
            'payment_method' => $income->payment_method,
            'payment_reference' => $income->reference,
        ]);
    }
}
