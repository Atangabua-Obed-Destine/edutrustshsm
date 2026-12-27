<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\Income;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\StaffLoan;
use App\Services\PaymentAccountService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentAccountReportController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'payment-account-report';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('payment-account-report.view', ['cashflow', 'statement', 'summary', 'unlinked']),
            static::can('payment-account-report.link', ['link']),
        ];
    }

    public function __construct(private PaymentAccountService $accounts)
    {
    }

    /** Cross-account cash flow with filters; summary computed before pagination. */
    public function cashflow(Request $request)
    {
        $accounts = PaymentAccount::orderBy('title')->get();

        $query = PaymentAccountTransaction::with('paymentAccount')
            ->when($request->account_id, fn ($q, $v) => $q->where('payment_account_id', $v))
            ->when($request->date_from, fn ($q, $v) => $q->whereDate('transaction_date', '>=', $v))
            ->when($request->date_to, fn ($q, $v) => $q->whereDate('transaction_date', '<=', $v))
            ->when($request->transaction_type, fn ($q, $v) => $q->where('transaction_type', $v))
            ->when($request->payment_method, fn ($q, $v) => $q->where('payment_method', $v));

        $summaryBase = (clone $query);
        $totalCredit = (clone $summaryBase)->where('transaction_type', 'credit')->sum('amount');
        $totalDebit = (clone $summaryBase)->where('transaction_type', 'debit')->sum('amount');
        $summary = [
            'total_credit' => $totalCredit,
            'total_debit' => $totalDebit,
            'net_flow' => bcsub((string) $totalCredit, (string) $totalDebit, 2),
            'total_balance' => PaymentAccount::sum('current_balance'),
        ];

        // Each row's balance is that account's own balance after it, stored on
        // the row, so the order here can change without changing any figure.
        $list = new \App\Support\Listing($request, 'cashflow', __('Cash Flow Report'), [
            'date' => ['label' => __('Date'), 'sort' => 'payment_account_transactions.transaction_date', 'value' => fn ($t) => $t->transaction_date],
            'account' => ['label' => __('Account'),
                'sort' => fn ($q, $dir) => $q->orderBy(PaymentAccount::select('title')->whereColumn('payment_accounts.id', 'payment_account_transactions.payment_account_id')->limit(1), $dir),
                'value' => fn ($t) => $t->paymentAccount?->title],
            'description' => ['label' => __('Description'), 'sort' => 'payment_account_transactions.title', 'value' => fn ($t) => $t->shown_title],
            'method' => ['label' => __('Method'), 'sort' => 'payment_account_transactions.payment_method', 'value' => fn ($t) => say_code($t->payment_method, '')],
            'debit' => ['label' => __('Debit'), 'money' => true, 'value' => fn ($t) => $t->transaction_type === 'debit' ? $t->amount : null],
            'credit' => ['label' => __('Credit'), 'money' => true, 'value' => fn ($t) => $t->transaction_type === 'credit' ? $t->amount : null],
            'balance' => ['label' => __('Balance'), 'money' => true, 'value' => fn ($t) => $t->balance_after],
        ], default: 'date', defaultDir: 'desc', defaultPerPage: 50);

        $list->filters([
            __('Account') => $request->account_id ? $accounts->firstWhere('id', (int) $request->account_id)?->title : null,
            __('From') => $request->date_from,
            __('To') => $request->date_to,
            __('Type') => match ($request->transaction_type) { 'credit' => __('Credit'), 'debit' => __('Debit'), default => $request->transaction_type },
            __('Method') => say_code($request->payment_method, '') ?: null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $transactions = $list->paginate($query);

        return view('admin.payment-account.reports.cashflow', compact('accounts', 'transactions', 'summary', 'list'));
    }

    /**
     * Single-account statement for a date range: what the account held the
     * day before, every line by its own date, and what it held on the last
     * day, so that opening, in and out always make the closing.
     */
    public function statement(Request $request, PaymentAccount $payment_account)
    {
        $request->validate(['date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', 'after_or_equal:date_from']]);
        $from = $request->input('date_from') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('date_to') ?: now()->toDateString();

        // Back from what it holds now, so the statement up to today always ends
        // on the balance every other screen shows.
        $since = PaymentAccountTransaction::where('payment_account_id', $payment_account->id)->whereDate('transaction_date', '>=', $from);
        $opening = bcsub((string) $payment_account->current_balance, PaymentAccountTransaction::net(clone $since), 2);

        $transactions = $since->whereDate('transaction_date', '<=', $to)
            ->orderBy('transaction_date')->orderBy('id')
            ->get();

        $periodCredit = $transactions->where('transaction_type', 'credit')->sum('amount');
        $periodDebit = $transactions->where('transaction_type', 'debit')->sum('amount');

        return view('admin.payment-account.reports.statement', [
            'account' => $payment_account,
            'transactions' => $transactions,
            'opening' => $opening,
            'closing' => bcadd($opening, bcsub((string) $periodCredit, (string) $periodDebit, 2), 2),
            'periodCredit' => $periodCredit,
            'periodDebit' => $periodDebit,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /** Per-account credit/debit/net/count for a period + grand totals. */
    public function summary(Request $request)
    {
        // From the start of the fiscal year today falls in, as the other reports.
        $from = $request->input('date_from', \App\Models\FiscalYear::forDate(now()->toDateString())?->start_date?->toDateString() ?? now()->startOfYear()->toDateString());
        $to = $request->input('date_to', now()->toDateString());

        $rows = PaymentAccount::with('accountType')->orderBy('title')->get()->map(function ($acc) use ($from, $to) {
            $txns = $acc->transactions()->whereDate('transaction_date', '>=', $from)->whereDate('transaction_date', '<=', $to)->get();
            $credit = $txns->where('transaction_type', 'credit')->sum('amount');
            $debit = $txns->where('transaction_type', 'debit')->sum('amount');
            return (object) [
                'account' => $acc,
                'credit' => $credit,
                'debit' => $debit,
                'net' => bcsub((string) $credit, (string) $debit, 2),
                'count' => $txns->count(),
                'balance' => $acc->current_balance,
            ];
        });

        return view('admin.payment-account.reports.summary', compact('rows', 'from', 'to'));
    }

    /** Operational records not yet linked to any payment account. */
    public function unlinked(Request $request)
    {
        $accounts = PaymentAccount::active()->orderBy('title')->get();

        $incomes = Income::whereNull('payment_account_id')->get()->map(fn ($r) => $this->row(
            PaymentAccountTransaction::REF_INCOME, $r->id, $r->date, $r->amount, $r->title, 'credit', $r->payment_method, $r->reference
        ));
        $expenses = Expense::whereNull('payment_account_id')->get()->map(fn ($r) => $this->row(
            PaymentAccountTransaction::REF_EXPENSE, $r->id, $r->date, $r->amount, $r->title, 'debit', $r->payment_method, $r->reference
        ));
        // Only receipts that brought cash: not reversed, not pending, not
        // paid from a pupil's existing credit.
        $fees = Payment::whereNull('payment_account_id')
            ->where('verification_status', 'verified')
            ->whereNotIn('payment_method', \App\Models\Payment::NON_CASH_METHODS)
            ->get()->map(fn ($r) => $this->row(
            PaymentAccountTransaction::REF_FEE_PAYMENT, $r->id, $r->payment_date, $r->amount,
            'Fee Receipt ' . $r->receipt_number, 'credit', $r->payment_method, $r->transaction_ref
        ));

        // Paid payrolls whose cash outflow was never attached to an account.
        $payrolls = Payroll::where('status', Payroll::STATUS_PAID)
            ->whereNull('payment_account_id')->with('user')->get()
            ->map(fn ($r) => $this->row(
                PaymentAccountTransaction::REF_PAYROLL, $r->id, $r->pay_date, $r->net_salary,
                $this->salaryTitle($r),
                'debit', $r->payment_method, null
            ));

        $loans = StaffLoan::where('status', StaffLoan::STATUS_ACTIVE)->whereNull('payment_account_id')->with('user')->get()
            ->map(fn ($r) => $this->row(
                PaymentAccountTransaction::REF_STAFF_LOAN, $r->id, $r->given_on, $r->amount, $this->loanTitle($r), 'debit', null, null
            ));

        $merged = $incomes->concat($expenses)->concat($fees)->concat($payrolls)->concat($loans)
            ->sortByDesc('date')->values();

        $page = (int) $request->input('page', 1);
        $perPage = 25;
        $items = $merged->forPage($page, $perPage)->values();
        $records = new LengthAwarePaginator($items, $merged->count(), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return view('admin.payment-account.reports.unlinked', compact('records', 'accounts'));
    }

    /** Deferred linking: assign an account to an unlinked record. */
    public function link(Request $request)
    {
        $validated = $request->validate([
            // Every kind the list shows: one that cannot be linked must not be on it.
            'record_type'        => ['required', 'in:income,expense,fee_payment,payroll,staff_loan'],
            'record_id'          => ['required', 'integer'],
            'payment_account_id' => ['required', 'exists:payment_accounts,id'],
        ]);

        try {
            DB::transaction(function () use ($validated) {
                $account = PaymentAccount::findOrFail($validated['payment_account_id']);
                [$record, $amount, $date, $title, $direction, $method, $ref] = $this->resolveRecord(
                    $validated['record_type'], $validated['record_id']
                );

                if ($record->payment_account_id) {
                    throw new RuntimeException(__('This record is already linked to an account.'));
                }

                $meta = [
                    'transaction_date' => $date,
                    'title'            => $title,
                    'reference_type'   => $validated['record_type'],
                    'reference_id'     => $record->id,
                    'payment_method'   => $method,
                    'payment_reference' => $ref,
                ];

                if ($direction === 'credit') {
                    $this->accounts->credit($account, $amount, $meta);
                } else {
                    $this->accounts->debit($account, $amount, $meta);
                }

                $record->update(['payment_account_id' => $account->id]);

                AuditLog::log('linked', get_class($record), $record->id, null, [
                    'payment_account_id' => $account->id,
                ]);
            });
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('Transaction linked to account successfully.'));
    }

    private function resolveRecord(string $type, int $id): array
    {
        return match ($type) {
            PaymentAccountTransaction::REF_INCOME => (function () use ($id) {
                $r = Income::lockForUpdate()->findOrFail($id);
                return [$r, $r->amount, $r->date, 'Income - ' . $r->title, 'credit', $r->payment_method, $r->reference];
            })(),
            PaymentAccountTransaction::REF_EXPENSE => (function () use ($id) {
                $r = Expense::lockForUpdate()->findOrFail($id);
                return [$r, $r->amount, $r->date, 'Expense - ' . $r->title, 'debit', $r->payment_method, $r->reference];
            })(),
            PaymentAccountTransaction::REF_FEE_PAYMENT => (function () use ($id) {
                $r = Payment::lockForUpdate()->findOrFail($id);
                if ($r->verification_status !== 'verified' || in_array($r->payment_method, \App\Models\Payment::NON_CASH_METHODS, true)) {
                    throw new RuntimeException(__('Only a standing cash receipt can be linked to an account: this one was reversed, is pending, or was paid from credit.'));
                }
                return [$r, $r->amount, $r->payment_date, 'Fee Receipt ' . $r->receipt_number, 'credit', $r->payment_method, $r->transaction_ref];
            })(),
            PaymentAccountTransaction::REF_PAYROLL => (function () use ($id) {
                $r = Payroll::lockForUpdate()->findOrFail($id);
                if (! $r->isPaid()) {
                    throw new RuntimeException(__('This salary is not paid yet: no money has left. Pay it, and name the account there.'));
                }
                return [$r, $r->net_salary, $r->pay_date, $this->salaryTitle($r), 'debit', $r->payment_method, null];
            })(),
            PaymentAccountTransaction::REF_STAFF_LOAN => (function () use ($id) {
                $r = StaffLoan::lockForUpdate()->findOrFail($id);
                if ($r->status !== StaffLoan::STATUS_ACTIVE) {
                    throw new RuntimeException(__('This loan was cancelled: no money left for it.'));
                }
                return [$r, $r->amount, $r->given_on, $this->loanTitle($r), 'debit', null, null];
            })(),
        };
    }

    private function salaryTitle(Payroll $payslip): string
    {
        return __('Salary').' '.$payslip->salary_month.' - '.($payslip->user?->full_name ?? '');
    }

    private function loanTitle(StaffLoan $loan): string
    {
        return __(':kind to :name', ['kind' => __(StaffLoan::KINDS[$loan->kind] ?? 'Loan'), 'name' => $loan->user?->full_name ?? '']);
    }

    private function row(string $type, int $id, $date, $amount, $title, string $direction, $method, $ref): array
    {
        return [
            'record_type' => $type,
            'record_id' => $id,
            'date' => $date,
            'amount' => $amount,
            'title' => $title,
            'direction' => $direction,
            'method' => $method,
            'reference' => $ref,
        ];
    }
}
