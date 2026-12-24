<?php

namespace App\Services\Accounting;

use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BudgetLine;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\ExpenseCategory;
use App\Models\IncomeCategory;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PaymentAccount;
use App\Models\TransactionMapping;
use App\Services\IncomeExpenseRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Bank reconciliation: does the bank statement agree with the books?
 * (paxhitestbed parity, 2026-11-24; its BankReconciliationService is the
 * reference, adapted to this schema.)
 *
 * The accountant picks a bank, cash or mobile money account (class 5, not 59)
 * and enters the statement's date, closing balance and reference. Every
 * posted ledger line on that account up to the statement date that no
 * completed reconciliation of the account has already cleared is listed, as
 * a signed amount: + money in (a debit), - money out (a credit). Uncleared
 * lines of an earlier reconciliation are offered again.
 *
 * The accountant ticks the lines that appear on the statement. What is left
 * unticked is timing:
 *
 *   deposits in transit   unticked money in: in the books, not yet at the bank
 *   outstanding payments  unticked money out: in the books, not yet at the bank
 *
 *   statement closing + deposits in transit - outstanding payments
 *     = adjusted bank balance
 *   difference = adjusted bank balance - book balance
 *
 * The book balance is the account's posted ledger balance at the statement
 * date (debit - credit), read the way FinancialStatements reads every
 * balance: from posted lines only, never chart_of_accounts.opening_balance
 * or current_balance (an opening balance is itself a posted entry).
 *
 * Bank charges or interest on the statement and not yet in the books are
 * posted from here, through the review dialog, as a real Expense (charges) or
 * Income (interest) under a category the accountant picks, recorded by the
 * same IncomeExpenseRecorder the Expense and Income screens use: the ledger
 * posts through the category's mapping, the cash book moves, the budget sheet
 * counts it. When no payment account is linked to the ledger account there is
 * no cash book to move, so a direct entry is posted instead (and the preview
 * says so). Either way the bank-side line joins the reconciliation already
 * ticked, flagged as an adjustment.
 *
 * Only a nil difference completes. Completing freezes the figures; a completed
 * reconciliation is never edited or deleted, and its ticked lines are never
 * offered again. Deleting one in progress removes its items, never a posting.
 */
class BankReconciliationService
{
    use Concerns\PostsJournalEntries;
    use Concerns\Previews;

    public const KIND_CHARGE = 'charge';
    public const KIND_INTEREST = 'interest';

    public function __construct(private IncomeExpenseRecorder $recorder)
    {
    }

    /* ---- accounts --------------------------------------------------- */

    /** Bank, cash and mobile money accounts that can be reconciled: class 5 detail accounts, not 59. */
    public function accounts(): Collection
    {
        return ChartOfAccount::where('account_code', 'like', '5%')
            ->where('account_code', 'not like', '59%')
            ->where('account_category', 'detail')
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();
    }

    /** The account's posted ledger balance (debit - credit) at the end of $asOf. */
    public function bookBalance(int $accountId, string $asOf): float
    {
        return round((float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $accountId)
            ->where('e.is_posted', true)
            ->whereNull('e.deleted_at')
            ->whereDate('e.entry_date', '<=', $asOf)
            ->sum(DB::raw('l.debit - l.credit')), 2);
    }

    public function lastCompleted(int $chartOfAccountId): ?BankReconciliation
    {
        return BankReconciliation::where('chart_of_account_id', $chartOfAccountId)
            ->where('status', BankReconciliation::STATUS_COMPLETED)
            ->orderByDesc('statement_date')->orderByDesc('id')
            ->first();
    }

    /** The statement date (Y-m-d) the account was last reconciled to, or null. */
    public function lastCompletedDate(int $chartOfAccountId): ?string
    {
        return $this->lastCompleted($chartOfAccountId)?->statement_date?->toDateString();
    }

    public function inProgress(int $chartOfAccountId): ?BankReconciliation
    {
        return BankReconciliation::where('chart_of_account_id', $chartOfAccountId)
            ->where('status', BankReconciliation::STATUS_IN_PROGRESS)
            ->first();
    }

    /**
     * The payment account (cash book) linked to a ledger account: the first
     * active one, by id, when more than one is linked.
     */
    public function paymentAccountFor(int $chartOfAccountId): ?PaymentAccount
    {
        return PaymentAccount::active()->where('chart_of_account_id', $chartOfAccountId)->orderBy('id')->first();
    }

    /* ---- the reconciliation ------------------------------------------ */

    /**
     * Start a reconciliation.
     *
     * @param  array{chart_of_account_id:int, statement_date:string, statement_closing_balance:float|string,
     *               statement_opening_balance?:float|string|null, statement_reference?:?string, notes?:?string}  $data
     *
     * @throws RuntimeException
     */
    public function create(array $data, ?int $userId): BankReconciliation
    {
        return DB::transaction(function () use ($data, $userId) {
            $accountId = (int) $data['chart_of_account_id'];
            $date = Carbon::parse($data['statement_date'])->toDateString();

            if (! $this->accounts()->contains('id', $accountId)) {
                throw new RuntimeException(__('Choose a bank, cash or mobile money account (class 5).'));
            }

            $open = BankReconciliation::where('chart_of_account_id', $accountId)
                ->where('status', BankReconciliation::STATUS_IN_PROGRESS)
                ->lockForUpdate()->first();
            if ($open) {
                throw new RuntimeException(__('A reconciliation of this account is already in progress (statement of :date). Finish or delete it first.',
                    ['date' => format_date($open->statement_date)]));
            }

            $last = $this->lastCompleted($accountId);
            if ($last && $date <= $last->statement_date->toDateString()) {
                throw new RuntimeException(__('This account is already reconciled to :date. Use a later statement.',
                    ['date' => format_date($last->statement_date)]));
            }

            $opening = $data['statement_opening_balance'] ?? null;

            $rec = BankReconciliation::create([
                'chart_of_account_id' => $accountId,
                'statement_date' => $date,
                'statement_reference' => $data['statement_reference'] ?? null,
                'statement_opening_balance' => $opening === null || $opening === ''
                    ? ($last ? (float) $last->statement_closing_balance : 0)
                    : round((float) $opening, 2),
                'statement_closing_balance' => round((float) $data['statement_closing_balance'], 2),
                'status' => BankReconciliation::STATUS_IN_PROGRESS,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            $this->recalculate($rec);

            return $rec->fresh();
        });
    }

    /**
     * Posted, live lines on the account dated up to $date that no completed
     * reconciliation of the account has cleared.
     */
    public function openLines(int $accountId, string $date): Collection
    {
        $cleared = DB::table('bank_reconciliation_items as i')
            ->join('bank_reconciliations as r', 'r.id', '=', 'i.bank_reconciliation_id')
            ->where('r.chart_of_account_id', $accountId)
            ->where('r.status', BankReconciliation::STATUS_COMPLETED)
            ->where('i.is_cleared', true)
            ->select('i.journal_entry_line_id');

        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $accountId)
            ->where('e.is_posted', true)
            ->whereNull('e.deleted_at')
            ->whereDate('e.entry_date', '<=', $date)
            ->whereNotIn('l.id', $cleared)
            ->orderBy('e.entry_date')->orderBy('l.id')
            ->get(['l.id', 'l.debit', 'l.credit', 'l.description', 'e.entry_date', 'e.description as entry_description'])
            ->filter(fn ($l) => round((float) $l->debit - (float) $l->credit, 2) != 0.0)
            ->values();
    }

    /**
     * Bring the items in line with the ledger: a line posted since (a receipt
     * entered late, back-dated) joins, unticked; a line whose entry was
     * deleted or un-posted leaves. Ticks already made are kept.
     */
    public function refreshItems(BankReconciliation $rec): void
    {
        $this->assertEditable($rec);

        $lines = $this->openLines((int) $rec->chart_of_account_id, $rec->statement_date->toDateString())->keyBy('id');
        $have = $rec->items()->pluck('journal_entry_line_id', 'id');

        $gone = $have->reject(fn ($lineId) => $lines->has($lineId))->keys();
        if ($gone->isNotEmpty()) {
            BankReconciliationItem::whereIn('id', $gone)->delete();
        }

        $known = $have->flip();
        foreach ($lines as $line) {
            if ($known->has($line->id)) {
                continue;
            }
            BankReconciliationItem::create([
                'bank_reconciliation_id' => $rec->id,
                'journal_entry_line_id' => $line->id,
                'entry_date' => Carbon::parse($line->entry_date)->toDateString(),
                'description' => mb_substr((string) ($line->description ?: $line->entry_description), 0, 255),
                'amount' => round((float) $line->debit - (float) $line->credit, 2),
                'is_cleared' => false,
                'is_adjustment' => false,
            ]);
        }
    }

    /**
     * The reconciliation's figures. Live while in progress; the frozen
     * figures once completed.
     *
     * @return array{statement: float, in_transit: float, outstanding: float, adjusted: float,
     *               book: float, difference: float, ticked: int, unticked: int}
     */
    public function position(BankReconciliation $rec): array
    {
        $items = $rec->items()->get(['id', 'amount', 'is_cleared']);
        $open = $items->where('is_cleared', false);
        $statement = round((float) $rec->statement_closing_balance, 2);

        if ($rec->isCompleted()) {
            $inTransit = (float) $rec->deposits_in_transit;
            $outstanding = (float) $rec->outstanding_payments;
            $book = (float) $rec->book_balance;
        } else {
            $inTransit = round((float) $open->filter(fn ($i) => (float) $i->amount > 0)->sum(fn ($i) => (float) $i->amount), 2);
            $outstanding = round(-(float) $open->filter(fn ($i) => (float) $i->amount < 0)->sum(fn ($i) => (float) $i->amount), 2);
            $book = $this->bookBalance((int) $rec->chart_of_account_id, $rec->statement_date->toDateString());
        }
        $adjusted = round($statement + $inTransit - $outstanding, 2);

        return [
            'statement' => $statement,
            'in_transit' => $inTransit,
            'outstanding' => $outstanding,
            'adjusted' => $adjusted,
            'book' => $book,
            'difference' => $rec->isCompleted() ? (float) $rec->difference : round($adjusted - $book, 2),
            'ticked' => $items->where('is_cleared', true)->count(),
            'unticked' => $open->count(),
        ];
    }

    /** Refresh the items from the ledger and store the live figures. */
    public function recalculate(BankReconciliation $rec): array
    {
        $this->refreshItems($rec);
        $p = $this->position($rec);

        $rec->forceFill([
            'book_balance' => $p['book'],
            'deposits_in_transit' => $p['in_transit'],
            'outstanding_payments' => $p['outstanding'],
            'difference' => $p['difference'],
        ])->save();

        return $p;
    }

    /**
     * Set exactly which lines are ticked, and the statement's closing balance
     * and reference when given. An adjustment is on the statement by
     * definition and stays ticked.
     *
     * @param  array<int, int>  $clearedIds
     */
    public function saveTicks(BankReconciliation $rec, array $clearedIds, ?array $statement = null): array
    {
        return DB::transaction(function () use ($rec, $clearedIds, $statement) {
            $rec = BankReconciliation::lockForUpdate()->findOrFail($rec->id);
            $this->assertEditable($rec);

            if ($statement !== null) {
                if (array_key_exists('statement_closing_balance', $statement) && $statement['statement_closing_balance'] !== null) {
                    $rec->statement_closing_balance = round((float) $statement['statement_closing_balance'], 2);
                }
                if (array_key_exists('statement_reference', $statement)) {
                    $rec->statement_reference = $statement['statement_reference'];
                }
                if (array_key_exists('notes', $statement)) {
                    $rec->notes = $statement['notes'];
                }
                $rec->save();
            }

            $ids = array_values(array_unique(array_map('intval', $clearedIds)));
            $rec->items()->where('is_adjustment', false)->update(['is_cleared' => false]);
            if ($ids) {
                $rec->items()->whereIn('id', $ids)->update(['is_cleared' => true]);
            }

            return $this->recalculate($rec);
        });
    }

    /**
     * Post a bank charge or bank interest shown on the statement but not in
     * the books, and add its bank-side line to the reconciliation, ticked.
     *
     * @param  array{kind:string, amount:float|string, date:string, category_id:int, description?:?string}  $data
     *
     * @throws RuntimeException
     */
    public function addAdjustment(BankReconciliation $rec, array $data, ?int $userId): BankReconciliationItem
    {
        return DB::transaction(function () use ($rec, $data, $userId) {
            $rec = BankReconciliation::lockForUpdate()->findOrFail($rec->id);
            $this->assertEditable($rec);

            $kind = (string) ($data['kind'] ?? '');
            $amount = round((float) ($data['amount'] ?? 0), 2);
            $date = Carbon::parse($data['date'] ?? $rec->statement_date)->toDateString();
            $statementDate = $rec->statement_date->toDateString();
            $categoryId = (int) ($data['category_id'] ?? 0);
            $bankId = (int) $rec->chart_of_account_id;

            if (! in_array($kind, [self::KIND_CHARGE, self::KIND_INTEREST], true)) {
                throw new RuntimeException(__('Choose bank charges or bank interest.'));
            }
            if ($amount <= 0) {
                throw new RuntimeException(__('The amount must be more than zero.'));
            }
            if ($date > $statementDate) {
                throw new RuntimeException(__('The date must be on or before the statement date.'));
            }
            if ($date > now()->toDateString()) {
                throw new RuntimeException(__('The date cannot be in the future.'));
            }

            $charge = $kind === self::KIND_CHARGE;
            $category = $charge ? ExpenseCategory::find($categoryId) : IncomeCategory::find($categoryId);
            if (! $category) {
                throw new RuntimeException($charge ? __('Choose an expense category.') : __('Choose an income category.'));
            }
            $plAccount = $this->mappedAccount($kind, $categoryId);

            $description = mb_substr(trim(($charge ? __('Bank charges') : __('Bank interest'))
                .' - '.__('statement of :date', ['date' => format_date($rec->statement_date)])
                .(! empty($data['description']) ? ' - '.$data['description'] : '')), 0, 191);

            $paymentAccount = $this->paymentAccountFor($bankId);

            if ($paymentAccount) {
                // The same path as the Expense and Income screens.
                $record = [
                    'category_id' => $categoryId,
                    'title' => $description,
                    'amount' => $amount,
                    'date' => $date,
                    'reference' => $rec->statement_reference,
                    'payment_method' => $this->methodFor($rec),
                    'payment_account_id' => $paymentAccount->id,
                    'note' => __('Posted from the bank reconciliation of the statement of :date.', ['date' => format_date($rec->statement_date)]),
                ];
                $source = $charge
                    ? $this->recorder->recordExpense($record, $userId)
                    : $this->recorder->recordIncome($record, $userId);

                $mapping = TransactionMapping::where('transaction_type', $charge ? 'expense' : 'income')
                    ->where('transaction_id', $source->id)->where('status', 'active')->first();
                if (! $mapping || ! $mapping->journal_entry_id) {
                    throw new RuntimeException(__('The category is not mapped to a ledger account, so nothing could be posted. Map it under Accounting, Transaction mappings.'));
                }
                $entry = JournalEntry::with('lines')->findOrFail($mapping->journal_entry_id);
            } else {
                $entry = $this->postEntry($date, $description, 'bank_reconciliation', $rec->id,
                    $charge ? [[$plAccount->id, $amount, 0], [$bankId, 0, $amount]]
                            : [[$bankId, $amount, 0], [$plAccount->id, 0, $amount]],
                    $userId);
            }

            if ($entry->entry_date->toDateString() > $statementDate) {
                throw new RuntimeException(__('The month of :date is closed, so this would be filed on :filed, after the statement date. Reopen the month first.',
                    ['date' => format_date($date), 'filed' => format_date($entry->entry_date)]));
            }

            /** @var JournalEntryLine|null $line */
            $line = $entry->lines->first(fn ($l) => (int) $l->account_id === $bankId);
            if (! $line) {
                throw new RuntimeException(__('The entry did not reach this account. Check that the payment account is linked to it.'));
            }

            // It is on the statement, so it is ticked from the start.
            return BankReconciliationItem::updateOrCreate(
                ['bank_reconciliation_id' => $rec->id, 'journal_entry_line_id' => $line->id],
                [
                    'entry_date' => $entry->entry_date->toDateString(),
                    'description' => $description,
                    'amount' => round((float) $line->debit - (float) $line->credit, 2),
                    'is_cleared' => true,
                    'is_adjustment' => true,
                ]
            );
        });
    }

    /**
     * The expense (charges) or income (interest) account a category is mapped
     * to. An unmapped category is refused: nothing posts to a general account
     * where nobody would notice it.
     */
    public function mappedAccount(string $kind, int $categoryId): ChartOfAccount
    {
        $charge = $kind === self::KIND_CHARGE;
        $mapping = $this->mappingFor($kind, $categoryId);
        $account = $mapping ? ChartOfAccount::find($charge ? $mapping->debit_account_id : $mapping->credit_account_id) : null;

        if (! $mapping || ! $mapping->debit_account_id || ! $mapping->credit_account_id || ! $account || ! $account->canPost()) {
            throw new RuntimeException(__('This category is not mapped to a ledger account. Map it under Accounting, Transaction mappings, then post again.'));
        }
        if ($charge && ! str_starts_with((string) $account->account_code, '6')) {
            throw new RuntimeException(__('Bank charges go to an expense account (class 6). This category is mapped to :code.', ['code' => $account->account_code]));
        }
        if (! $charge && ! str_starts_with((string) $account->account_code, '7')) {
            throw new RuntimeException(__('Bank interest goes to an income account (class 7). This category is mapped to :code.', ['code' => $account->account_code]));
        }

        return $account;
    }

    private function mappingFor(string $kind, int $categoryId): ?DefaultAccountMapping
    {
        return DefaultAccountMapping::where('mapping_type', $kind === self::KIND_CHARGE ? 'expense' : 'income')
            ->where('category_id', $categoryId)->where('status', 'active')->first();
    }

    private function methodFor(BankReconciliation $rec): string
    {
        $code = (string) ($rec->account?->account_code ?? '');

        return match (true) {
            str_starts_with($code, '57') => 'Cash',
            str_starts_with($code, '52') => 'Bank',
            default => 'Other',
        };
    }

    /**
     * Complete: only at a nil difference. Freezes the figures.
     *
     * @throws RuntimeException
     */
    public function complete(BankReconciliation $rec, ?int $userId): BankReconciliation
    {
        return DB::transaction(function () use ($rec, $userId) {
            $rec = BankReconciliation::lockForUpdate()->findOrFail($rec->id);
            $this->assertEditable($rec);
            $p = $this->recalculate($rec);

            if (abs($p['difference']) >= 0.005) {
                throw new RuntimeException(__('The statement and the books differ by :amount. Tick the lines on the statement, post any charges or interest, and check the closing balance.',
                    ['amount' => format_amount($p['difference'])]));
            }

            $rec->forceFill([
                'book_balance' => $p['book'],
                'deposits_in_transit' => $p['in_transit'],
                'outstanding_payments' => $p['outstanding'],
                'difference' => $p['difference'],
                'status' => BankReconciliation::STATUS_COMPLETED,
                'completed_by' => $userId,
                'completed_at' => now(),
            ])->save();

            return $rec;
        });
    }

    /** Delete one still in progress: its items go, every posting stays. */
    public function delete(BankReconciliation $rec): void
    {
        DB::transaction(function () use ($rec) {
            $rec = BankReconciliation::lockForUpdate()->findOrFail($rec->id);
            $this->assertEditable($rec);
            $rec->items()->delete();
            $rec->delete();
        });
    }

    /* ---- previews ----------------------------------------------------- */

    public function previewAdjustment(BankReconciliation $rec, array $data, ?int $userId): array
    {
        $charge = ($data['kind'] ?? '') === self::KIND_CHARGE;
        $p = $this->blankPreview($charge ? __('Post bank charges') : __('Post bank interest'));
        $paymentAccount = $this->paymentAccountFor((int) $rec->chart_of_account_id);
        $category = $charge ? ExpenseCategory::find($data['category_id'] ?? 0) : IncomeCategory::find($data['category_id'] ?? 0);
        $mapping = $this->mappingFor((string) ($data['kind'] ?? ''), (int) ($data['category_id'] ?? 0));
        $budgetLine = $mapping?->budget_line_id ? BudgetLine::find($mapping->budget_line_id) : null;

        $p['summary'] = [
            [__('Account'), $this->accountLabel($rec->account)],
            [__('Statement date'), format_date($rec->statement_date)],
            [__('Category'), $category?->title ?? '—'],
            [__('Amount'), format_amount($data['amount'] ?? 0)],
            [__('Date'), format_date($data['date'] ?? $rec->statement_date)],
            [__('Recorded as'), $paymentAccount
                ? ($charge ? __('An expense paid from :account', ['account' => $paymentAccount->title]) : __('An income received into :account', ['account' => $paymentAccount->title]))
                : __('A direct ledger entry')],
        ];
        if ($paymentAccount) {
            $p['summary'][] = [__('Budget line'), $budgetLine ? trim($budgetLine->code.' '.$budgetLine->name) : __('None')];
        }

        if (! $paymentAccount) {
            $p['warnings'][] = __('No payment account is linked to this ledger account, so this is posted as a direct ledger entry: no cash book moves and the budget sheet does not count it. Link a payment account to the ledger account to record it as an expense or income instead.');
        } elseif (! $budgetLine) {
            $p['warnings'][] = __('This category has no budget line: the budget sheet will show the amount as unallocated.');
        }

        $before = $this->position($rec);
        $cashBefore = $paymentAccount ? (float) $paymentAccount->current_balance : null;

        $this->dryRun($p, function () use (&$p, $rec, $data, $userId, $before, $paymentAccount, $cashBefore) {
            $this->recalculate($rec->fresh());
            $item = $this->addAdjustment($rec, $data, $userId);
            $entry = JournalEntry::with('lines')->find($item->line?->journal_entry_id);
            $p['entries'][] = $this->describeEntry($entry, __('Ledger entry to be posted'));

            $after = $this->position($rec->fresh());
            $p['effects'][] = [
                'title' => __('Effect on the reconciliation'),
                'headers' => ['', __('Before'), __('After')],
                'rows' => [
                    [__('Balance in the books'), format_amount($before['book']), format_amount($after['book'])],
                    [__('Adjusted bank balance'), format_amount($before['adjusted']), format_amount($after['adjusted'])],
                    [__('Difference'), format_amount($before['difference']), format_amount($after['difference'])],
                ],
            ];
            if ($paymentAccount) {
                $p['effects'][] = [
                    'title' => __('Effect on the cash book'),
                    'headers' => ['', __('Before'), __('After')],
                    'rows' => [[$paymentAccount->title, format_amount($cashBefore), format_amount($paymentAccount->fresh()->current_balance)]],
                ];
            }
        });

        $p['notes'][] = __('The line is added to this reconciliation already ticked: it is on the statement.');

        return $p;
    }

    public function previewComplete(BankReconciliation $rec, ?int $userId): array
    {
        $p = $this->blankPreview(__('Complete the reconciliation'));

        $this->dryRun($p, function () use (&$p, $rec, $userId) {
            $pos = $this->recalculate($rec->fresh());
            $p['summary'] = $this->positionSummary($rec, $pos);
            if ($pos['unticked'] > 0) {
                $p['notes'][] = trans_choice('{1} One line is not on this statement; it is offered again on the next reconciliation.|[2,*] :count lines are not on this statement; they are offered again on the next reconciliation.',
                    $pos['unticked'], ['count' => $pos['unticked']]);
            }
            $this->complete($rec, $userId);
        });

        $p['notes'][] = __('Completing locks this reconciliation. Its ticked lines will not be offered again.');

        return $p;
    }

    /** @return array<int, array{0: string, 1: string}> */
    public function positionSummary(BankReconciliation $rec, array $pos): array
    {
        return [
            [__('Account'), $this->accountLabel($rec->account)],
            [__('Statement date'), format_date($rec->statement_date)],
            [__('Statement closing balance'), format_amount($pos['statement'])],
            [__('Add deposits in transit'), format_amount($pos['in_transit'])],
            [__('Less outstanding payments'), format_amount($pos['outstanding'])],
            [__('Adjusted bank balance'), format_amount($pos['adjusted'])],
            [__('Balance in the books'), format_amount($pos['book'])],
            [__('Difference'), format_amount($pos['difference'])],
        ];
    }

    public function accountLabel(?ChartOfAccount $account): string
    {
        return $account ? trim($account->account_code.' '.$account->account_name) : '—';
    }

    /* ---- helpers ------------------------------------------------------ */

    private function assertEditable(BankReconciliation $rec): void
    {
        if ($rec->isCompleted()) {
            throw new RuntimeException(__('This reconciliation is completed and can no longer be changed.'));
        }
    }
}
