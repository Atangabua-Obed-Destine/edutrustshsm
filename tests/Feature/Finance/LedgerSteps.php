<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\LedgerHealth;
use App\Services\CashFlowStatementService;
use Illuminate\Support\Facades\DB;

/**
 * Reading the books after each step of a test, as AccountantCycleTest does:
 * the raw posted lines must move exactly as the step should move them and
 * nowhere else, every entry the step wrote must be a proper one, and the
 * statements and checks must still agree with the lines.
 *
 * The using test sets $this->year (the fiscal year the steps post into).
 */
trait LedgerSteps
{
    /** Every account's balance, debit minus credit, from the raw posted lines. */
    private function ledger(?string $asOf = null): array
    {
        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->when($asOf, fn ($q) => $q->whereDate('e.entry_date', '<=', $asOf))
            ->groupBy('a.account_code')
            ->selectRaw('a.account_code as code, SUM(l.debit) - SUM(l.credit) as net')
            ->pluck('net', 'code')->map(fn ($v) => round((float) $v, 2))->all();
    }

    /** Every cash and bank book's balance, by title. */
    private function books(): array
    {
        return PaymentAccount::withoutGlobalScopes()->orderBy('id')->get()
            ->mapWithKeys(fn ($a) => [$a->title => round((float) $a->current_balance, 2)])->all();
    }

    /**
     * Do one step, then hold the books to what it should have done.
     *
     * @param  array<string, float>  $moves  account code => change in (debit - credit); no other account may move
     * @param  array<string, float>  $books  cash book title => change in balance; no other book may move
     * @param  bool  $posted  whether the entries the step writes are posted (a draft is checked the same otherwise)
     * @return \Illuminate\Support\Collection<int, JournalEntry> the entries the step wrote
     */
    private function step(string $name, callable $do, array $moves, array $books = [], bool $posted = true)
    {
        $beforeL = $this->ledger();
        $beforeB = $this->books();
        $lastEntry = (int) JournalEntry::withTrashed()->max('id');

        $do();

        $written = JournalEntry::with('lines')->where('id', '>', $lastEntry)->orderBy('id')->get();
        foreach ($written as $entry) {
            $d = round((float) $entry->lines->sum('debit'), 2);
            $c = round((float) $entry->lines->sum('credit'), 2);
            $this->assertEqualsWithDelta($d, $c, 0.001, "$name: {$entry->entry_number} balances");
            $this->assertGreaterThan(0, $d, "$name: {$entry->entry_number} has lines");
            $this->assertEqualsWithDelta($d, (float) $entry->total_debit, 0.001, "$name: {$entry->entry_number} header debit");
            $this->assertEqualsWithDelta($c, (float) $entry->total_credit, 0.001, "$name: {$entry->entry_number} header credit");
            $this->assertSame($posted, (bool) $entry->is_posted, "$name: {$entry->entry_number} is ".($posted ? 'posted' : 'a draft'));
            $this->assertMatchesRegularExpression('/^JE-\d{4}-\d{4,}$/', (string) $entry->entry_number, "$name: entry is numbered");
            $this->assertSame(1, JournalEntry::withTrashed()->where('entry_number', $entry->entry_number)->count(), "$name: {$entry->entry_number} is unique");
            $this->assertSame(FiscalYear::forDate($entry->entry_date->toDateString())?->id, $entry->fiscal_year_id, "$name: {$entry->entry_number} is in the fiscal year of its date");
            $this->assertSame(AccountingPeriod::forDate($entry->entry_date->toDateString())?->id, $entry->accounting_period_id, "$name: {$entry->entry_number} is in the month of its date");
            $this->assertSame(range(1, $entry->lines->count()), $entry->lines->pluck('line_number')->map(fn ($n) => (int) $n)->sort()->values()->all(), "$name: {$entry->entry_number} lines are numbered");
            $this->assertNotNull($entry->accounting_period_id, "$name: {$entry->entry_number} has a month");
        }

        // The ledger moved exactly as expected, and nowhere else.
        $this->assertEquals($this->only($moves), $this->diff($beforeL, $this->ledger()), "$name: the ledger moved exactly as expected");
        // So did the cash and bank books.
        $this->assertEquals($this->only($books), $this->diff($beforeB, $this->books()), "$name: the cash books moved exactly as expected");

        $this->assertBooksHold($name);

        return $written;
    }

    /** @return array<string, float> */
    private function diff(array $before, array $after): array
    {
        $moved = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $delta = round(($after[$key] ?? 0) - ($before[$key] ?? 0), 2);
            if (abs($delta) > 0.005) {
                $moved[(string) $key] = $delta;
            }
        }
        ksort($moved);

        return $moved;
    }

    /** @return array<string, float> */
    private function only(array $moves): array
    {
        $want = [];
        foreach ($moves as $key => $value) {
            if (abs((float) $value) > 0.005) {
                $want[(string) $key] = round((float) $value, 2);
            }
        }
        ksort($want);

        return $want;
    }

    /** Every statement and check agrees with the raw ledger. */
    private function assertBooksHold(string $step): void
    {
        $raw = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->selectRaw('COALESCE(SUM(l.debit), 0) as d, COALESCE(SUM(l.credit), 0) as c')->first();
        $this->assertEqualsWithDelta((float) $raw->d, (float) $raw->c, 0.01, "$step: the ledger balances");

        $from = $this->year->start_date->toDateString();
        $to = $this->year->end_date->toDateString();
        $statements = app(FinancialStatements::class);
        $tb = $statements->trialBalance(null, $to);
        $this->assertEqualsWithDelta($tb['totals']['closing_debit'], $tb['totals']['closing_credit'], 0.01, "$step: trial balance");
        $sheet = $statements->balanceSheet($to);
        $this->assertTrue($sheet['balanced'], "$step: balance sheet balances");
        $is = $statements->incomeStatement($from, $to);
        $this->assertEqualsWithDelta($is['netResult'], $sheet['currentResult'], 0.01, "$step: income statement = result on the balance sheet");
        $this->assertTrue(app(CashFlowStatementService::class)->statement($from, $to)['balanced'], "$step: cash flow explains the change in cash");

        foreach (app(LedgerHealth::class)->checks() as $check) {
            $this->assertSame(0, $check['count'], "$step: ledger health '{$check['key']}': ".json_encode($check['rows']));
        }
    }

    /** The review dialog's dry run for a form posting $fields to $url. */
    private function dryRun(string $url, array $fields = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('admin.review.dry-run'), $fields + ['_review_target' => $url, '_review_method' => 'POST']);
    }
}
