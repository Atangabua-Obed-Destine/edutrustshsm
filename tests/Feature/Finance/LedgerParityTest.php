<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\FiscalYear;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\JournalEntry;
use App\Models\TransactionMapping;
use App\Models\User;
use App\Services\Accounting\FinancialStatements;
use App\Services\YearEndClosingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Accounting parity with paxhitestbed (2026-11-23): the gaps its session
 * found in edutrust's ledger, and the invariants its statements suite checks.
 * Every invariant is computed from raw SQL, never read back from the code
 * under test.
 */
class LedgerParityTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private FiscalYear $previous;
    private FiscalYear $current;
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
        ]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $this->previous = $this->year('FY2025', '2025-01-01', '2025-12-31', false);
        $this->current = $this->year('FY2026', '2026-01-01', '2026-12-31', true);

        foreach ([
            ['10', 1, 'credit', 'Capital & Reserves', 'heading'],
            ['101', 1, 'credit', 'Share Capital'],
            ['111', 1, 'credit', 'Legal Reserve'],
            ['121', 1, 'credit', 'Retained Earnings'],
            ['129', 1, 'debit', 'Accumulated Losses'],
            ['131', 1, 'credit', 'Net Result: Profit'],
            ['139', 1, 'debit', 'Net Result: Loss'],
            ['162', 1, 'credit', 'Bank Loan'],
            ['215', 2, 'debit', 'Equipment'],
            ['281', 2, 'credit', 'Accumulated Depreciation'],
            ['401', 4, 'credit', 'Suppliers'],
            ['411', 4, 'debit', 'Pupils'],
            ['521', 5, 'debit', 'Bank'],
            ['571', 5, 'debit', 'Cash'],
            ['661', 6, 'debit', 'Salaries'],
            ['681', 6, 'debit', 'Depreciation'],
            ['706', 7, 'credit', 'Fees'],
            ['758', 7, 'credit', 'Other income'],
            ['812', 8, 'debit', 'Book value of disposals'],
            ['822', 8, 'credit', 'Disposal proceeds'],
        ] as $row) {
            $this->a[$row[0]] = ChartOfAccount::create([
                'branch_id' => $this->branch->id, 'account_code' => $row[0], 'account_name' => $row[3],
                'class_number' => $row[1], 'account_type' => 'asset', 'normal_balance' => $row[2],
                'account_category' => $row[4] ?? 'detail', 'is_active' => true,
            ]);
        }
    }

    private function year(string $name, string $start, string $end, bool $active): FiscalYear
    {
        $year = FiscalYear::create([
            'branch_id' => $this->branch->id, 'name' => $name,
            'start_date' => $start, 'end_date' => $end, 'is_active' => $active, 'is_closed' => false,
        ]);
        $year->generatePeriods();

        return $year;
    }

    /** Post a two-line entry dated $date, filed the way the services file it. */
    private function book(string $debit, string $credit, float $amount, string $date = '2026-03-10', bool $system = false): JournalEntry
    {
        $entry = JournalEntry::create([
            'branch_id' => $this->branch->id,
            'entry_number' => JournalEntry::generateEntryNumber($date),
            'entry_date' => $date,
            'fiscal_year_id' => FiscalYear::forDate($date)?->id,
            'accounting_period_id' => AccountingPeriod::forDate($date)?->id,
            'journal_type' => 'general',
            'description' => 'Test',
            'is_system_generated' => $system,
        ]);
        $entry->lines()->create(['account_id' => $this->a[$debit]->id, 'line_number' => 1, 'debit' => $amount, 'credit' => 0]);
        $entry->lines()->create(['account_id' => $this->a[$credit]->id, 'line_number' => 2, 'debit' => 0, 'credit' => $amount]);
        $entry->post();

        return $entry;
    }

    private function statements(): FinancialStatements
    {
        return app(FinancialStatements::class);
    }

    /** A year of ordinary school business, with every awkward case in it. */
    private function aYearOfBusiness(): void
    {
        $this->book('521', '101', 5000000, '2025-01-05');     // capital paid in
        $this->book('521', '706', 3000000, '2025-06-01');     // last year's fees
        $this->book('661', '521', 1000000, '2025-06-30');     // last year's salaries
        $this->book('521', '162', 2000000, '2026-01-10');     // bank loan
        $this->book('215', '521', 4000000, '2026-01-15');     // equipment
        $this->book('681', '281', 800000, '2026-06-30');      // depreciation
        $this->book('571', '706', 2500000, '2026-02-01');     // fees in cash
        $this->book('661', '521', 6900000, '2026-03-31');     // salaries overdraw the bank
        $this->book('411', '706', 300000, '2026-04-01');      // a fee billed
        $this->book('401', '521', 50000, '2026-04-02');       // supplier overpaid
        $this->book('571', '822', 400000, '2026-05-01');      // HAO gain
        $this->book('812', '215', 250000, '2026-05-01');      // HAO charge
    }

    // ── Balance sheet ──────────────────────────────────────────────

    public function test_accumulated_depreciation_reduces_fixed_assets(): void
    {
        $this->aYearOfBusiness();

        $sheet = $this->statements()->balanceSheet('2026-12-31');
        $row = $sheet['sections']['fixed_assets']->first(fn ($r) => $r->account->account_code === '281');

        $this->assertNotNull($row);
        $this->assertEquals(-800000, $row->balance);
        $this->assertEquals(4000000 - 250000 - 800000, $sheet['sections']['fixed_assets']->sum('balance'));
    }

    public function test_an_overdrawn_bank_is_a_liability_and_an_overpaid_supplier_a_receivable(): void
    {
        $this->aYearOfBusiness();

        $sheet = $this->statements()->balanceSheet('2026-12-31');

        // Bank: 5,000,000 + 3,000,000 - 1,000,000 + 2,000,000 - 4,000,000 - 6,900,000 - 50,000
        $overdraft = $sheet['sections']['bank_overdrafts']->first(fn ($r) => $r->account->account_code === '521');
        $this->assertEquals(1950000, $overdraft?->balance);
        $this->assertNull($sheet['sections']['cash']->first(fn ($r) => $r->account->account_code === '521'));

        $supplier = $sheet['sections']['receivables']->first(fn ($r) => $r->account->account_code === '401');
        $this->assertEquals(50000, $supplier?->balance);

        $loan = $sheet['sections']['financial_debts']->first(fn ($r) => $r->account->account_code === '162');
        $this->assertEquals(2000000, $loan?->balance);
        $this->assertNull($sheet['sections']['equity']->first(fn ($r) => $r->account->account_code === '162'));
    }

    public function test_the_balance_sheet_balances_with_hao_and_splits_the_result_by_year(): void
    {
        $this->aYearOfBusiness();

        $sheet = $this->statements()->balanceSheet('2026-12-31');

        $this->assertTrue($sheet['balanced']);
        $this->assertEqualsWithDelta($sheet['totalAssets'], $sheet['totalEquity'] + $sheet['totalLiab'], 0.01);
        // Last year: 3,000,000 - 1,000,000. This year: fees 2,800,000 + HAO 150,000 - 6,900,000 - 800,000.
        $this->assertEquals(2000000, $sheet['earlierResult']);
        $this->assertEquals(2800000 + 150000 - 6900000 - 800000, $sheet['currentResult']);
    }

    public function test_the_screen_shows_the_balanced_sheet(): void
    {
        $this->aYearOfBusiness();

        $this->get(route('admin.accounting-reports.balance-sheet', ['end_date' => '2026-12-31']))
            ->assertOk()
            ->assertSee(__('Treasury - liabilities (overdrafts)'))
            ->assertSee(format_amount(-800000, true))
            ->assertSee(__('Balanced: Assets = Equity + Liabilities'));
    }

    // ── Income statement ───────────────────────────────────────────

    public function test_class_8_counts_in_the_result(): void
    {
        $this->aYearOfBusiness();

        $is = $this->statements()->incomeStatement('2026-01-01', '2026-12-31');

        $this->assertEquals(150000, $is['totalHao']);
        $this->assertEquals(2800000 - 7700000, $is['operatingResult']);
        $this->assertEquals(2800000 - 7700000 + 150000, $is['netResult']);

        $this->get(route('admin.accounting-reports.income-statement', ['start_date' => '2026-01-01', 'end_date' => '2026-12-31']))
            ->assertOk()->assertSee(__('Out of ordinary activities (HAO)'));
    }

    // ── Trial balance ──────────────────────────────────────────────

    public function test_a_balance_on_the_unusual_side_lands_in_the_other_closing_column(): void
    {
        $this->aYearOfBusiness();

        $tb = $this->statements()->trialBalance(null, '2026-12-31');
        $bank = $tb['rows']->first(fn ($r) => $r->account->account_code === '521');

        $this->assertEquals(0, $bank->closing_debit);
        $this->assertEquals(1950000, $bank->closing_credit);
        $this->assertEqualsWithDelta($tb['totals']['closing_debit'], $tb['totals']['closing_credit'], 0.01);
    }

    public function test_money_on_a_heading_is_reported_and_flagged(): void
    {
        // Written before headings were refused at entry.
        $this->book('521', '10', 100000, '2026-02-01');

        $tb = $this->statements()->trialBalance(null, '2026-12-31');
        $heading = $tb['rows']->first(fn ($r) => $r->account->account_code === '10');
        $this->assertNotNull($heading);
        $this->assertSame('heading', $heading->flag);

        $sheet = $this->statements()->balanceSheet('2026-12-31');
        $this->assertTrue($sheet['balanced']);
        $this->assertCount(1, $sheet['flagged']);

        $this->get(route('admin.accounting-reports.trial-balance', ['end_date' => '2026-12-31']))
            ->assertOk()->assertSee(__('Heading'));
    }

    // ── Posting rules ──────────────────────────────────────────────

    public function test_a_manual_entry_cannot_post_to_a_heading(): void
    {
        $this->post(route('admin.journal-entries.store'), [
            'entry_date' => '2026-02-01', 'journal_type' => 'general',
            'lines' => [
                ['account_id' => $this->a['521']->id, 'debit' => 1000],
                ['account_id' => $this->a['10']->id, 'credit' => 1000],
            ],
        ])->assertSessionHasErrors('lines.1.account_id');

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_a_mapping_rule_cannot_point_at_a_heading(): void
    {
        $this->post(route('admin.account-mappings.save'), [
            'mapping_type' => 'income', 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['10']->id,
        ])->assertSessionHasErrors('credit_account_id');

        $this->assertSame(0, DefaultAccountMapping::count());
    }

    public function test_a_back_dated_manual_entry_is_filed_in_its_own_year_and_numbered_by_it(): void
    {
        $this->post(route('admin.journal-entries.store'), [
            'entry_date' => '2025-11-20', 'journal_type' => 'general',
            'lines' => [
                ['account_id' => $this->a['521']->id, 'debit' => 1000],
                ['account_id' => $this->a['758']->id, 'credit' => 1000],
            ],
        ])->assertRedirect();

        $entry = JournalEntry::firstOrFail();
        $this->assertSame($this->previous->id, $entry->fiscal_year_id);
        $this->assertStringStartsWith('JE-2025-', $entry->entry_number);
    }

    public function test_a_manual_entry_outside_every_fiscal_year_is_refused(): void
    {
        $this->post(route('admin.journal-entries.store'), [
            'entry_date' => '2024-06-01', 'journal_type' => 'general',
            'lines' => [
                ['account_id' => $this->a['521']->id, 'debit' => 1000],
                ['account_id' => $this->a['758']->id, 'credit' => 1000],
            ],
        ])->assertSessionHas('error');

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_an_auto_posted_income_is_filed_by_its_date_not_the_active_year(): void
    {
        $category = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $category->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);

        $income = Income::create(['branch_id' => $this->branch->id, 'category_id' => $category->id, 'title' => 'Hall',
            'amount' => 75000, 'date' => '2025-12-15', 'status' => true]);

        $entry = TransactionMapping::where('transaction_type', 'income')->where('transaction_id', $income->id)->firstOrFail()->journalEntry;
        $this->assertSame($this->previous->id, $entry->fiscal_year_id);
        $this->assertStringStartsWith('JE-2025-', $entry->entry_number);
    }

    public function test_a_system_entry_cannot_be_unposted_by_hand(): void
    {
        $entry = $this->book('571', '706', 1000, '2026-02-01', system: true);

        $this->post(route('admin.journal-entries.unpost', $entry), ['reviewed' => 1])->assertSessionHas('error');

        $this->assertTrue($entry->fresh()->is_posted);
        $this->get(route('admin.journal-entries.show', $entry))->assertOk()->assertDontSee(__('Un-post'));
    }

    public function test_nothing_is_unposted_in_a_closed_year(): void
    {
        $entry = $this->book('571', '758', 1000, '2025-02-01');
        $this->previous->update(['is_closed' => true]);

        $this->expectException(RuntimeException::class);
        $entry->fresh()->unpost();
    }

    public function test_a_remap_that_cannot_repost_keeps_the_original_posting(): void
    {
        $mapped = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        $unmapped = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Gifts', 'slug' => 'gifts', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $mapped->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);

        $income = Income::create(['branch_id' => $this->branch->id, 'category_id' => $mapped->id, 'title' => 'Hall',
            'amount' => 75000, 'date' => '2026-02-15', 'status' => true]);

        $income->update(['category_id' => $unmapped->id, 'amount' => 80000]);

        $mapping = TransactionMapping::where('transaction_type', 'income')->where('transaction_id', $income->id)->firstOrFail();
        $this->assertSame('active', $mapping->status);
        $this->assertEquals(75000, (float) $mapping->amount);
        $this->assertSame(1, JournalEntry::count(), 'the reversal was rolled back with the failed re-post');
        $this->assertEqualsWithDelta(75000, (float) $this->a['758']->postedBalance(), 0.01);
    }

    // ── Year-end closing ───────────────────────────────────────────

    private function closePeriods(FiscalYear $year): void
    {
        AccountingPeriod::where('fiscal_year_id', $year->id)->update(['is_closed' => true]);
    }

    public function test_closing_handles_reversed_balances_and_class_8(): void
    {
        $this->book('571', '706', 500000, '2025-03-01');
        $this->book('706', '571', 50000, '2025-03-02');   // refund
        $this->book('758', '571', 20000, '2025-03-03');   // other income ends the year in DEBIT
        $this->book('571', '822', 100000, '2025-04-01');
        $this->book('661', '571', 300000, '2025-05-01');
        $this->closePeriods($this->previous);

        $entry = app(YearEndClosingService::class)->close($this->previous);

        $this->assertSame(0, $entry->lines()->where(fn ($q) => $q->where('debit', '<', 0)->orWhere('credit', '<', 0))->count());
        foreach (['706', '758', '822', '661'] as $code) {
            $this->assertEqualsWithDelta(0, (float) $this->a[$code]->postedBalance('2025-01-01', '2025-12-31'), 0.01, $code);
        }
        // 450,000 - 20,000 + 100,000 - 300,000
        $this->assertEqualsWithDelta(230000, (float) $this->a['131']->postedBalance(), 0.01);
    }

    public function test_a_reopened_year_can_be_closed_again_and_the_old_closing_never_reposts(): void
    {
        $this->book('571', '706', 500000, '2025-03-01');
        $this->closePeriods($this->previous);
        $service = app(YearEndClosingService::class);

        $first = $service->close($this->previous);
        $service->reopen($this->previous->fresh());

        $this->assertFalse($this->previous->fresh()->is_closed);
        $this->assertFalse($first->fresh()->is_posted);

        $second = $service->close($this->previous->fresh());
        $this->assertTrue($second->is_posted);
        $this->assertEqualsWithDelta(500000, (float) $this->a['131']->postedBalance(), 0.01);

        $this->expectException(RuntimeException::class);
        $first->fresh()->post();
    }

    // ── Invariants, from raw SQL (paxhitestbed accounting_statements_test) ──

    public function test_statement_invariants_hold(): void
    {
        $this->aYearOfBusiness();
        $to = '2026-12-31';

        $posted = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')->whereDate('e.entry_date', '<=', $to);

        $sumDebit = (float) (clone $posted)->sum('l.debit');
        $sumCredit = (float) (clone $posted)->sum('l.credit');
        $byClass = fn (array $classes) => (float) (clone $posted)
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn(DB::raw('substr(a.account_code, 1, 1)'), array_map('strval', $classes))
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as n')->value('n');

        // 1. The trial balance's movements are exactly the posted lines, and balance.
        $tb = $this->statements()->trialBalance(null, $to);
        $this->assertEqualsWithDelta($sumDebit, $tb['totals']['debit'], 0.01);
        $this->assertEqualsWithDelta($sumCredit, $tb['totals']['credit'], 0.01);
        $this->assertEqualsWithDelta($tb['totals']['closing_debit'], $tb['totals']['closing_credit'], 0.01);

        // 2. Every account with a balance is on the trial balance.
        $withBalance = (clone $posted)->groupBy('l.account_id')
            ->havingRaw('ABS(SUM(l.debit - l.credit)) >= 0.01')->pluck('l.account_id')->sort()->values()->all();
        $onTb = $tb['rows']->filter(fn ($r) => $r->closing_debit + $r->closing_credit > 0)
            ->map(fn ($r) => $r->account->id)->sort()->values()->all();
        $this->assertEquals($withBalance, $onTb);

        // 3. The balance sheet balances, and its result is -(6 + 7 + 8).
        $sheet = $this->statements()->balanceSheet($to);
        $this->assertTrue($sheet['balanced']);
        $this->assertEqualsWithDelta(-$byClass([6, 7, 8]), $sheet['netResult'], 0.01);

        // 4. This year's result on the sheet is the income statement for the year.
        $is = $this->statements()->incomeStatement('2026-01-01', $to);
        $this->assertEqualsWithDelta($is['netResult'], $sheet['currentResult'], 0.01);

        // 5. The year-end preview agrees with the income statement.
        $preview = app(YearEndClosingService::class)->preview($this->current);
        $this->assertEqualsWithDelta($is['netResult'], $preview['net'], 0.01);
    }

    // ── Ledger health and refiling ─────────────────────────────────

    private function health(): array
    {
        return collect(app(\App\Services\Accounting\LedgerHealth::class)->checks())->keyBy('key')->all();
    }

    public function test_a_clean_ledger_passes_every_check(): void
    {
        $this->aYearOfBusiness();

        foreach ($this->health() as $key => $check) {
            $this->assertSame(0, $check['count'], $key);
        }

        $this->get(route('admin.accounting-reports.ledger-health'))->assertOk()->assertSee(__('Ledger Health'));
    }

    public function test_health_finds_misfiled_drifting_and_orphaned_postings(): void
    {
        $category = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $category->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);
        $drifted = Income::create(['branch_id' => $this->branch->id, 'category_id' => $category->id, 'title' => 'Hall',
            'amount' => 75000, 'date' => '2026-02-15', 'status' => true]);
        $gone = Income::create(['branch_id' => $this->branch->id, 'category_id' => $category->id, 'title' => 'Gone',
            'amount' => 10000, 'date' => '2026-02-16', 'status' => true]);

        // Changed behind the observers' back, as a direct database edit would.
        DB::table('incomes')->where('id', $drifted->id)->update(['amount' => 90000, 'date' => '2026-02-20']);
        DB::table('incomes')->where('id', $gone->id)->delete();
        // Filed in the active year although dated last year, as before the fix.
        $misfiled = $this->book('571', '758', 5000, '2025-07-01');
        DB::table('journal_entries')->where('id', $misfiled->id)->update(['fiscal_year_id' => $this->current->id]);
        $this->book('521', '10', 1000, '2026-03-01');

        $health = $this->health();
        $this->assertSame(1, $health['amount_drift']['count']);
        $this->assertSame(1, $health['date_drift']['count']);
        $this->assertSame(1, $health['source_missing']['count']);
        $this->assertSame(1, $health['wrong_year']['count']);
        $this->assertSame(1, $health['heading_money']['count']);
        $this->assertSame(0, $health['unbalanced']['count']);
        $this->assertSame(0, $health['trial_balance']['count']);
    }

    public function test_refile_lists_by_default_and_writes_only_with_apply(): void
    {
        $misfiled = $this->book('571', '758', 5000, '2025-07-01');
        DB::table('journal_entries')->where('id', $misfiled->id)->update(['fiscal_year_id' => $this->current->id, 'accounting_period_id' => null]);

        $this->artisan('accounting:refile')->assertSuccessful();
        $this->assertSame($this->current->id, $misfiled->fresh()->fiscal_year_id);

        $this->artisan('accounting:refile', ['--apply' => true])->assertSuccessful();
        $fresh = $misfiled->fresh();
        $this->assertSame($this->previous->id, $fresh->fiscal_year_id);
        $this->assertSame(AccountingPeriod::forDate('2025-07-01')->id, $fresh->accounting_period_id);
        $this->assertSame(0, $this->health()['wrong_year']['count']);
        $this->assertSame(0, $this->health()['wrong_period']['count']);
    }

    // ── Exports read the same figures as the screens ───────────────

    public function test_every_statement_downloads_as_pdf_and_csv(): void
    {
        $this->aYearOfBusiness();

        foreach (['trial-balance', 'balance-sheet', 'income-statement'] as $report) {
            $this->get(route('admin.accounting-reports.statement-export', ['report' => $report, 'format' => 'pdf', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']))
                ->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->get(route('admin.accounting-reports.statement-export', ['report' => $report, 'format' => 'csv', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']))
                ->assertOk()->assertDownload($report.'-2026-12-31.csv');
        }
    }

    public function test_the_csv_carries_the_screen_totals(): void
    {
        $this->aYearOfBusiness();

        $csv = $this->get(route('admin.accounting-reports.statement-export', ['report' => 'balance-sheet', 'format' => 'csv', 'end_date' => '2026-12-31']))
            ->streamedContent();
        $sheet = $this->statements()->balanceSheet('2026-12-31');
        $this->assertStringContainsString(number_format($sheet['totalAssets'], 2, '.', ''), $csv);
        $this->assertStringContainsString(number_format($sheet['totalEquity'] + $sheet['totalLiab'], 2, '.', ''), $csv);

        $csv = $this->get(route('admin.accounting-reports.statement-export', ['report' => 'income-statement', 'format' => 'csv', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']))
            ->streamedContent();
        $this->assertStringContainsString(number_format(2800000 - 7700000 + 150000, 2, '.', ''), $csv);
    }

    // ── After a year is closed (paxhitestbed review M1, M2) ────────

    public function test_statements_still_tell_the_truth_after_the_year_is_closed(): void
    {
        $this->book('521', '101', 5000000, '2025-01-05');
        $this->book('571', '706', 3000000, '2025-06-01');
        $this->book('661', '571', 1000000, '2025-06-30');
        $this->book('571', '822', 100000, '2025-07-01');
        $this->closePeriods($this->previous);
        app(YearEndClosingService::class)->close($this->previous);

        // The closed year's income statement still shows its result.
        $is = $this->statements()->incomeStatement('2025-01-01', '2025-12-31');
        $this->assertEquals(3000000, $is['totalRevenue']);
        $this->assertEquals(2100000, $is['netResult']);

        // The balance sheet balances, with the result now in retained earnings.
        $sheet = $this->statements()->balanceSheet('2025-12-31');
        $this->assertTrue($sheet['balanced']);
        $this->assertEquals(2100000, $sheet['sections']['equity']->first(fn ($r) => $r->account->account_code === '131')?->balance);

        // The cash flow's result line is the income statement's, not financing.
        $cash = app(\App\Services\CashFlowStatementService::class)->statement('2025-01-01', '2025-12-31');
        $result = collect($cash['sections']['operating']['items'])->firstWhere('key', 'net_result');
        $this->assertEquals($is['netResult'], $result['amount']);
        $this->assertEquals(0.0, (float) collect($cash['sections']['financing']['items'])->where('key', 'equity')->sum('amount') - 5000000);
    }

    public function test_class_9_stays_outside_the_balance_sheet_totals(): void
    {
        $nine = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => '901', 'account_name' => 'Commitments given',
            'class_number' => 8, 'account_type' => 'other', 'normal_balance' => 'debit', 'is_active' => true]);
        $nine2 = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => '905', 'account_name' => 'Commitments contra',
            'class_number' => 8, 'account_type' => 'other', 'normal_balance' => 'credit', 'is_active' => true]);
        $this->a['901'] = $nine;
        $this->a['905'] = $nine2;
        $this->book('521', '101', 1000, '2026-02-01');
        $this->book('901', '905', 50000, '2026-02-02');

        $sheet = $this->statements()->balanceSheet('2026-12-31');
        $this->assertTrue($sheet['balanced']);
        $this->assertEquals(1000, $sheet['totalAssets']);
        $this->assertCount(2, $sheet['unclassified']);
    }

    // ── Fiscal year order and overlap (review S3) ──────────────────

    public function test_fiscal_years_cannot_overlap(): void
    {
        $this->post(route('admin.fiscal-years.store'), ['name' => 'Clash', 'start_date' => '2026-09-01', 'end_date' => '2027-08-31'])
            ->assertSessionHas('error');
        $this->assertSame(2, FiscalYear::count());
    }

    public function test_years_close_oldest_first_and_reopen_newest_first(): void
    {
        $this->book('571', '706', 1000, '2025-03-01');
        $this->book('571', '706', 1000, '2026-03-01');
        $this->closePeriods($this->previous);
        $this->closePeriods($this->current);
        $service = app(YearEndClosingService::class);

        try {
            $service->close($this->current);
            $this->fail('closed the newer year first');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('FY2025', $e->getMessage());
        }

        $service->close($this->previous);
        $service->close($this->current->fresh());

        $this->expectException(RuntimeException::class);
        $service->reopen($this->previous->fresh());
    }

    public function test_a_year_with_stop_level_health_findings_cannot_close(): void
    {
        $entry = $this->book('571', '706', 1000, '2025-03-01');
        DB::table('journal_entry_lines')->where('journal_entry_id', $entry->id)->where('line_number', 2)->update(['credit' => 900]);
        $this->closePeriods($this->previous);

        $this->expectException(RuntimeException::class);
        app(YearEndClosingService::class)->close($this->previous);
    }

    public function test_refile_leaves_entries_touching_a_closed_year_alone(): void
    {
        $misfiled = $this->book('571', '758', 5000, '2025-07-01');
        DB::table('journal_entries')->where('id', $misfiled->id)->update(['fiscal_year_id' => $this->current->id]);
        $this->previous->update(['is_closed' => true]);

        $this->artisan('accounting:refile', ['--apply' => true])->assertSuccessful();

        $this->assertSame($this->current->id, $misfiled->fresh()->fiscal_year_id);
    }

    // ── No catch-all mapping rule (school's choice, 2026-11-23) ────

    public function test_a_catch_all_income_rule_cannot_be_saved(): void
    {
        $this->post(route('admin.account-mappings.save'), [
            'mapping_type' => 'income', 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id,
        ])->assertSessionHasErrors('category_id');
    }

    public function test_upgrading_turns_a_catch_all_into_one_rule_per_category(): void
    {
        $hall = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        $gifts = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Gifts', 'slug' => 'gifts', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $gifts->id,
            'debit_account_id' => $this->a['521']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => null,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['706']->id, 'status' => 'active']);

        (require database_path('migrations/2026_11_23_100000_expand_catch_all_account_mappings.php'))->up();

        $hallRule = DefaultAccountMapping::where('mapping_type', 'income')->where('category_id', $hall->id)->first();
        $this->assertSame($this->a['706']->id, $hallRule?->credit_account_id, 'the unmapped category inherits the catch-all');
        $this->assertSame($this->a['758']->id, DefaultAccountMapping::where('category_id', $gifts->id)->value('credit_account_id'), 'an existing rule is kept');
        $this->assertNull(DefaultAccountMapping::whereNull('category_id')->where('mapping_type', 'income')->value('debit_account_id'));

        $income = Income::create(['branch_id' => $this->branch->id, 'category_id' => $hall->id, 'title' => 'Hall', 'amount' => 5000, 'date' => '2026-02-15', 'status' => true]);
        $this->assertSame('active', TransactionMapping::where('transaction_type', 'income')->where('transaction_id', $income->id)->value('status'));
    }

    // ── SYSCOHADA result allocation (school's choice, 2026-11-23) ──

    private function closeLastYearWithProfit(float $profit): void
    {
        $this->book('571', '706', $profit, '2025-03-01');
        $this->closePeriods($this->previous);
        app(YearEndClosingService::class)->close($this->previous);
    }

    public function test_a_profit_is_split_between_reserves_and_carried_forward(): void
    {
        $this->closeLastYearWithProfit(500000);
        $allocation = app(\App\Services\ResultAllocationService::class);
        $this->assertEquals(500000, $allocation->unallocated($this->previous->fresh()));

        $entry = $allocation->allocate($this->previous->fresh(), '2026-03-31', 100000);

        $this->assertTrue($entry->is_posted);
        $this->assertSame($this->current->id, $entry->fiscal_year_id);
        $this->assertEqualsWithDelta(0, (float) $this->a['131']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(100000, (float) $this->a['111']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(400000, (float) $this->a['121']->postedBalance(), 0.01);
        $this->assertEquals(0, $allocation->unallocated($this->previous->fresh()));
        $this->assertTrue($this->statements()->balanceSheet('2026-12-31')['balanced']);

        // It moves no cash: the cash flow's result and financing stay clean.
        $cash = app(\App\Services\CashFlowStatementService::class)->statement('2026-01-01', '2026-12-31');
        $this->assertEquals(0.0, (float) collect($cash['sections']['financing']['items'])->sum('amount'));
    }

    public function test_a_loss_is_carried_forward(): void
    {
        $this->book('661', '571', 80000, '2025-03-01');
        $this->closePeriods($this->previous);
        app(YearEndClosingService::class)->close($this->previous);
        $this->assertEqualsWithDelta(80000, (float) $this->a['139']->postedBalance(), 0.01);

        app(\App\Services\ResultAllocationService::class)->allocate($this->previous->fresh(), '2026-02-01');

        $this->assertEqualsWithDelta(0, (float) $this->a['139']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(80000, (float) $this->a['129']->postedBalance(), 0.01);
    }

    public function test_allocation_is_refused_for_an_open_year_or_more_than_the_profit(): void
    {
        $allocation = app(\App\Services\ResultAllocationService::class);
        try {
            $allocation->allocate($this->previous, '2026-02-01');
            $this->fail('allocated an open year');
        } catch (RuntimeException) {
        }

        $this->closeLastYearWithProfit(50000);
        $this->expectException(RuntimeException::class);
        $allocation->allocate($this->previous->fresh(), '2026-02-01', 60000);
    }

    public function test_an_allocated_year_reopens_only_after_the_allocation_is_undone(): void
    {
        $this->closeLastYearWithProfit(500000);
        $allocation = app(\App\Services\ResultAllocationService::class);
        $allocation->allocate($this->previous->fresh(), '2026-03-31', 100000);

        try {
            app(YearEndClosingService::class)->reopen($this->previous->fresh());
            $this->fail('reopened over a standing allocation');
        } catch (RuntimeException) {
        }

        $allocation->undo($this->previous->fresh());
        $this->assertEquals(500000, $allocation->unallocated($this->previous->fresh()));
        $this->assertNull($allocation->liveAllocation($this->previous->fresh()));

        app(YearEndClosingService::class)->reopen($this->previous->fresh());
        $this->assertFalse($this->previous->fresh()->is_closed);
    }

    public function test_the_closing_screen_allocates_the_result(): void
    {
        $this->closeLastYearWithProfit(300000);

        $this->get(route('admin.fiscal-years.closing', $this->previous))->assertOk()->assertSee(__('Allocate the result'));
        $this->post(route('admin.fiscal-years.allocate-result', $this->previous), ['reviewed' => 1,
            'date' => '2026-04-15', 'to_reserves' => 30000, 'reserve_account_id' => $this->a['111']->id,
        ])->assertSessionHas('success');

        $this->assertEqualsWithDelta(270000, (float) $this->a['121']->postedBalance(), 0.01);
        $this->get(route('admin.fiscal-years.closing', $this->previous))->assertOk()->assertSee(__('Undo allocation'));
    }

    // ── Payment accounts linked to the books (agreed with paxhitestbed) ──

    private function box(string $title, ?string $ledgerCode): \App\Models\PaymentAccount
    {
        $type = \App\Models\PaymentAccountType::firstOrCreate(['slug' => 'cash'], ['branch_id' => $this->branch->id, 'title' => 'Cash', 'status' => true]);

        return \App\Models\PaymentAccount::create([
            'branch_id' => $this->branch->id, 'title' => $title, 'account_type_id' => $type->id,
            'chart_of_account_id' => $ledgerCode ? $this->a[$ledgerCode]->id : null,
            'opening_balance' => 0, 'current_balance' => 0, 'status' => true,
        ]);
    }

    private function hallCategory(): IncomeCategory
    {
        $category = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $category->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);

        return $category;
    }

    public function test_money_received_into_a_linked_bank_posts_to_that_bank(): void
    {
        $bank = $this->box('School bank', '521');
        $income = Income::create(['branch_id' => $this->branch->id, 'category_id' => $this->hallCategory()->id, 'title' => 'Hall',
            'amount' => 75000, 'date' => '2026-02-15', 'status' => true, 'payment_account_id' => $bank->id]);

        $mapping = TransactionMapping::where('transaction_type', 'income')->where('transaction_id', $income->id)->firstOrFail();
        $this->assertSame($this->a['521']->id, $mapping->debit_account_id);
        $this->assertEqualsWithDelta(75000, (float) $this->a['521']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(0, (float) $this->a['571']->postedBalance(), 0.01);

        // Moving it to another account moves the posting with it.
        $till = $this->box('Till', '571');
        $income->update(['payment_account_id' => $till->id]);
        $this->assertEqualsWithDelta(0, (float) $this->a['521']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(75000, (float) $this->a['571']->postedBalance(), 0.01);
    }

    public function test_an_unlinked_payment_account_falls_back_to_the_mapping(): void
    {
        $unlinked = $this->box('Petty cash', null);
        Income::create(['branch_id' => $this->branch->id, 'category_id' => $this->hallCategory()->id, 'title' => 'Hall',
            'amount' => 10000, 'date' => '2026-02-15', 'status' => true, 'payment_account_id' => $unlinked->id]);

        $this->assertEqualsWithDelta(10000, (float) $this->a['571']->postedBalance(), 0.01);
    }

    public function test_an_expense_paid_from_a_linked_bank_credits_that_bank(): void
    {
        $bank = $this->box('School bank', '521');
        $category = \App\Models\ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Salaries', 'slug' => 'salaries', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $category->id,
            'debit_account_id' => $this->a['661']->id, 'credit_account_id' => $this->a['571']->id, 'status' => 'active']);

        \App\Models\Expense::create(['branch_id' => $this->branch->id, 'category_id' => $category->id, 'title' => 'March',
            'amount' => 40000, 'date' => '2026-03-31', 'status' => true, 'payment_account_id' => $bank->id]);

        $this->assertEqualsWithDelta(-40000, (float) $this->a['521']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(0, (float) $this->a['571']->postedBalance(), 0.01);
    }

    public function test_a_transfer_between_linked_accounts_is_posted_and_reversed_on_delete(): void
    {
        $bank = $this->box('School bank', '521');
        $till = $this->box('Till', '571');
        app(\App\Services\PaymentAccountService::class)->credit($till, 100000, ['transaction_date' => '2026-02-01', 'title' => 'Float']);

        $this->post(route('admin.payment-account-transfer.store'), ['reviewed' => 1,
            'from_account_id' => $till->id, 'to_account_id' => $bank->id, 'amount' => 60000, 'transfer_date' => '2026-02-10',
        ])->assertRedirect();

        $this->assertEqualsWithDelta(60000, (float) $this->a['521']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(-60000, (float) $this->a['571']->postedBalance(), 0.01);

        $transfer = \App\Models\PaymentAccountTransfer::firstOrFail();
        $this->delete(route('admin.payment-account-transfer.destroy', $transfer), ['reviewed' => 1])->assertRedirect();
        $this->assertEqualsWithDelta(0, (float) $this->a['521']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(0, (float) $this->a['571']->postedBalance(), 0.01);
    }

    public function test_health_compares_each_book_with_its_ledger_account(): void
    {
        $bank = $this->box('School bank', '521');
        Income::create(['branch_id' => $this->branch->id, 'category_id' => $this->hallCategory()->id, 'title' => 'Hall',
            'amount' => 75000, 'date' => '2026-02-15', 'status' => true, 'payment_account_id' => $bank->id]);
        app(\App\Services\PaymentAccountService::class)->credit($bank, 75000, ['transaction_date' => '2026-02-15', 'title' => 'Hall']);
        $this->assertSame(0, $this->health()['book_vs_ledger']['count']);

        // A deposit typed on the cash book only.
        app(\App\Services\PaymentAccountService::class)->credit($bank, 5000, ['transaction_date' => '2026-02-16', 'title' => 'Typed on the book']);
        $this->assertSame(1, $this->health()['book_vs_ledger']['count']);
    }

    public function test_the_payment_account_form_links_only_class_5_detail_accounts(): void
    {
        $type = \App\Models\PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);

        $this->post(route('admin.payment-account.store'), [
            'title' => 'Wrong', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['706']->id,
            'opening_balance' => 0, 'status' => 1,
        ])->assertSessionHasErrors('chart_of_account_id');

        $this->post(route('admin.payment-account.store'), [
            'title' => 'Bank', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['521']->id,
            'opening_balance' => 0, 'status' => 1,
        ])->assertRedirect();
        $this->assertSame($this->a['521']->id, \App\Models\PaymentAccount::where('title', 'Bank')->value('chart_of_account_id'));
    }

    public function test_history_from_before_the_link_is_not_flagged(): void
    {
        // Years of bank postings, then the school starts keeping a linked book.
        $this->book('521', '101', 900000, '2026-01-05');
        \Illuminate\Support\Facades\DB::table('journal_entries')->update(['created_at' => now()->subYear()]);
        $bank = $this->box('School bank', '521');

        $this->assertSame(0, $this->health()['book_vs_ledger']['count']);

        app(\App\Services\PaymentAccountService::class)->credit($bank, 5000, ['transaction_date' => '2026-03-01', 'title' => 'Typed on the book only']);
        $this->assertSame(1, $this->health()['book_vs_ledger']['count'], 'what happens after the link is still compared');
    }

    // ── Full financial report (paxhitestbed FinancialReport) ───────

    public function test_the_full_report_carries_the_same_figures_as_the_statements_beside_the_year_before(): void
    {
        $this->travelTo('2027-02-01');
        $this->aYearOfBusiness();

        $data = app(\App\Services\Accounting\FinancialReport::class)->build($this->current);
        $statements = $this->statements();

        $this->assertSame('2026-12-31', $data['to']);
        $this->assertFalse($data['interim']);
        $this->assertSame($this->previous->id, $data['previous']->id);
        $this->assertEqualsWithDelta($statements->incomeStatement('2026-01-01', '2026-12-31')['netResult'], $data['income']['netResult'], 0.01);
        $this->assertEqualsWithDelta(2000000, $data['incomeBefore']['netResult'], 0.01, 'last year: 3,000,000 fees less 1,000,000 salaries');
        $this->assertEqualsWithDelta($statements->balanceSheet('2026-12-31')['totalAssets'], $data['sheet']['totalAssets'], 0.01);

        // Fees appear once, this year and last year side by side.
        $fees = $data['incomeLines']['revenue']->firstWhere(fn ($l) => $l->account->account_code === '706');
        $this->assertEqualsWithDelta(2800000, $fees->now, 0.01);
        $this->assertEqualsWithDelta(3000000, $fees->before, 0.01);

        // The detail adds up to the statement it explains.
        $this->assertCount(12, $data['months']);
        $this->assertEqualsWithDelta($data['income']['totalRevenue'], collect($data['months'])->sum('income'), 0.01);
        $this->assertEqualsWithDelta($data['income']['totalExpense'], $data['sources']->filter(fn ($s) => $s->code[0] === '6')->sum('amount'), 0.01);
        $this->assertEqualsWithDelta($data['trial']['totals']['closing_debit'], $data['trial']['totals']['closing_credit'], 0.01);
        $this->assertContains(__('Student fees'), array_column($data['notes'], 'title'));

        // A date to come stops at today, and says the year is not finished.
        $this->travelTo('2026-08-15');
        $part = app(\App\Services\Accounting\FinancialReport::class)->build($this->current, '2026-12-31');
        $this->assertSame('2026-08-15', $part['to']);
        $this->assertTrue($part['interim']);

        $html = view('admin.accounting.reports.pdf.financial-report', $part + ['school' => null, 'currency' => 'FCFA'])->render();
        $this->assertStringContainsString('FY2026', $html);
        $this->assertStringContainsString(__('Trial Balance'), $html);
        $this->assertStringContainsString(__('Interim, the year is not finished'), $html);
    }

    public function test_the_full_report_downloads_as_one_pdf(): void
    {
        $this->travelTo('2027-02-01');
        $this->aYearOfBusiness();

        $this->get(route('admin.accounting-reports.financial-report', ['fiscal_year_id' => $this->current->id]))
            ->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertDownload('financial-report-fy2026-2026-12-31.pdf');
        // With no year chosen: the year of today, or the latest.
        $this->get(route('admin.accounting-reports.financial-report'))->assertOk();
        // The first year has nothing before it: one column.
        $this->get(route('admin.accounting-reports.financial-report', ['fiscal_year_id' => $this->previous->id]))->assertOk();

        $this->get(route('admin.accounting-reports.index'))->assertOk()
            ->assertSee(route('admin.accounting-reports.financial-report'), false);
    }

    public function test_the_trial_balance_shows_the_opening_and_reads_across_by_class(): void
    {
        $this->aYearOfBusiness();

        $tb = $this->statements()->trialBalance('2026-01-01', '2026-12-31');
        $bank = $tb['rows']->first(fn ($r) => $r->account->account_code === '521');
        $this->assertEqualsWithDelta(7000000, $bank->opening_debit, 0.01, '5,000,000 + 3,000,000 - 1,000,000 before the year');
        foreach ($tb['rows'] as $r) {
            $this->assertEqualsWithDelta(
                $r->closing_debit - $r->closing_credit,
                $r->opening_debit - $r->opening_credit + $r->period_debit - $r->period_credit,
                0.01, 'opening + period = closing for '.$r->account->account_code);
        }
        $this->assertEqualsWithDelta($tb['totals']['opening_debit'], $tb['totals']['opening_credit'], 0.01);
        $this->assertEqualsWithDelta(2000000, $tb['classes'][1]['period_credit'], 0.01, 'the bank loan, class 1');

        $this->get(route('admin.accounting-reports.trial-balance', ['fiscal_year_id' => $this->current->id]))->assertOk()
            ->assertSee(__('Opening'))
            ->assertSee(\App\Services\Accounting\FinancialStatements::className(5))
            ->assertSee(__('Total class :n', ['n' => 5]));
        $csv = $this->get(route('admin.accounting-reports.statement-export', ['report' => 'trial-balance', 'format' => 'csv', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']))->streamedContent();
        $this->assertStringContainsString(__('Opening Debit'), $csv);
        $this->assertStringContainsString('7000000.00', $csv);
    }

    public function test_one_accounts_ledger_downloads_as_pdf_and_csv(): void
    {
        $this->aYearOfBusiness();
        $q = ['account_id' => $this->a['521']->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'];

        $this->get(route('admin.accounting-reports.account-ledger', $q))->assertOk()
            ->assertSee(route('admin.accounting-reports.account-ledger-export', $q + ['format' => 'pdf']));
        $this->get(route('admin.accounting-reports.account-ledger-export', $q + ['format' => 'pdf']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $csv = $this->get(route('admin.accounting-reports.account-ledger-export', $q + ['format' => 'csv']))
            ->assertDownload('ledger-521-2026-12-31.csv')->streamedContent();
        $this->assertStringContainsString('7000000.00', $csv, 'the opening balance');
        $this->assertStringContainsString('-1950000.00', $csv, 'the closing balance: overdrawn');
    }

    /** A posted opening entry with the lines given as [code, debit, credit]. */
    private function opening(string $date, array $lines): JournalEntry
    {
        $entry = JournalEntry::create(['branch_id' => $this->branch->id, 'entry_number' => JournalEntry::generateEntryNumber($date),
            'entry_date' => $date, 'fiscal_year_id' => FiscalYear::forDate($date)?->id, 'accounting_period_id' => AccountingPeriod::forDate($date)?->id,
            'journal_type' => 'opening', 'description' => 'Opening']);
        foreach ($lines as $i => [$code, $debit, $credit]) {
            $entry->lines()->create(['account_id' => $this->a[$code]->id, 'line_number' => $i + 1, 'debit' => $debit, 'credit' => $credit]);
        }
        $entry->post();

        return $entry;
    }

    public function test_opening_entries_are_cash_at_the_start_not_movements_of_the_year(): void
    {
        // An old bus with its past depreciation, and the bank's balance, both
        // entered on the first day of the books; then a year's fees.
        $this->opening('2026-01-01', [['215', 12000000, 0], ['281', 0, 4400000], ['121', 0, 7600000]]);
        $bank = $this->opening('2026-01-01', [['521', 1000000, 0], ['121', 0, 1000000]]);
        $this->book('571', '706', 2500000, '2026-02-01');

        $cash = app(\App\Services\CashFlowStatementService::class)->statement('2026-01-01', '2026-12-31');
        $items = fn ($section) => collect($cash['sections'][$section]['items'])->keyBy('key');
        $this->assertEqualsWithDelta(2500000, $items('operating')['net_result']['amount'], 0.01, 'the income statement\'s result, nothing of the opening capital');
        $this->assertArrayNotHasKey('acquisitions', $items('investing')->all(), 'the old bus is no purchase of the year');
        $this->assertArrayNotHasKey('depreciation', $items('operating')->all());
        $this->assertEqualsWithDelta(1000000, $cash['opening_cash'], 0.01);
        $this->assertEqualsWithDelta(1000000, $cash['opening_entries_cash'], 0.01);
        $this->assertEqualsWithDelta(3500000, $cash['closing_cash'], 0.01);
        $this->assertTrue($cash['balanced']);

        // The bank's opening taken back: the reversal keeps the type, the two cancel.
        $reversal = app(\App\Services\Accounting\PeriodControls::class)->reverseEntry($bank, '2026-03-01', null, 'Wrong bank');
        $this->assertSame('opening', $reversal->journal_type);
        $cash = app(\App\Services\CashFlowStatementService::class)->statement('2026-01-01', '2026-12-31');
        $this->assertEqualsWithDelta(0, $cash['opening_entries_cash'], 0.01);
        $this->assertEqualsWithDelta(2500000, $cash['closing_cash'], 0.01);
        $this->assertTrue($cash['balanced']);

        // Called "opening" but carrying income: a movement, as the income statement has it.
        $this->opening('2026-04-01', [['571', 300000, 0], ['758', 0, 300000]]);
        $cash = app(\App\Services\CashFlowStatementService::class)->statement('2026-01-01', '2026-12-31');
        $this->assertEqualsWithDelta(2800000, collect($cash['sections']['operating']['items'])->firstWhere('key', 'net_result')['amount'], 0.01);
        $this->assertTrue($cash['balanced']);
    }

    public function test_the_full_report_still_names_what_is_missing_once_an_opening_entry_exists(): void
    {
        $this->travelTo('2027-02-01');
        $this->opening('2026-01-01', [['521', 1000000, 0], ['121', 0, 1000000]]);

        $data = app(\App\Services\Accounting\FinancialReport::class)->build($this->current);
        $note = collect($data['notes'])->firstWhere('title', __('Not in these statements'));
        $this->assertNotNull($note, 'one opening entry does not mean all were made');
        $this->assertStringNotContainsString('No balances from before', $note['text']);
        $this->assertStringContainsString(__('land'), $note['text']);
        $this->assertEqualsWithDelta(0, $data['income']['netResult'], 0.01);
        $this->assertEqualsWithDelta(0, collect($data['cash']['sections']['operating']['items'])->firstWhere('key', 'net_result')['amount'], 0.01);

        // On a French page: no "Bilan (Bilan)", and the chart's French names.
        $this->a['521']->update(['account_name_fr' => 'Banques locales']);
        app()->setLocale('fr');
        try {
            $html = view('admin.accounting.reports.pdf.financial-report', app(\App\Services\Accounting\FinancialReport::class)->build($this->current) + ['school' => null, 'currency' => 'FCFA'])->render();
        } finally {
            app()->setLocale('en');
        }
        $this->assertStringNotContainsString('(Bilan)', $html);
        $this->assertStringContainsString('Banques locales', $html);
    }

    // ── One Reports page and the C items of the 2026-12-27 review ────

    public function test_one_reports_page_holds_the_account_ledger_and_the_menu_names_the_statements(): void
    {
        $this->get(route('admin.accounting-reports.general-ledger'))->assertRedirect(route('admin.accounting-reports.index'));
        $this->get(route('admin.accounting-reports.account-ledger'))->assertRedirect(route('admin.accounting-reports.general-ledger', ['choose' => 1]));
        $this->get(route('admin.accounting-reports.general-ledger', ['choose' => 1]))->assertRedirect(route('admin.accounting-reports.index', ['choose' => 1]));

        $page = $this->get(route('admin.accounting-reports.index', ['choose' => 1]))->assertOk();
        $page->assertSee('Choose an account to see its ledger.')->assertSee('name="account_id" data-find', false)
            ->assertSee(route('admin.accounting-reports.financial-report'))
            ->assertSee(route('admin.accounting-reports.trial-balance'))
            ->assertSee(route('admin.accounting-reports.balance-sheet'))
            ->assertSee(route('admin.accounting-reports.income-statement'))
            ->assertSee('js/find-select.js', false)
            ->assertDontSee('>Accounting Reports</a>', false);
    }

    public function test_the_chart_page_names_the_classes_and_drops_the_meaningless_total(): void
    {
        $this->get(route('admin.chart-of-accounts.index'))->assertOk()
            ->assertSee('1 Capital accounts')->assertSee('7 Revenue')->assertDontSee('Total Balance');
    }

    public function test_one_save_keeps_every_mapping_or_none(): void
    {
        $hall = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        $gifts = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Gifts', 'slug' => 'gifts', 'status' => true]);
        $this->get(route('admin.account-mappings.index'))->assertOk()->assertSee('Save all mappings')->assertSee('data-find', false);

        $row = fn ($cat, $debit, $credit) => ['mapping_type' => 'income', 'category_id' => $cat->id,
            'debit_account_id' => $debit ? $this->a[$debit]->id : '', 'credit_account_id' => $credit ? $this->a[$credit]->id : ''];

        // One half-filled row: nothing is saved, and the row is named.
        $this->post(route('admin.account-mappings.save'), ['rows' => [$row($hall, '571', '758'), $row($gifts, '571', null)]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Nothing was saved') && str_contains($m, 'Gifts'));
        $this->assertSame(0, DefaultAccountMapping::count());

        // A heading is refused the same way.
        $this->post(route('admin.account-mappings.save'), ['rows' => [$row($hall, '571', '10')]])->assertSessionHas('error');
        $this->assertSame(0, DefaultAccountMapping::count());

        // Both filled, one empty row skipped.
        $empty = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Later', 'slug' => 'later', 'status' => true]);
        $this->post(route('admin.account-mappings.save'), ['rows' => [$row($hall, '571', '758'), $row($gifts, '521', '758'), $row($empty, null, null)]])
            ->assertSessionHas('success', '2 mappings saved.');
        $this->assertSame(2, DefaultAccountMapping::where('status', 'active')->count());
        $this->assertSame($this->a['521']->id, (int) DefaultAccountMapping::where('category_id', $gifts->id)->value('debit_account_id'));

        // Saved again unchanged: nothing to do.
        $this->post(route('admin.account-mappings.save'), ['rows' => [$row($hall, '571', '758')]])->assertSessionHas('success', 'Nothing had changed.');

        // A saved rule emptied on both sides is kept, and named (V2).
        $this->post(route('admin.account-mappings.save'), ['rows' => [$row($gifts, null, null)]])
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'Gifts'));
        $this->assertSame(2, DefaultAccountMapping::where('status', 'active')->count());

        // Made-up requests are refused as invalid, not a server error (V4).
        $this->post(route('admin.account-mappings.save'), ['rows' => ['text']])->assertSessionHasErrors('rows.0');
        $this->post(route('admin.account-mappings.save'), ['rows' => [['mapping_type' => 'income', 'category_id' => $hall->id, 'debit_account_id' => [1, 2], 'credit_account_id' => $this->a['758']->id]]])
            ->assertSessionHasErrors('rows.0.debit_account_id');

        // Save with nothing changed: every row switched off, only bulk sent (W1).
        $this->post(route('admin.account-mappings.save'), ['bulk' => 1])->assertSessionHas('success', 'Nothing had changed.')->assertSessionHasNoErrors();

        // The old single-rule form refuses it too (X3).
        $this->post(route('admin.account-mappings.save'), ['mapping_type' => 'income', 'category_id' => 99999, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'no longer exists'));

        // A made-up category is refused (W5).
        $this->post(route('admin.account-mappings.save'), ['bulk' => 1, 'rows' => [['mapping_type' => 'income', 'category_id' => 99999, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id]]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Nothing was saved'));
        $this->assertSame(0, DefaultAccountMapping::where('category_id', 99999)->count());

        // The page marks changed rows and opens a find box only on request (V1, V3).
        $this->get(route('admin.account-mappings.index'))->assertOk()
            ->assertSee('data-find="toggle"', false)->assertSee('data-saved="'.$this->a['521']->id.'"', false)->assertSee('data-changed-count', false)
            ->assertSee('name="bulk" value="1"', false)->assertSee('form="mappings-form" data-save-all disabled', false)
            ->assertSee('data-bottom-bar', false)->assertSee('data-find-slot', false);
    }

    public function test_the_statement_pdfs_carry_the_signature_lines(): void
    {
        $pdf = $this->get(route('admin.accounting-reports.statement-export', ['report' => 'trial-balance', 'format' => 'pdf']));
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('Content-Type'));
        $html = view('admin.accounting.reports.pdf.partials.signatures')->render();
        $this->assertStringContainsString('Prepared by', $html);
    }
}
