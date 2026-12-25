<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Services\PaymentAccountService;
use App\Services\TransactionAutoMapService;
use App\Support\MoneyReason;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;

class PaymentAccountController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'payment-account';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('payment-account.view', ['accountBook']),
            static::can('payment-account.deposit', ['depositForm', 'deposit']),
            static::can('payment-account.withdraw', ['withdrawForm', 'withdraw']),
            static::can('payment-account.recompute', ['recompute']),
            static::can('payment-account.delete', ['destroyTransaction']),
        ];
    }

    public function __construct(private PaymentAccountService $accounts)
    {
    }

    public function index()
    {
        $accounts = PaymentAccount::with('accountType')->orderBy('title')->get();
        $totalBalance = $accounts->sum('current_balance');
        $unlinkedCount = $this->unlinkedCount();

        return view('admin.payment-account.index', compact('accounts', 'totalBalance', 'unlinkedCount'));
    }

    public function create()
    {
        $types = PaymentAccountType::where('status', true)->orderBy('title')->get();
        $ledgerAccounts = $this->ledgerAccounts();
        return view('admin.payment-account.create', compact('types', 'ledgerAccounts'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title'           => ['required', 'string', 'max:191'],
            'account_number'  => ['nullable', 'string', 'max:191'],
            'account_type_id' => ['required', 'exists:payment_account_types,id'],
            'chart_of_account_id' => $this->ledgerRule(),
            'opening_balance' => ['required', 'numeric', 'min:0'],
            'description'     => ['nullable', 'string'],
            'status'          => ['required', 'boolean'],
        ]);
        $this->checkLedger($validated);

        DB::transaction(function () use ($validated) {
            $account = PaymentAccount::create([
                'title'           => $validated['title'],
                'account_number'  => $validated['account_number'] ?? null,
                'account_type_id' => $validated['account_type_id'],
                'chart_of_account_id' => $validated['chart_of_account_id'] ?? null,
                'opening_balance' => $validated['opening_balance'],
                'current_balance' => 0,
                'description'     => $validated['description'] ?? null,
                'status'          => $validated['status'],
                'created_by'      => auth()->id(),
            ]);

            // Seed an opening-balance credit so the ledger reconciles from day one.
            if ((float) $validated['opening_balance'] > 0) {
                $this->accounts->credit($account, $validated['opening_balance'], [
                    'transaction_date' => now()->toDateString(),
                    'title'            => PaymentAccountTransaction::OPENING_TITLE,
                    'reference_type'   => PaymentAccountTransaction::REF_DEPOSIT,
                ]);
            }

        });

        return redirect()->route('admin.payment-account.index')
            ->with('success', __('Payment account created successfully.'));
    }

    public function edit(PaymentAccount $payment_account)
    {
        $types = PaymentAccountType::where('status', true)->orderBy('title')->get();
        return view('admin.payment-account.edit', ['account' => $payment_account, 'types' => $types, 'ledgerAccounts' => $this->ledgerAccounts()]);
    }

    public function update(Request $request, PaymentAccount $payment_account)
    {
        $validated = $request->validate([
            'title'           => ['required', 'string', 'max:191'],
            'account_number'  => ['nullable', 'string', 'max:191'],
            'account_type_id' => ['required', 'exists:payment_account_types,id'],
            'chart_of_account_id' => $this->ledgerRule(),
            'description'     => ['nullable', 'string'],
            'status'          => ['required', 'boolean'],
        ]);
        $validated['chart_of_account_id'] ??= null;
        if ((int) $validated['chart_of_account_id'] !== (int) $payment_account->chart_of_account_id || (int) $validated['account_type_id'] !== (int) $payment_account->account_type_id) {
            $this->checkLedger($validated);
        }

        // Note: opening_balance/current_balance are not editable here (would desync the ledger).
        $old = $payment_account->toArray();
        $payment_account->update($validated + ['updated_by' => auth()->id()]);


        return redirect()->route('admin.payment-account.index')
            ->with('success', __('Payment account updated successfully.'));
    }

    /** Class 5 detail accounts a cash box or bank account can be linked to (not 59, provisions). */
    private function ledgerAccounts()
    {
        return \App\Models\ChartOfAccount::postable()->where('account_code', 'like', '5%')
            ->where('account_code', 'not like', '59%')->orderBy('account_code')->get();
    }

    /** @return array<int, mixed> */
    private function ledgerRule(): array
    {
        return ['nullable', \App\Models\ChartOfAccount::postableRule()->where('class_number', 5)];
    }

    /** A bank account is not the cash account of the ledger, nor a cash box a bank (round 4, M18). */
    private function checkLedger(array $validated): void
    {
        $why = \App\Support\MoneyPlace::wrongLedger(
            PaymentAccountType::find($validated['account_type_id']),
            \App\Models\ChartOfAccount::find($validated['chart_of_account_id'] ?? null),
        );
        if ($why) {
            throw \Illuminate\Validation\ValidationException::withMessages(['chart_of_account_id' => $why]);
        }
    }

    public function destroy(PaymentAccount $payment_account)
    {
        if ($payment_account->transactions()->exists()) {
            return back()->with('error', __('Cannot delete an account that has transactions.'));
        }

        $old = $payment_account->toArray();
        $payment_account->delete();

        return redirect()->route('admin.payment-account.index')
            ->with('success', __('Payment account deleted successfully.'));
    }

    /** Account book — ledger for a single account. */
    public function accountBook(Request $request, PaymentAccount $payment_account)
    {
        // A running-balance ledger: each row's balance follows from the rows
        // before it, so the order is fixed (newest first) and not re-sortable.
        $query = $payment_account->transactions()->with('ledgerAccount')->getQuery();
        $sourceLabel = fn ($t) => $t->reference_type ? __(ucfirst(str_replace('_', ' ', $t->reference_type))) : __('Manual');

        $list = new \App\Support\Listing($request, 'account-book', __('Account Book').' · '.$payment_account->title, [
            'date' => ['label' => __('Date'), 'value' => fn ($t) => $t->transaction_date],
            'description' => ['label' => __('Description'), 'value' => fn ($t) => $t->reason ? __($t->title) : $t->title],
            'source' => ['label' => __('Source'), 'value' => $sourceLabel],
            'method' => ['label' => __('Method'), 'value' => fn ($t) => say_code($t->payment_method, '')],
            'debit' => ['label' => __('Debit'), 'money' => true, 'value' => fn ($t) => $t->transaction_type === 'debit' ? $t->amount : null],
            'credit' => ['label' => __('Credit'), 'money' => true, 'value' => fn ($t) => $t->transaction_type === 'credit' ? $t->amount : null],
            'balance' => ['label' => __('Balance'), 'money' => true, 'value' => fn ($t) => $t->balance_after],
        ], defaultPerPage: 50);
        $list->filters([__('Account') => $payment_account->title]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $transactions = $list->paginate($query);

        return view('admin.payment-account.account-book', ['account' => $payment_account, 'transactions' => $transactions, 'list' => $list]);
    }

    public function depositForm(PaymentAccount $payment_account)
    {
        return view('admin.payment-account.deposit', ['account' => $payment_account] + $this->reasons($payment_account, true));
    }

    /** What the form asks: what the money is for, and the ledger account that goes with it. */
    private function reasons(PaymentAccount $account, bool $in): array
    {
        $accounts = MoneyReason::accounts();

        return ['in' => $in, 'reasons' => MoneyReason::of($in, $account), 'ledgerAccounts' => $accounts, 'usual' => MoneyReason::usual($in, $accounts)];
    }

    /**
     * The entry in the ledger for money put in or taken out by hand: the cash
     * box or bank on one side, what the money is for on the other. Nothing
     * for an account that is not in the ledger.
     */
    private function post(PaymentAccountTransaction $line, PaymentAccount $account, bool $in): void
    {
        if (! $line->chart_of_account_id || ! $account->chart_of_account_id) {
            return;
        }
        [$debit, $credit] = $in ? [$account->chart_of_account_id, $line->chart_of_account_id] : [$line->chart_of_account_id, $account->chart_of_account_id];

        app(TransactionAutoMapService::class)->postBetween($line->reference_type, $line->id, (int) $debit, (int) $credit, [
            'amount' => $line->amount,
            'date' => $line->transaction_date->toDateString(),
            'description' => ($in ? __('Deposit into :account', ['account' => $account->title]) : __('Withdrawal from :account', ['account' => $account->title])).': '.__($line->title),
        ]);
    }

    public function deposit(Request $request, PaymentAccount $payment_account)
    {
        $validated = $this->validateMovement($request, $payment_account, true);

        DB::transaction(function () use ($request, $payment_account, $validated) {
            $line = $this->accounts->credit($payment_account, $validated['amount'], [
                'transaction_date' => $validated['transaction_date'],
                'title'            => $validated['title'],
                'description'      => $validated['description'] ?? null,
                'reference_type'   => PaymentAccountTransaction::REF_DEPOSIT,
                'reason'           => $validated['reason'],
                'chart_of_account_id' => $validated['other_side'],
                'payment_method'   => $validated['payment_method'] ?? null,
                'payment_reference' => $validated['payment_reference'] ?? null,
                'attach'           => $request->hasFile('attach')
                    ? $request->file('attach')->store('accounts/transactions', 'local') : null,
            ]);
            $this->post($line, $payment_account, true);
        });

        return redirect()->route('admin.payment-account.account-book', $payment_account)
            ->with('success', __('Deposit recorded successfully.'));
    }

    public function withdrawForm(PaymentAccount $payment_account)
    {
        return view('admin.payment-account.withdraw', ['account' => $payment_account] + $this->reasons($payment_account, false));
    }

    public function withdraw(Request $request, PaymentAccount $payment_account)
    {
        $validated = $this->validateMovement($request, $payment_account, false);

        try {
            DB::transaction(function () use ($request, $payment_account, $validated) {
                $line = $this->accounts->debit($payment_account, $validated['amount'], [
                    'transaction_date' => $validated['transaction_date'],
                    'title'            => $validated['title'],
                    'description'      => $validated['description'] ?? null,
                    'reference_type'   => PaymentAccountTransaction::REF_WITHDRAWAL,
                    'reason'           => $validated['reason'],
                    'chart_of_account_id' => $validated['other_side'],
                    'payment_method'   => $validated['payment_method'] ?? null,
                    'payment_reference' => $validated['payment_reference'] ?? null,
                    'attach'           => $request->hasFile('attach')
                        ? $request->file('attach')->store('accounts/transactions', 'local') : null,
                ]);
                $this->post($line, $payment_account, false);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.payment-account.account-book', $payment_account)
            ->with('success', __('Withdrawal recorded successfully.'));
    }

    /** Repair drift: recompute current_balance + balance_after from the ledger. */
    public function recompute(PaymentAccount $payment_account)
    {
        $new = $payment_account->recomputeBalance();
        return back()->with('success', __('Balance recomputed: ') . number_format($new, 2));
    }

    /** Delete a manual (unlinked) transaction; blocked for linked sources. */
    public function destroyTransaction(PaymentAccountTransaction $transaction)
    {
        if ($transaction->isLinked()) {
            return back()->with('error', __('This transaction is owned by its source record and cannot be deleted here.'));
        }

        \App\Support\ClosedMonth::keep($transaction->transaction_date);

        DB::transaction(function () use ($transaction) {
            // Its entry in the ledger goes back with it.
            if ($transaction->reference_type) {
                app(TransactionAutoMapService::class)->reverse($transaction->reference_type, $transaction->id);
            }
            $this->accounts->reverseTransaction($transaction);
            if ($transaction->attach) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($transaction->attach));
            }
        });

        return back()->with('success', __('Transaction deleted and balance adjusted.'));
    }

    private function validateMovement(Request $request, PaymentAccount $account, bool $in): array
    {
        $validated = $request->validate([
            'reason'            => ['required', Rule::in(array_keys(MoneyReason::of($in, $account)))],
            'ledger_account_id' => ['nullable', 'integer'],
            'amount'            => ['required', 'numeric', 'min:0.01'],
            'transaction_date'  => ['required', 'date', 'before_or_equal:today'],
            'title'             => ['nullable', 'string', 'max:191'],
            // "Something else" has to say what; a correction, why.
            'description'       => [Rule::requiredIf(MoneyReason::needsExplaining($request->input('reason'))), 'nullable', 'string'],
            'payment_method'    => ['nullable', 'string', 'max:191'],
            'payment_reference' => ['nullable', 'string', 'max:191'],
            'attach'            => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:20480'],
        ], [
            'reason.required' => $in ? __('Say what this money is.') : __('Say what the money is for.'),
            'description.required' => $request->input('reason') === MoneyReason::BOOK_ONLY
                ? __('Write in the description where the ledger has this money, and why the book does not.')
                : __('Write what it is in the description.'),
        ]);
        \App\Support\ClosedMonth::refuseNew($validated['transaction_date']);
        $validated['other_side'] = MoneyReason::accountFor($account, $in, $validated['reason'], (int) ($validated['ledger_account_id'] ?? 0) ?: null);
        // Kept in English, and said in the reader's language where it is shown.
        $validated['title'] = ($validated['title'] ?? null) ?: MoneyReason::of($in)[$validated['reason']][0];

        return $validated;
    }

    private function unlinkedCount(): int
    {
        return \App\Models\Income::whereNull('payment_account_id')->count()
            + \App\Models\Expense::whereNull('payment_account_id')->count()
            + \App\Models\Payment::whereNull('payment_account_id')->count()
            + \App\Models\Payroll::where('status', \App\Models\Payroll::STATUS_PAID)
                ->whereNull('payment_account_id')->count();
    }
}
