<?php

namespace App\Services;

use App\Models\DefaultAccountMapping;
use App\Models\Expense;
use App\Models\Payroll;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The same salary entered twice: once as an expense and once through
 * payroll (paxhitestbed round 4, point 10).
 *
 * A salary expense is one whose category posts to 661 (salaries) or files
 * on the budget's payroll line. Other staff costs (bonuses, allowances,
 * employer charges, 662-668) are not salaries and are never questioned.
 * Schools that do not use Payroll pay salaries as expenses, so nothing here
 * refuses that on its own:
 *  - an expense is refused only when that month's payroll is already paid;
 *    otherwise it must be ticked as checked;
 *  - paying a payroll must be ticked as checked when a salary expense is
 *    already recorded in its month or the next.
 * Paying salaries owed (422) or tax is neither, and is not touched.
 */
class SalaryOverlap
{
    public function isSalaryCategory(?int $expenseCategoryId): bool
    {
        if (! $expenseCategoryId) {
            return false;
        }
        $mapping = DefaultAccountMapping::with(['debitAccount', 'budgetLine'])
            ->where('mapping_type', 'expense')->where('category_id', $expenseCategoryId)->where('status', 'active')->first();
        if (! $mapping) {
            return false;
        }

        return str_starts_with((string) $mapping->debitAccount?->account_code, '661') || (bool) $mapping->budgetLine?->is_payroll;
    }

    /** Payslips of $month (Y-m) already paid. */
    public function paidPayrolls(string $month): Collection
    {
        return Payroll::with('user')->where('salary_month', $month)->get()->filter->isPaid()->values();
    }

    /**
     * Salary expenses dated in $month or the month after (salaries are often
     * paid early the next month).
     */
    public function salaryExpensesNear(string $month, ?int $exceptExpenseId = null): Collection
    {
        $from = Carbon::parse($month.'-01')->startOfMonth();
        $to = $from->copy()->addMonthNoOverflow()->endOfMonth();
        $salaryCategories = DefaultAccountMapping::with(['debitAccount', 'budgetLine'])
            ->where('mapping_type', 'expense')->where('status', 'active')->whereNotNull('category_id')->get()
            ->filter(fn ($m) => str_starts_with((string) $m->debitAccount?->account_code, '661') || (bool) $m->budgetLine?->is_payroll)
            ->pluck('category_id');

        return Expense::whereIn('category_id', $salaryCategories)
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->when($exceptExpenseId, fn ($q) => $q->where('id', '!=', $exceptExpenseId))
            ->orderBy('date')->get();
    }

    /** "Title (date, amount)" for a message. */
    public function describe(Collection $expenses): string
    {
        return $expenses->map(fn (Expense $e) => $e->title.' ('.format_date($e->date).', '.format_amount($e->amount).')')->implode('; ');
    }
}
