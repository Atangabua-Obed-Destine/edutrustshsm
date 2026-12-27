<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\YearEndClosingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Closing a fiscal year used to flip a flag and nothing else, so profit-and-loss
 * balances ran forever and the year's result never reached equity.
 */
class YearEndClosingTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private FiscalYear $year;
    private ChartOfAccount $cash;
    private ChartOfAccount $tuition;
    private ChartOfAccount $salaries;
    private ChartOfAccount $loss;
    private ChartOfAccount $profit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);

        $admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin',
            'email' => 'admin@example.test', 'password' => 'password',
            'role' => 'super_admin', 'is_active' => true,
        ]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $this->year = FiscalYear::create([
            'branch_id' => $this->branch->id, 'name' => 'FY2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'is_active' => true, 'is_closed' => false,
        ]);

        AccountingPeriod::create([
            'branch_id' => $this->branch->id, 'fiscal_year_id' => $this->year->id,
            'name' => 'January 2026', 'period_number' => 1,
            'start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'is_closed' => false,
        ]);

        $this->cash = $this->account('521', 5, 'debit', 'Bank');
        $this->tuition = $this->account('706', 7, 'credit', 'Tuition Revenue');
        $this->salaries = $this->account('661', 6, 'debit', 'Salaries');
        $this->profit = $this->account('131', 1, 'credit', 'Net Result: Profit');
        $this->loss = $this->account('139', 1, 'debit', 'Net Result: Loss');
    }

    private function account(string $code, int $class, string $normal, string $name): ChartOfAccount
    {
        return ChartOfAccount::create([
            'branch_id' => $this->branch->id, 'account_code' => $code,
            'account_name' => $name, 'class_number' => $class,
            'account_type' => match ((int) $class) { 1 => 'equity', 4 => 'liability', 6 => 'expense', 7 => 'revenue', 8 => 'other', default => 'asset' }, 'normal_balance' => $normal, 'is_active' => true,
        ]);
    }

    /** Post a simple two-line entry inside the year. */
    private function postEntry(ChartOfAccount $debit, ChartOfAccount $credit, float $amount, string $date = '2026-01-15'): void
    {
        $period = AccountingPeriod::where('fiscal_year_id', $this->year->id)->first();

        $entry = JournalEntry::create([
            'branch_id' => $this->branch->id,
            'entry_number' => JournalEntry::generateEntryNumber(),
            'entry_date' => $date,
            'fiscal_year_id' => $this->year->id,
            'accounting_period_id' => $period->id,
            'journal_type' => 'general',
            'description' => 'Test entry',
        ]);
        $entry->lines()->create(['account_id' => $debit->id, 'line_number' => 1, 'debit' => $amount, 'credit' => 0]);
        $entry->lines()->create(['account_id' => $credit->id, 'line_number' => 2, 'debit' => 0, 'credit' => $amount]);
        $entry->post();
    }

    private function closeEverything(): void
    {
        AccountingPeriod::where('fiscal_year_id', $this->year->id)->update(['is_closed' => true]);
    }

    private function service(): YearEndClosingService
    {
        return app(YearEndClosingService::class);
    }

    public function test_the_preview_reports_revenue_expenses_and_net(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);   // revenue
        $this->postEntry($this->salaries, $this->cash, 60000);   // expense

        $preview = $this->service()->preview($this->year);

        $this->assertEquals(100000, $preview['revenue']);
        $this->assertEquals(60000, $preview['expenses']);
        $this->assertEquals(40000, $preview['net']);
    }

    public function test_closing_zeroes_the_profit_and_loss_accounts(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->postEntry($this->salaries, $this->cash, 60000);
        $this->closeEverything();

        $this->service()->close($this->year);

        // After closing, class 6 and 7 must carry nothing forward.
        $this->assertEqualsWithDelta(0, (float) $this->tuition->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(0, (float) $this->salaries->postedBalance(), 0.01);
    }

    public function test_a_profit_lands_in_131(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->postEntry($this->salaries, $this->cash, 60000);
        $this->closeEverything();

        $this->service()->close($this->year);

        // SYSCOHADA: the year's result sits in 13 until it is allocated.
        $this->assertEqualsWithDelta(40000, (float) $this->profit->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(0, (float) $this->loss->postedBalance(), 0.01);
    }

    public function test_a_loss_lands_in_139(): void
    {
        $this->postEntry($this->cash, $this->tuition, 40000);
        $this->postEntry($this->salaries, $this->cash, 100000);
        $this->closeEverything();

        $this->service()->close($this->year);

        // A 60,000 loss reduces equity.
        $this->assertEqualsWithDelta(60000, (float) $this->loss->postedBalance(), 0.01);
    }

    public function test_the_closing_entry_balances(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->postEntry($this->salaries, $this->cash, 60000);
        $this->closeEverything();

        $entry = $this->service()->close($this->year);

        $this->assertEqualsWithDelta(
            (float) $entry->lines->sum('debit'),
            (float) $entry->lines->sum('credit'),
            0.01
        );
        $this->assertTrue($entry->is_posted);
        $this->assertSame('closing', $entry->journal_type);
    }

    public function test_the_year_is_marked_closed(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->closeEverything();

        $this->service()->close($this->year);

        $this->year->refresh();
        $this->assertTrue($this->year->is_closed);
        $this->assertFalse($this->year->is_active);
    }

    public function test_a_year_with_open_periods_cannot_be_closed(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        // Period deliberately left open.

        $this->expectExceptionMessage('All periods must be closed');
        $this->service()->close($this->year);
    }

    public function test_a_year_with_unposted_entries_cannot_be_closed(): void
    {
        $period = AccountingPeriod::where('fiscal_year_id', $this->year->id)->first();
        JournalEntry::create([
            'branch_id' => $this->branch->id,
            'entry_number' => 'JE-2026-9000', 'entry_date' => '2026-01-15',
            'fiscal_year_id' => $this->year->id, 'accounting_period_id' => $period->id,
            'journal_type' => 'general', 'description' => 'Draft', 'is_posted' => false,
        ]);
        $this->closeEverything();

        $this->expectExceptionMessage('All entries in the year must be posted');
        $this->service()->close($this->year);
    }

    public function test_an_already_closed_year_cannot_be_closed_again(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->closeEverything();
        $this->service()->close($this->year);

        $this->expectExceptionMessage('already closed');
        $this->service()->close($this->year->fresh());
    }

    public function test_a_year_with_nothing_posted_is_refused(): void
    {
        $this->closeEverything();

        $this->expectExceptionMessage('nothing to close');
        $this->service()->close($this->year);
    }

    public function test_reopening_reverses_the_closing_entry(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->postEntry($this->salaries, $this->cash, 60000);
        $this->closeEverything();

        $this->service()->close($this->year);
        $this->assertEqualsWithDelta(40000, (float) $this->profit->postedBalance(), 0.01);

        $this->service()->reopen($this->year->fresh());

        // Equity is restored and the P&L balances come back.
        $this->assertEqualsWithDelta(0, (float) $this->profit->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(100000, (float) $this->tuition->postedBalance(), 0.01);
        $this->assertFalse($this->year->fresh()->is_closed);
    }

    public function test_a_closing_entry_cannot_be_typed_by_hand(): void
    {
        $this->post(route('admin.journal-entries.store'), [
            'entry_date' => '2026-01-20', 'journal_type' => 'closing', 'description' => 'Typed',
            'lines' => [
                ['account_id' => $this->cash->id, 'debit' => 300000, 'credit' => 0],
                ['account_id' => $this->tuition->id, 'debit' => 0, 'credit' => 300000],
            ],
        ])->assertSessionHasErrors('journal_type');

        $this->assertSame(0, JournalEntry::where('journal_type', 'closing')->count());
    }

    public function test_reopening_and_the_result_take_the_real_closing_entry_not_a_typed_one(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->postEntry($this->salaries, $this->cash, 60000);
        $this->closeEverything();
        $real = $this->service()->close($this->year);

        // One typed as "closing" before the rule, newer than the real one.
        $typed = JournalEntry::create([
            'branch_id' => $this->branch->id, 'entry_number' => JournalEntry::generateEntryNumber('2026-12-31'),
            'entry_date' => '2026-12-31', 'fiscal_year_id' => $this->year->id, 'journal_type' => 'closing',
            'description' => 'Typed by hand', 'is_posted' => true, 'is_system_generated' => false,
        ]);
        $typed->lines()->create(['account_id' => $this->cash->id, 'line_number' => 1, 'debit' => 5000, 'credit' => 0]);
        $typed->lines()->create(['account_id' => $this->profit->id, 'line_number' => 2, 'debit' => 0, 'credit' => 5000]);

        $this->assertSame($real->id, $this->service()->closingEntry($this->year)->id);
        $this->assertEqualsWithDelta(40000, app(\App\Services\ResultAllocationService::class)->unallocated($this->year), 0.01, 'the real result, not the typed 5,000');

        $this->service()->reopen($this->year->fresh());

        $this->assertTrue($real->fresh()->is_reversed, 'the real closing entry is the one reversed');
        $this->assertFalse($typed->fresh()->is_reversed);
    }

    public function test_the_income_statement_opens_on_the_year_of_its_end_date(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->postEntry($this->salaries, $this->cash, 60000);
        $this->closeEverything();
        $this->service()->close($this->year);
        $next = FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2027',
            'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'is_active' => true, 'is_closed' => false]);

        // First day of the second year: last year's result is not this year's.
        $this->get(route('admin.accounting-reports.income-statement', ['end_date' => '2027-01-01']))
            ->assertOk()->assertViewHas('netResult', 0.0)->assertViewHas('from', '2027-01-01')->assertViewHas('choice', (string) $next->id);

        // Last year chosen, and all years, still show it.
        $this->get(route('admin.accounting-reports.income-statement', ['fiscal_year_id' => $this->year->id]))
            ->assertOk()->assertViewHas('netResult', 40000.0)->assertViewHas('to', '2026-12-31')
            // Each account opens its ledger for the same dates (review B5).
            ->assertSee(e(route('admin.accounting-reports.account-ledger', ['account_id' => $this->tuition->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])), false);
        $this->get(route('admin.accounting-reports.income-statement', ['fiscal_year_id' => 'all', 'end_date' => '2027-01-01']))
            ->assertOk()->assertViewHas('netResult', 40000.0)->assertViewHas('from', null);

        // The trial balance has the same chooser; its period is the year chosen.
        $this->get(route('admin.accounting-reports.trial-balance', ['end_date' => '2027-01-01']))
            ->assertOk()->assertSee('FY2027')->assertViewHas('totals', fn ($t) => $t['debit'] == 0);
        $this->get(route('admin.accounting-reports.statement-export', ['report' => 'income-statement', 'format' => 'csv', 'fiscal_year_id' => $this->year->id]))
            ->assertOk();
        // An end before the start is said, not shown as an empty statement.
        $this->get(route('admin.accounting-reports.income-statement', ['fiscal_year_id' => 'dates', 'start_date' => '2026-06-01', 'end_date' => '2026-01-01']))
            ->assertSessionHasErrors('end_date');
    }

    public function test_the_preview_screen_renders(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);

        $this->get(route('admin.fiscal-years.closing', $this->year))
            ->assertSuccessful()
            ->assertSee('Tuition Revenue', false);
    }

    public function test_closing_through_the_screen_reports_the_entry(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        $this->closeEverything();

        foreach (array_keys(\App\Services\YearEndChecklistService::MANUAL) as $item) {
            $this->post(route('admin.fiscal-years.closing.confirm', $this->year), ['item' => $item, 'confirmed' => 1]);
        }

        $this->post(route('admin.fiscal-years.close', $this->year), ['reviewed' => 1])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(1, JournalEntry::where('journal_type', 'closing')->count());
    }

    public function test_a_failed_close_reports_the_reason_rather_than_erroring(): void
    {
        $this->postEntry($this->cash, $this->tuition, 100000);
        // Periods left open on purpose.

        $this->post(route('admin.fiscal-years.close', $this->year), ['reviewed' => 1])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertFalse($this->year->fresh()->is_closed);
        $this->assertSame(0, JournalEntryLine::whereHas('journalEntry', fn ($q) => $q->where('journal_type', 'closing'))->count());
    }
}
