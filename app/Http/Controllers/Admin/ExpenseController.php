<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\Budget;
use App\Models\BudgetAllocation;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Services\BudgetMatcher;
use App\Services\IncomeExpenseRecorder;
use App\Services\PaymentAccountService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ExpenseController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'expense';

    public function __construct(private PaymentAccountService $accounts, private BudgetMatcher $budgets,
        private IncomeExpenseRecorder $recorder)
    {
    }

    public function index(Request $request)
    {
        $categories = ExpenseCategory::where('status', true)->orderBy('title')->get();

        $from = $request->input('from_date', now()->subYear()->toDateString());
        $to = $request->input('to_date', now()->toDateString());

        $query = Expense::with(['category', 'paymentAccount'])
            ->whereBetween('date', [$from, $to]);

        if ($title = $request->input('title')) {
            \App\Support\Search::apply($query, $title, ['title', 'reference', 'note']);
        }
        if ($categoryId = $request->input('category_id')) {
            $query->where('category_id', $categoryId);
        }

        $total = (clone $query)->sum('amount');

        $list = $this->expenseList($request)->filters([
            __('Title') => $title ?: null,
            __('Category') => $categoryId ? $categories->firstWhere('id', (int) $categoryId)?->title : null,
            __('From Date') => $from,
            __('To Date') => $to,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $expenses = $list->paginate($query);

        return view('admin.account.expense.index', compact('expenses', 'categories', 'from', 'to', 'total', 'list'));
    }

    /** The expense list's columns: what sorts, and what an export writes. */
    private function expenseList(Request $request): \App\Support\Listing
    {
        return new \App\Support\Listing($request, 'expenses', __('Expense List'), [
            'title' => ['label' => __('Title'), 'sort' => 'expenses.title', 'value' => fn ($e) => $e->title],
            'category' => ['label' => __('Category'),
                'sort' => fn ($q, $dir) => $q->orderBy(ExpenseCategory::select('title')->whereColumn('expense_categories.id', 'expenses.category_id')->limit(1), $dir),
                'value' => fn ($e) => $e->category?->title],
            'invoice_id' => ['label' => __('Invoice ID'), 'sort' => 'expenses.invoice_id', 'value' => fn ($e) => $e->invoice_id],
            'amount' => ['label' => __('Amount'), 'sort' => 'expenses.amount', 'money' => true, 'value' => fn ($e) => $e->amount],
            'date' => ['label' => __('Date'), 'sort' => 'expenses.date', 'value' => fn ($e) => $e->date],
            // Newest entered first, as before: a back-dated entry still shows at the top just after it is saved. Sort only, never exported.
            'added' => ['label' => __('Date'), 'sort' => 'expenses.id'],
            'method' => ['label' => __('Method'), 'sort' => 'expenses.payment_method', 'value' => fn ($e) => say_code($e->payment_method, '')],
            'account' => ['label' => __('Account'),
                'sort' => fn ($q, $dir) => $q->orderBy(PaymentAccount::select('title')->whereColumn('payment_accounts.id', 'expenses.payment_account_id')->limit(1), $dir),
                'value' => fn ($e) => $e->paymentAccount?->title ?? __('Unlinked')],
        ], default: 'added', defaultDir: 'desc');
    }

    public function create()
    {
        $categories = ExpenseCategory::where('status', true)->orderBy('title')->get();
        $accounts = PaymentAccount::active()->orderBy('title')->get();
        $methods = IncomeController::METHODS;
        $budgets = Budget::where('status', 'active')->orderBy('title')->get();

        $budgetLines = \App\Models\BudgetLine::active()->postable()->whereIn('section', ['expenditure', 'capital'])->orderBy('code')->get();

        return view('admin.account.expense.create', compact('categories', 'accounts', 'methods', 'budgets', 'budgetLines'));
    }

    public function store(Request $request)
    {
        $data = $this->validateExpense($request);
        \App\Support\ClosedMonth::refuseNew($data['date']);
        $this->checkSalaryOverlap($request, $data);
        unset($data['attach']);

        try {
            // One way to record an expense: the bank reconciliation records
            // its bank charges through the same recorder.
            $this->recorder->recordExpense($data, auth()->id(), $request->file('attach'));
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.account.expense.index')
            ->with('success', __('Expense recorded successfully.'));
    }

    public function edit(Expense $expense)
    {
        $categories = ExpenseCategory::where('status', true)->orderBy('title')->get();
        $accounts = PaymentAccount::active()->orderBy('title')->get();
        $methods = IncomeController::METHODS;
        $budgets = Budget::where('status', 'active')->orderBy('title')->get();
        $allocations = $expense->budget_id
            ? BudgetAllocation::with('expenseCategory')->where('budget_id', $expense->budget_id)->get()
            : collect();

        $budgetLines = \App\Models\BudgetLine::active()->postable()->whereIn('section', ['expenditure', 'capital'])->orderBy('code')->get();

        return view('admin.account.expense.edit', compact('expense', 'categories', 'accounts', 'methods', 'budgets', 'allocations', 'budgetLines'));
    }

    public function update(Request $request, Expense $expense)
    {
        $data = $this->validateExpense($request, $expense);
        // Only a change that could make it a double count is questioned: a
        // note or a receipt added to an old salary expense is not.
        $moved = (int) $data['category_id'] !== (int) $expense->category_id
            || \Illuminate\Support\Carbon::parse($data['date'])->toDateString() !== \Illuminate\Support\Carbon::parse($expense->date)->toDateString()
            || abs((float) $data['amount'] - (float) $expense->amount) > 0.004;
        if ($moved) {
            $this->checkSalaryOverlap($request, $data, $expense);
        } else {
            unset($data['salary_expense_checked']);
        }
        // Re-derived on every edit: a changed date or category may move the
        // expense to another line, or off the budget altogether.
        $data['budget_id'] = null;
        $data['budget_allocation_id'] = $data['budget_allocation_id'] ?? null;
        $derived = $this->normalizeBudget($data);
        $old = $expense->toArray();
        $oldBudgetId = $expense->budget_id;
        $oldAllocationId = $expense->budget_allocation_id;

        try {
            DB::transaction(function () use ($request, $expense, $data, $oldBudgetId, $oldAllocationId, $derived) {
                if (! $derived) {
                    $this->assertAllocationFunds($data['budget_allocation_id'] ?? null, $data['amount'], $expense->id);
                }
                $replaced = null;
                if ($request->hasFile('attach')) {
                    $replaced = $expense->attach;
                    $data['attach'] = $request->file('attach')->store('accounts/expense', 'local');
                }

                $data['updated_by'] = auth()->id();
                $expense->fill($data);
                // Only a change of money rewrites its line in the cash book.
                $money = $expense->movesMoney();
                $expense->save();
                if ($money) {
                    $this->accounts->reverseFor(PaymentAccountTransaction::REF_EXPENSE, $expense->id);
                    $this->linkToAccount($expense);
                }
                if ($replaced) {
                    DB::afterCommit(fn () => Storage::disk('local')->delete($replaced));
                }

                // Recompute both the new and the old budget/allocation (handles re-linking).
                $this->recompute($expense->budget_id, $expense->budget_allocation_id);
                $this->recompute($oldBudgetId, $oldAllocationId);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }


        return redirect()->route('admin.account.expense.index')
            ->with('success', __('Expense updated successfully.'));
    }

    public function destroy(Expense $expense)
    {
        $old = $expense->toArray();
        $budgetId = $expense->budget_id;
        $allocationId = $expense->budget_allocation_id;

        DB::transaction(function () use ($expense, $budgetId, $allocationId) {
            $expense->delete();
            $this->accounts->reverseFor(PaymentAccountTransaction::REF_EXPENSE, $expense->id);
            if ($expense->attach) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($expense->attach));
            }

            // Recompute after delete (source-of-truth, no drift).
            $this->recompute($budgetId, $allocationId);
        });


        return redirect()->route('admin.account.expense.index')
            ->with('success', __('Expense deleted successfully.'));
    }

    private function validateExpense(Request $request, ?Expense $expense = null): array
    {
        $data = $request->validate([
            'category_id'        => ['required', 'exists:expense_categories,id'],
            'title'              => ['required', 'string', 'max:191'],
            'invoice_id'         => ['nullable', 'string', 'max:191'],
            'amount'             => ['required', 'numeric', 'min:0.01'],
            'date'               => ['required', 'date', 'before_or_equal:today'],
            'reference'          => ['nullable', 'string', 'max:191'],
            'payment_method'     => ['nullable', 'string', 'max:191'],
            // One recorded without an account before now stays as it is: it is on the Unlinked screen.
            'payment_account_id' => $expense && ! $expense->payment_account_id ? ['nullable', 'exists:payment_accounts,id'] : \App\Services\PaymentRecorder::accountRules(),
            'budget_line_id'     => ['nullable', 'exists:budget_lines,id'],
            'budget_id'          => ['nullable', 'exists:budgets,id'],
            'budget_allocation_id' => ['nullable', 'exists:budget_allocations,id'],
            'note'               => ['nullable', 'string', 'max:5000'],
            'attach'             => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf,doc,docx,xls,xlsx,csv,zip', 'max:20480'],
            'salary_expense_checked' => ['nullable', 'boolean'],
        ], ['payment_account_id.required' => __('Choose the cash box or bank account it was paid from.')]);
        $this->checkPlace($request, $data, $expense);

        return $data;
    }

    /** Asked again only when the method or the account changes. */
    private function checkPlace(Request $request, array $data, ?Expense $expense): void
    {
        $method = $data['payment_method'] ?? null;
        $account = $data['payment_account_id'] ?? null;
        if (! $expense || $expense->payment_method !== $method || (int) $expense->payment_account_id !== (int) $account) {
            \App\Support\MoneyPlace::check($method, $account, $request->boolean('place_checked'));
        }
    }

    /**
     * A salary recorded as an expense when payroll pays it too is counted
     * twice (paxhitestbed round 4, point 10). Refused once that month's
     * payroll is paid; otherwise it must be ticked as not paid through
     * payroll. Other staff costs are not questioned (SalaryOverlap).
     */
    private function checkSalaryOverlap(Request $request, array &$data, ?Expense $expense = null): void
    {
        $checked = (bool) ($data['salary_expense_checked'] ?? false);
        unset($data['salary_expense_checked']);

        $overlap = app(\App\Services\SalaryOverlap::class);
        if (! $overlap->isSalaryCategory((int) $data['category_id'])) {
            return;
        }
        $month = \Illuminate\Support\Carbon::parse($data['date'])->format('Y-m');
        $paid = $overlap->paidPayrolls($month);
        if ($paid->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['category_id' => __(
                'The payroll of :month is already paid (:count payslips), so this salary would be counted twice. Pay any balance through Payroll, or record this under a category that is not salaries.',
                ['month' => \Illuminate\Support\Carbon::parse($month.'-01')->translatedFormat('F Y'), 'count' => $paid->count()]
            )]);
        }
        if (! $checked) {
            // Salaries are often typed early the next month: name last month's
            // paid payroll too, which may be the same money.
            $previous = \Illuminate\Support\Carbon::parse($month.'-01')->subMonthNoOverflow()->format('Y-m');
            $paidBefore = $overlap->paidPayrolls($previous);
            $message = __('This category is for salaries. If staff are paid through Payroll, this salary will be counted twice. Tick the box to confirm it is not paid through Payroll.');
            if ($paidBefore->isNotEmpty()) {
                $message = __(':month\'s payroll was paid on :date (:count payslips): is this the same money?', [
                    'month' => \Illuminate\Support\Carbon::parse($previous.'-01')->translatedFormat('F Y'),
                    'date' => format_date($paidBefore->max('pay_date')),
                    'count' => $paidBefore->count(),
                ]).' '.$message;
            }
            throw \Illuminate\Validation\ValidationException::withMessages(['salary_expense_checked' => $message]);
        }
    }

    /*
     * The rules below live in IncomeExpenseRecorder, shared with every other
     * place an expense is recorded (bank charges from a bank reconciliation).
     */

    /** @return bool whether the budget line was derived rather than chosen */
    private function normalizeBudget(array &$data): bool
    {
        return $this->recorder->placeOnBudget($data);
    }

    private function assertAllocationFunds(?int $allocationId, $amount, ?int $excludeExpenseId = null): void
    {
        $this->recorder->assertAllocationFunds($allocationId, $amount, $excludeExpenseId);
    }

    private function recompute(?int $budgetId, ?int $allocationId): void
    {
        $this->recorder->recomputeBudget($budgetId, $allocationId);
    }

    private function linkToAccount(Expense $expense): void
    {
        $this->recorder->debitAccount($expense);
    }
}
