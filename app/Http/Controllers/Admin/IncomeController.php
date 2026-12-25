<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PtaLevyPayment;
use App\Services\IncomeExpenseRecorder;
use App\Services\PaymentAccountService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class IncomeController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'income';

    /** Payment method options shared across finance forms. */
    public const METHODS = ['Cash', 'Bank', 'MTN Mobile Money', 'Orange Money', 'Cheque', 'Other'];

    public function __construct(private PaymentAccountService $accounts, private IncomeExpenseRecorder $recorder)
    {
    }

    public function index(Request $request)
    {
        $categories = IncomeCategory::where('status', true)->orderBy('title')->get();

        $from = $request->input('from_date', now()->subYear()->toDateString());
        $to = $request->input('to_date', now()->toDateString());

        $query = Income::with(['category', 'paymentAccount'])
            ->whereBetween('date', [$from, $to]);

        if ($title = $request->input('title')) {
            \App\Support\Search::apply($query, $title, ['title', 'reference', 'note']);
        }
        if ($categoryId = $request->input('category_id')) {
            $query->where('category_id', $categoryId);
        }

        $total = (clone $query)->sum('amount');

        $list = $this->incomeList($request)->filters([
            __('Title') => $title ?: null,
            __('Category') => $categoryId ? $categories->firstWhere('id', (int) $categoryId)?->title : null,
            __('From Date') => $from,
            __('To Date') => $to,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $incomes = $list->paginate($query);

        return view('admin.account.income.index', compact('incomes', 'categories', 'from', 'to', 'total', 'list'));
    }

    /** The income list's columns: what sorts, and what an export writes. */
    private function incomeList(Request $request): \App\Support\Listing
    {
        return new \App\Support\Listing($request, 'incomes', __('Income List'), [
            'title' => ['label' => __('Title'), 'sort' => 'incomes.title', 'value' => fn ($i) => $i->title],
            'category' => ['label' => __('Category'),
                'sort' => fn ($q, $dir) => $q->orderBy(IncomeCategory::select('title')->whereColumn('income_categories.id', 'incomes.category_id')->limit(1), $dir),
                'value' => fn ($i) => $i->category?->title],
            'invoice_id' => ['label' => __('Invoice ID'), 'sort' => 'incomes.invoice_id', 'value' => fn ($i) => $i->invoice_id],
            'amount' => ['label' => __('Amount'), 'sort' => 'incomes.amount', 'money' => true, 'value' => fn ($i) => $i->amount],
            'date' => ['label' => __('Date'), 'sort' => 'incomes.date', 'value' => fn ($i) => $i->date],
            // Newest entered first, as before: a back-dated entry still shows at the top just after it is saved. Sort only, never exported.
            'added' => ['label' => __('Date'), 'sort' => 'incomes.id'],
            'method' => ['label' => __('Method'), 'sort' => 'incomes.payment_method', 'value' => fn ($i) => say_code($i->payment_method, '')],
            'account' => ['label' => __('Account'),
                'sort' => fn ($q, $dir) => $q->orderBy(PaymentAccount::select('title')->whereColumn('payment_accounts.id', 'incomes.payment_account_id')->limit(1), $dir),
                'value' => fn ($i) => $i->paymentAccount?->title ?? __('Unlinked')],
        ], default: 'added', defaultDir: 'desc');
    }

    public function create()
    {
        $categories = IncomeCategory::where('status', true)->orderBy('title')->get();
        $accounts = PaymentAccount::active()->orderBy('title')->get();
        $methods = self::METHODS;

        $budgetLines = \App\Models\BudgetLine::active()->postable()->where('section', 'income')->orderBy('code')->get();

        return view('admin.account.income.create', compact('categories', 'accounts', 'methods', 'budgetLines'));
    }

    public function store(Request $request)
    {
        $data = $this->validateIncome($request);
        \App\Support\ClosedMonth::refuseNew($data['date']);
        unset($data['attach']);

        // One way to record an income: bank interest from a bank
        // reconciliation goes through the same recorder.
        $this->recorder->recordIncome($data, auth()->id(), $request->file('attach'));

        return redirect()->route('admin.account.income.index')
            ->with('success', __('Income recorded successfully.'));
    }

    public function edit(Income $income)
    {
        $categories = IncomeCategory::where('status', true)->orderBy('title')->get();
        $accounts = PaymentAccount::active()->orderBy('title')->get();
        $methods = self::METHODS;

        $budgetLines = \App\Models\BudgetLine::active()->postable()->where('section', 'income')->orderBy('code')->get();

        return view('admin.account.income.edit', compact('income', 'categories', 'accounts', 'methods', 'budgetLines'));
    }

    public function update(Request $request, Income $income)
    {
        $data = $this->validateIncome($request, $income);
        $old = $income->toArray();

        DB::transaction(function () use ($request, $income, $data) {
            $replaced = null;
            if ($request->hasFile('attach')) {
                $replaced = $income->attach;
                $data['attach'] = $request->file('attach')->store('accounts/income', 'local');
            }

            $data['updated_by'] = auth()->id();
            $income->fill($data);
            // Only a change of money rewrites its line in the cash book:
            // take the old one out, then put it in again (no drift).
            $money = $income->movesMoney();
            if ($money) {
                $this->notAPtaPayment($income);
            }
            $income->save();
            if ($money) {
                $this->accounts->reverseFor(PaymentAccountTransaction::REF_INCOME, $income->id);
                $this->linkToAccount($income);
            }
            if ($replaced) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($replaced));
            }
        });


        return redirect()->route('admin.account.income.index')
            ->with('success', __('Income updated successfully.'));
    }

    public function destroy(Income $income)
    {
        $this->notAPtaPayment($income);
        $old = $income->toArray();

        DB::transaction(function () use ($income) {
            $income->delete();
            $this->accounts->reverseFor(PaymentAccountTransaction::REF_INCOME, $income->id);
            if ($income->attach) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($income->attach));
            }
        });


        return redirect()->route('admin.account.income.index')
            ->with('success', __('Income deleted successfully.'));
    }

    /**
     * The school's side of a PTA levy payment follows that payment: changed
     * here alone, the pupil would still be shown as having paid it.
     */
    private function notAPtaPayment(Income $income): void
    {
        if ($payment = PtaLevyPayment::where('income_id', $income->id)->first()) {
            throw new HttpResponseException(back()->withInput()->with('error', __('This income is PTA receipt :receipt. Open the levy under PTA Management and take the payment back there; the income goes with it.', ['receipt' => $payment->receipt_ref])));
        }
    }

    private function validateIncome(Request $request, ?Income $income = null): array
    {
        $data = $request->validate([
            'category_id'        => ['required', 'exists:income_categories,id'],
            'budget_line_id'     => ['nullable', 'exists:budget_lines,id'],
            'title'              => ['required', 'string', 'max:191'],
            'invoice_id'         => ['nullable', 'string', 'max:191'],
            'amount'             => ['required', 'numeric', 'min:0.01'],
            'date'               => ['required', 'date', 'before_or_equal:today'],
            'reference'          => ['nullable', 'string', 'max:191'],
            'payment_method'     => ['nullable', 'string', 'max:191'],
            // One recorded without an account before now stays as it is: it is on the Unlinked screen.
            'payment_account_id' => $income && ! $income->payment_account_id ? ['nullable', 'exists:payment_accounts,id'] : \App\Services\PaymentRecorder::accountRules(),
            'note'               => ['nullable', 'string', 'max:5000'],
            'attach'             => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf,doc,docx,xls,xlsx,csv,zip', 'max:20480'],
        ], ['payment_account_id.required' => __('Choose the cash box or bank account the money went into.')]);

        // Asked again only when the method or the account changes.
        $method = $data['payment_method'] ?? null;
        $account = $data['payment_account_id'] ?? null;
        if (! $income || $income->payment_method !== $method || (int) $income->payment_account_id !== (int) $account) {
            \App\Support\MoneyPlace::check($method, $account, $request->boolean('place_checked'));
        }

        return $data;
    }

    /**
     * Credit the chosen payment account for this income (if any), inside the
     * caller's DB transaction.
     */
    private function linkToAccount(Income $income): void
    {
        // Shared with bank interest posted from a bank reconciliation.
        $this->recorder->creditAccount($income);
    }
}
