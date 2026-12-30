<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\LedgerHealth;
use RuntimeException;

/**
 * Closes a fiscal year: zeroes the profit-and-loss accounts into equity.
 *
 * Closing a year previously just flipped a flag, so Class 6 and 7 balances ran
 * forever and the current year's result was never separated from prior years'.
 * The balance sheet compensated by folding cumulative revenue-minus-expenses
 * into equity on the fly, which balances but cannot distinguish this year's
 * result from retained earnings.
 *
 * The closing entry, SYSCOHADA (the school's choice, 2026-11-23):
 *   each account of classes 6, 7 and 8 back to zero, from its own side;
 *   the net result to 13: CR 131 (profit) or DR 139 (loss).
 * Allocating that result to reserves (11) and carried forward (12) is a
 * separate decision taken the next year: ResultAllocationService.
 *
 * All of it is ONE balanced journal entry, posted through JournalEntry::post()
 * like any other, so the usual guards apply.
 */
class YearEndClosingService
{
    /** SYSCOHADA result accounts, in preference order. */
    public const RESULT_PROFIT = ['131', '130', '13'];
    public const RESULT_LOSS = ['139', '13'];

    /**
     * What closing the year would do, without doing it.
     *
     * @return array{revenue: float, expenses: float, net: float, lines: Collection}
     */
    public function preview(FiscalYear $year): array
    {
        $revenue = $this->balancesFor($year, 7);
        $expenses = $this->balancesFor($year, 6);
        $hao = $this->balancesFor($year, 8);

        return [
            'revenue' => round($revenue->sum('balance'), 2),
            'expenses' => round($expenses->sum('balance'), 2),
            'hao' => round($hao->sum('balance'), 2),
            'net' => round($revenue->sum('balance') - $expenses->sum('balance') + $hao->sum('balance'), 2),
            'lines' => $revenue->concat($expenses)->concat($hao),
        ];
    }

    /**
     * Generate and post the closing entry, then mark the year closed.
     */
    public function close(FiscalYear $year): JournalEntry
    {
        $this->assertClosable($year);

        $profitAccount = $this->requireAccount(self::RESULT_PROFIT, __('Net Result: Profit (131)'));
        $lossAccount = $this->requireAccount(self::RESULT_LOSS, __('Net Result: Loss (139)'));

        // Classes 6, 7 and 8 (HAO) all make up the result.
        $rows = $this->balancesFor($year, 7)
            ->concat($this->balancesFor($year, 6))
            ->concat($this->balancesFor($year, 8));

        if ($rows->isEmpty()) {
            throw new RuntimeException(__('There is nothing to close: no revenue or expense was posted in this year.'));
        }

        return DB::transaction(function () use ($year, $rows, $profitAccount, $lossAccount) {
            $entry = JournalEntry::create([
                'branch_id' => $year->branch_id,
                'entry_number' => JournalEntry::generateEntryNumber($year->end_date->toDateString()),
                'entry_date' => $year->end_date,
                'fiscal_year_id' => $year->id,
                // Deliberately left unattached to a period: the closing entry
                // belongs to the year as a whole, and every period is already
                // closed by the time we get here.
                'accounting_period_id' => null,
                'journal_type' => 'closing',
                'description' => __('Year-end closing :year', ['year' => $year->name]),
                'is_system_generated' => true,
            ]);

            $line = 1;
            $credited = '0'; // closing credits: accounts that ended the year in debit
            $debited = '0';  // closing debits: accounts that ended the year in credit

            // Each account is brought back to zero from whichever side its
            // balance is on. Revenue normally ends in credit and expenses in
            // debit, but a refund or a correction can leave either reversed;
            // working from the signed balance never writes a negative line.
            foreach ($rows as $row) {
                $inDebit = bccomp($row->net, '0', 2) > 0;
                $amount = $inDebit ? $row->net : bcmul($row->net, '-1', 2);
                $entry->lines()->create([
                    'account_id' => $row->account->id,
                    'line_number' => $line++,
                    'debit' => $inDebit ? 0 : $amount,
                    'credit' => $inDebit ? $amount : 0,
                    'description' => match ($this->classOf($row->account)) {
                        6 => __('Closing expenses'),
                        8 => __('Closing HAO'),
                        default => __('Closing revenue'),
                    },
                ]);
                if ($inDebit) {
                    $credited = bcadd($credited, $amount, 2);
                } else {
                    $debited = bcadd($debited, $amount, 2);
                }
            }

            // The difference is the year's result: a profit is credited to
            // 131, a loss debited to 139.
            $net = round((float) $debited - (float) $credited, 2);

            if (abs($net) >= 0.01) {
                $entry->lines()->create([
                    'account_id' => $net > 0 ? $profitAccount->id : $lossAccount->id,
                    'line_number' => $line++,
                    'debit' => $net < 0 ? abs($net) : 0,
                    'credit' => $net > 0 ? $net : 0,
                    'description' => __('Net result for :year', ['year' => $year->name]),
                ]);
            }

            // post() refuses an unbalanced entry, which is the real guarantee
            // that the arithmetic above is right.
            $entry->post();

            $year->update(['is_closed' => true, 'is_active' => false]);

            return $entry->fresh('lines');
        });
    }

    /**
     * Undo a closing: reverse the entry and reopen the year.
     */
    public function reopen(FiscalYear $year): void
    {
        // Newest first, the mirror of closing.
        $later = FiscalYear::where('start_date', '>', $year->start_date)->where('is_closed', true)->orderByDesc('start_date')->first();
        if ($later) {
            throw new RuntimeException(__('Reopen :year first: fiscal years are reopened newest first.', ['year' => $later->name]));
        }

        $entry = $this->closingEntry($year);

        if (! $entry) {
            throw new RuntimeException(__('No posted closing entry was found for this year.'));
        }

        if (app(ResultAllocationService::class)->liveAllocation($year)) {
            throw new RuntimeException(__('The result of :year has been allocated. Undo the allocation first.', ['year' => $year->name]));
        }

        DB::transaction(function () use ($entry, $year) {
            // The year opens first: un-posting refuses a closed year.
            $year->update(['is_closed' => false]);
            $entry->unsetRelation('fiscalYear');
            $entry->unpost(bySystem: true);
            $entry->update(['is_reversed' => true]);
        });
    }

    /**
     * The entry that closed the year: the one its closing record names, or,
     * for a year closed without one, the closing entry this service posted.
     * Never an entry typed by hand with the "closing" type.
     */
    public function closingEntry(FiscalYear $year): ?JournalEntry
    {
        $live = fn ($q) => $q->where('fiscal_year_id', $year->id)->where('is_posted', true)->where('is_reversed', false);

        $recorded = \App\Models\YearEndClosing::where('fiscal_year_id', $year->id)
            ->where('status', \App\Models\YearEndClosing::STATUS_CLOSED)
            ->whereNotNull('closing_entry_id')->latest('id')->value('closing_entry_id');
        if ($recorded && ($entry = $live(JournalEntry::whereKey($recorded))->first())) {
            return $entry;
        }

        return $live(JournalEntry::query())->where('journal_type', 'closing')
            ->where('is_system_generated', true)->whereNull('reference_type')
            ->latest('id')->first();
    }

    private function assertClosable(FiscalYear $year): void
    {
        if ($year->is_closed) {
            throw new RuntimeException(__('This fiscal year is already closed.'));
        }

        // Oldest first: a year closed before the one before it leaves that
        // year's result in classes 6-8, showing as an unclosed earlier result
        // on every balance sheet after it.
        $earlier = FiscalYear::where('start_date', '<', $year->start_date)->where('is_closed', false)->orderBy('start_date')->first();
        if ($earlier) {
            throw new RuntimeException(__('Close :year first: fiscal years are closed oldest first.', ['year' => $earlier->name]));
        }

        // Nothing that cannot be trusted goes into a closed year.
        $stops = collect(app(LedgerHealth::class)->checks())->where('severity', 'stop')->where('count', '>', 0);
        if ($stops->isNotEmpty()) {
            throw new RuntimeException(__('The ledger health check has problems to fix before closing: :list', [
                'list' => $stops->pluck('label')->join('; '),
            ]));
        }

        $openPeriods = AccountingPeriod::where('fiscal_year_id', $year->id)
            ->where('is_closed', false)->count();

        if ($openPeriods > 0) {
            throw new RuntimeException(__('All periods must be closed before closing the year.'));
        }

        $unposted = JournalEntry::where('fiscal_year_id', $year->id)
            ->draft()->count();

        if ($unposted > 0) {
            throw new RuntimeException(__('All entries in the year must be posted before closing it.'));
        }
    }

    /**
     * Posted balances for one OHADA class within the year: every account that
     * carries money, headings included, so nothing escapes the closing.
     *
     * `net` is debit-positive; `balance` is on the class's usual side
     * (credit for 7 and 8, debit for 6), for display.
     *
     * @return Collection<int, object{account: ChartOfAccount, balance: float, net: string}>
     */
    private function balancesFor(FiscalYear $year, int $class): Collection
    {
        $statements = app(FinancialStatements::class);
        $totals = $statements->totals($year->start_date->toDateString(), $year->end_date->toDateString());

        return $statements->reportableAccounts($totals->keys()->all())
            ->filter(fn (ChartOfAccount $a) => $statements->classOf($a) === $class && $totals->has($a->id))
            ->map(function (ChartOfAccount $account) use ($totals, $class) {
                $t = $totals->get($account->id);
                $net = bcsub($t->debit, $t->credit, 2);

                return (object) [
                    'account' => $account,
                    'net' => $net,
                    'balance' => round((float) ($class === 6 ? $net : bcmul($net, '-1', 2)), 2),
                ];
            })
            ->filter(fn ($row) => abs((float) $row->net) >= 0.01)
            ->values();
    }

    private function classOf(ChartOfAccount $account): int
    {
        return app(FinancialStatements::class)->classOf($account);
    }

    /** @param array<int, string> $codes */
    private function requireAccount(array $codes, string $label): ChartOfAccount
    {
        foreach ($codes as $code) {
            $account = ChartOfAccount::where('account_code', $code)->first();

            if ($account) {
                return $account;
            }
        }

        throw new RuntimeException(__('The :account account is missing from the chart of accounts.', ['account' => $label]));
    }
}
