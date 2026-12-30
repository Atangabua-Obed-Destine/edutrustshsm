<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AuditLog;
use App\Models\BankReconciliation;
use App\Models\Expense;
use App\Models\Income;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\StaffLoan;
use App\Models\TransactionMapping;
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
            static::can('journal-entry.create', ['prepareOpening']),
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
            // The day the balance was counted: the cash book starts there,
            // not on the day it was typed.
            'opening_date'    => ['nullable', 'date', 'before_or_equal:today'],
            'description'     => ['nullable', 'string', 'max:5000'],
            'status'          => ['required', 'boolean'],
        ], [
            'opening_date.before_or_equal' => __('The balance cannot be dated in the future.'),
        ]);
        $this->checkLedger($validated);

        $account = DB::transaction(function () use ($validated) {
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
                    'transaction_date' => $validated['opening_date'] ?? now()->toDateString(),
                    'title'            => PaymentAccountTransaction::OPENING_TITLE,
                    'reference_type'   => PaymentAccountTransaction::REF_DEPOSIT,
                ]);
            }

            return $account;
        });

        $done = redirect()->route('admin.payment-account.index')
            ->with('success', __('Payment account created successfully.'));

        // The cash book has the balance; the ledger does not yet.
        return (float) $account->opening_balance > 0 ? $done->with('opening_entry_for', $account->id) : $done;
    }

    /** Prepare, as a draft, the entry that puts a box's opening balance in the ledger. */
    public function prepareOpening(PaymentAccount $payment_account, \App\Services\Accounting\OpeningEntries $openings)
    {
        try {
            $entry = $openings->preparePaymentAccount($payment_account);
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.journal-entries.show', $entry)->with('success', $entry->is_posted
            ? __('This account\'s opening balance is already in the books.')
            : __('Draft entry prepared. Check the accounts, then post it.'));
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
            'description'     => ['nullable', 'string', 'max:5000'],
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
            'description' => ['label' => __('Description'), 'value' => fn ($t) => $t->shown_title],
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
            'description' => ($in ? __('Deposit into :account', ['account' => $account->title]) : __('Withdrawal from :account', ['account' => $account->title])).': '.$line->shown_title,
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
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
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

        // The opening line stands behind the opening entry made from it.
        if ($transaction->title === PaymentAccountTransaction::OPENING_TITLE && $transaction->reference_type === PaymentAccountTransaction::REF_DEPOSIT
            && ($opening = app(\App\Services\Accounting\OpeningEntries::class)->forPaymentAccount($transaction->paymentAccount))) {
            return back()->with('error', $opening->is_posted
                ? __('This opening balance is in the ledger through entry :n. Reverse that entry first.', ['n' => $opening->entry_number])
                : __('A draft opening entry, :n, was prepared from this balance. Delete that draft first.', ['n' => $opening->entry_number]));
        }

        \App\Support\ClosedMonth::keep($transaction->transaction_date);

        // A statement that was checked and completed shows this money: taking
        // the line away would leave the book short of what the bank holds.
        if ($statement = $this->reconciledOn($transaction)) {
            return back()->with('error', __('This line was not deleted: the statement of :date, already reconciled, shows this money. To correct it, record a new deposit or withdrawal dated today.', ['date' => format_date($statement)]));
        }

        DB::transaction(function () use ($transaction) {
            // What it was and what it was for stay on record. The date as
            // the day it names: as an instant it reads a day early in UTC.
            AuditLog::log('deleted', PaymentAccountTransaction::class, $transaction->id,
                ['transaction_date' => $transaction->transaction_date?->toDateString()] + $transaction->toArray(), null);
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

    /**
     * The date of the completed bank reconciliation in which the ledger entry
     * of this line was ticked, or null. Asked here and not in the service that
     * reverses entries: an expense whose category changes is reversed and
     * posted again, and that has to stay possible.
     */
    private function reconciledOn(PaymentAccountTransaction $line): ?string
    {
        $entryId = $line->reference_type
            ? TransactionMapping::where('transaction_type', $line->reference_type)->where('transaction_id', $line->id)->where('status', 'active')->value('journal_entry_id')
            : null;
        if (! $entryId) {
            return null;
        }

        return DB::table('bank_reconciliation_items as i')
            ->join('bank_reconciliations as r', 'r.id', '=', 'i.bank_reconciliation_id')
            ->join('journal_entry_lines as l', 'l.id', '=', 'i.journal_entry_line_id')
            ->where('l.journal_entry_id', $entryId)
            ->where('i.is_cleared', true)
            ->where('r.status', BankReconciliation::STATUS_COMPLETED)
            ->min('r.statement_date');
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
            'description'       => [Rule::requiredIf(MoneyReason::needsExplaining($request->input('reason'))), 'nullable', 'string', 'max:5000'],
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
        if ($validated['reason'] === MoneyReason::BOOK_ONLY && $this->hasUnlinkedRecordOn($account, $in)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['reason' => $in
                ? __('Nothing was saved. A receipt or an income already recorded is in the ledger on this account, but in no cash box or bank. Do not type it again: open Unlinked Transactions and use Link Account to put it in this book.')
                : __('Nothing was saved. An expense, a salary or a staff loan already recorded is in the ledger on this account, but in no cash box or bank. Do not type it again: open Unlinked Transactions and use Link Account to take it out of this book.')]);
        }
        $validated['other_side'] = MoneyReason::accountFor($account, $in, $validated['reason'], (int) ($validated['ledger_account_id'] ?? 0) ?: null);
        // Kept in English, and said in the reader's language where it is shown.
        $validated['title'] = ($validated['title'] ?? null) ?: MoneyReason::of($in)[$validated['reason']][0];

        return $validated;
    }

    /**
     * Money that has its own receipt, expense or salary is linked to the book
     * from the Unlinked list and never typed again: typed, the daybook would
     * have it twice. True when a standing record of this direction (the kinds
     * the Unlinked list shows) names no cash box or bank while its entry is on
     * this box's ledger account.
     *
     * Not every record on that list counts: one dated and posted before the
     * box was opened with money in it is in that opening balance already, and
     * stays on the list for good. Posted since, it is the gap Ledger Health
     * shows, and has to be linked.
     */
    private function hasUnlinkedRecordOn(PaymentAccount $account, bool $in): bool
    {
        $opened = $account->transactions()->where('reference_type', PaymentAccountTransaction::REF_DEPOSIT)
            ->where('title', PaymentAccountTransaction::OPENING_TITLE)->min('transaction_date');
        $opened = $opened ? \Illuminate\Support\Carbon::parse($opened)->toDateString() : null;
        $linked = PaymentAccount::where('chart_of_account_id', $account->chart_of_account_id)->min('ledger_linked_at');

        // $pieces: a fee receipt is posted piece by piece, under the ids of that table.
        $waiting = function ($records, string $date, array $types, ?string $pieces = null) use ($account, $opened, $linked): bool {
            $table = $records->getModel()->getTable();

            return $records->whereNull($table.'.payment_account_id')
                ->whereExists(fn ($q) => $q->from('transaction_mappings as m')
                    ->join('journal_entries as e', 'e.id', '=', 'm.journal_entry_id')
                    ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
                    ->when($pieces,
                        fn ($q) => $q->join($pieces.' as piece', 'piece.id', '=', 'm.transaction_id')->whereColumn('piece.payment_id', $table.'.id'),
                        fn ($q) => $q->whereColumn('m.transaction_id', $table.'.id'))
                    ->whereIn('m.transaction_type', $types)
                    ->where('m.status', 'active')
                    ->where('l.account_id', $account->chart_of_account_id)
                    ->when($opened, fn ($q) => $q->where(fn ($w) => $w->whereDate($table.'.'.$date, '>=', $opened)
                        ->when($linked, fn ($w) => $w->orWhere('e.created_at', '>=', $linked)))))
                ->exists();
        };

        if ($in) {
            // As on the Unlinked list: only receipts that brought cash.
            $receipts = fn () => Payment::where('verification_status', 'verified')->whereNotIn('payment_method', Payment::NON_CASH_METHODS);

            return $waiting(Income::query(), 'date', ['income'])
                || $waiting($receipts(), 'payment_date', ['fee_payment', 'arrears_collected'], 'payment_allocations')
                || $waiting($receipts(), 'payment_date', ['student_credit'], 'student_credits');
        }

        return $waiting(Expense::query(), 'date', ['expense'])
            || $waiting(Payroll::where('status', Payroll::STATUS_PAID), 'pay_date', ['payroll'])
            || $waiting(StaffLoan::where('status', StaffLoan::STATUS_ACTIVE), 'given_on', ['staff_loan']);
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
