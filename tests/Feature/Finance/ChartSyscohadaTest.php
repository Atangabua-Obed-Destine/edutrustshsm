<?php

namespace Tests\Feature\Finance;

use App\Console\Commands\ChartSyscohada;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\User;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\LedgerHealth;
use Database\Seeders\OhadaChartOfAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The chart moved to standard SYSCOHADA numbering (2026-11-25, as
 * paxhitestbed did): only numbers and names change, by id, so no posted line,
 * balance, mapping or link moves; a second run changes nothing; an account
 * renamed by hand stops the run; a fresh install gets the same chart.
 * Modelled on paxhitestbed's scripts/chart_syscohada_test.php.
 */
class ChartSyscohadaTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();
    }

    /** The chart as installed before the change: an existing account keeps the seeder on the old numbering. */
    private function oldChart(): void
    {
        ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => '10', 'account_name' => 'Capital & Reserves', 'account_name_fr' => 'Capital et Réserves',
            'class_number' => 1, 'account_type' => 'equity', 'account_category' => 'heading', 'normal_balance' => 'credit', 'is_active' => true]);
        $this->seed(OhadaChartOfAccountsSeeder::class);
        $this->assertTrue(ChartOfAccount::where('account_code', '701')->exists());
        $this->assertFalse(ChartOfAccount::where('account_code', '7061')->exists());
    }

    private function id(string $code): int
    {
        return (int) ChartOfAccount::where('account_code', $code)->value('id');
    }

    private function book(string $debit, string $credit, float $amount, string $date = '2026-03-10'): void
    {
        $entry = JournalEntry::create(['branch_id' => $this->branch->id, 'entry_number' => JournalEntry::generateEntryNumber($date), 'entry_date' => $date,
            'fiscal_year_id' => FiscalYear::forDate($date)?->id, 'accounting_period_id' => AccountingPeriod::forDate($date)?->id,
            'journal_type' => 'general', 'description' => 'Test']);
        $entry->lines()->create(['account_id' => $this->id($debit), 'line_number' => 1, 'debit' => $amount, 'credit' => 0]);
        $entry->lines()->create(['account_id' => $this->id($credit), 'line_number' => 2, 'debit' => 0, 'credit' => $amount]);
        $entry->post();
    }

    /** Net movement per account id, from the raw posted lines. */
    private function netById(): array
    {
        return DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->groupBy('l.account_id')
            ->selectRaw('l.account_id, SUM(l.debit) - SUM(l.credit) as n')->pluck('n', 'l.account_id')
            ->map(fn ($v) => round((float) $v, 2))->sortKeys()->all();
    }

    private function syscohada(bool $apply): array
    {
        $code = Artisan::call('accounts:syscohada', $apply ? ['--apply' => true] : []);

        return [$code, Artisan::output()];
    }

    public function test_renumbering_moves_codes_and_names_only(): void
    {
        $this->oldChart();
        $this->book('521', '101', 2000000, '2026-01-02');
        $this->book('531', '701', 300000);
        $this->book('521', '702', 50000);
        $this->book('425', '521', 40000);
        $this->book('622', '531', 25000);
        $this->book('215', '521', 400000);
        $this->book('681', '281', 80000);
        $this->book('661', '421', 150000);
        $this->book('421', '428', 5000);

        $tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true, 'is_mandatory' => true]);
        $mapping = DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $tuition->id,
            'debit_account_id' => $this->id('571'), 'credit_account_id' => $this->id('701'), 'status' => 'active']);
        $type = PaymentAccountType::firstOrCreate(['slug' => 'momo'], ['branch_id' => $this->branch->id, 'title' => 'Mobile money', 'status' => true]);
        $momo = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'MTN', 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->id('531'), 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        $tuitionId = $this->id('701');
        $advancesId = $this->id('425');
        $salariesOwedId = $this->id('421');
        $momoId = $this->id('531');

        $statements = app(FinancialStatements::class);
        $before = [
            'net' => $this->netById(),
            'is' => $statements->incomeStatement('2026-01-01', '2026-12-31'),
            'bs' => $statements->balanceSheet('2026-12-31'),
            'entries' => JournalEntry::count(),
            'health' => collect(app(LedgerHealth::class)->checks())->pluck('count', 'key')->all(),
        ];
        $this->assertSame('425', ChartSyscohada::current('425'), 'before: old numbering');

        // Preview writes nothing.
        [$code, $out] = $this->syscohada(false);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('19 accounts would be renumbered', $out);
        $this->assertTrue(ChartOfAccount::where('account_code', '701')->exists());

        [$code, $out] = $this->syscohada(true);
        $this->assertSame(0, $code, $out);

        // Same accounts, new numbers.
        $this->assertSame('7061', ChartOfAccount::find($tuitionId)->account_code);
        $this->assertSame('Frais de scolarité', ChartOfAccount::find($tuitionId)->account_name_fr);
        $this->assertSame('421', ChartOfAccount::find($advancesId)->account_code, 'staff advances on 421');
        $this->assertSame('422', ChartOfAccount::find($salariesOwedId)->account_code, 'salaries owed on 422');
        $this->assertSame('552', ChartOfAccount::find($momoId)->account_code);
        $this->assertSame('55', ChartOfAccount::find(ChartOfAccount::find($momoId)->parent_id)->account_code);
        $this->assertSame('706', ChartOfAccount::find(ChartOfAccount::find($tuitionId)->parent_id)->account_code);
        $this->assertSame('heading', ChartOfAccount::where('account_code', '706')->value('account_category'));
        $this->assertSame('Personnel, charges à payer', ChartOfAccount::where('account_code', '428')->value('account_name_fr'));
        $this->assertFalse(ChartOfAccount::where('account_code', 'like', 'TMP%')->exists());

        // Nothing posted, linked or mapped moved.
        $this->assertSame($before['net'], $this->netById(), 'every account id carries the same net movement');
        $this->assertSame($before['entries'], JournalEntry::count());
        $this->assertSame($tuitionId, (int) $mapping->fresh()->credit_account_id);
        $this->assertSame($momoId, (int) $momo->fresh()->chart_of_account_id);
        $is = $statements->incomeStatement('2026-01-01', '2026-12-31');
        $bs = $statements->balanceSheet('2026-12-31');
        foreach (['totalRevenue', 'totalExpense', 'netResult'] as $k) {
            $this->assertEqualsWithDelta($before['is'][$k], $is[$k], 0.001, $k);
        }
        foreach (['totalAssets', 'totalEquity', 'totalLiab'] as $k) {
            $this->assertEqualsWithDelta($before['bs'][$k], $bs[$k], 0.001, $k);
        }
        $this->assertTrue($bs['balanced']);
        $this->assertSame($before['health'], collect(app(LedgerHealth::class)->checks())->pluck('count', 'key')->all());

        // Code that looks accounts up by number follows the move.
        $this->assertSame('421', ChartSyscohada::current('425'));
        $this->assertSame($advancesId, (int) ChartOfAccount::where('account_code', ChartSyscohada::current('425'))->value('id'), 'advances are found on their new number');

        // A second run changes nothing.
        $snapshot = DB::table('chart_of_accounts')->orderBy('id')->get(['id', 'account_code', 'account_name', 'account_name_fr', 'parent_id'])->toArray();
        [$code, $out] = $this->syscohada(true);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('0 accounts renumbered', $out);
        $this->assertEquals($snapshot, DB::table('chart_of_accounts')->orderBy('id')->get(['id', 'account_code', 'account_name', 'account_name_fr', 'parent_id'])->toArray());
    }

    public function test_an_account_renamed_by_hand_stops_the_run_and_nothing_is_written(): void
    {
        $this->oldChart();
        ChartOfAccount::where('account_code', '622')->update(['account_name' => 'Rent', 'account_name_fr' => 'Loyers']);
        $snapshot = DB::table('chart_of_accounts')->orderBy('id')->get(['id', 'account_code', 'account_name'])->toArray();

        [$code, $out] = $this->syscohada(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('622', $out);
        $this->assertStringContainsString('Not applied', $out);
        $this->assertEquals($snapshot, DB::table('chart_of_accounts')->orderBy('id')->get(['id', 'account_code', 'account_name'])->toArray());
    }

    public function test_a_fresh_install_gets_the_standard_chart_and_it_is_already_done(): void
    {
        $this->seed(OhadaChartOfAccountsSeeder::class);

        foreach (['7061', '7062', '7068', '421', '422', '423', '428', '552', '6051', '6055', '231', '241', '244', '284'] as $code) {
            $this->assertTrue(ChartOfAccount::where('account_code', $code)->exists(), "$code is seeded");
        }
        foreach (['701', '702', '531', '622', '213', '215', '281'] as $code) {
            $this->assertFalse(ChartOfAccount::where('account_code', $code)->exists(), "$code is not seeded");
        }
        $this->assertSame('Personnel, avances et acomptes', ChartOfAccount::where('account_code', '421')->value('account_name_fr'));
        $parent = fn (string $code) => ChartOfAccount::find(ChartOfAccount::where('account_code', $code)->value('parent_id'))?->account_code;
        $this->assertSame('706', $parent('7061'));
        $this->assertSame('55', $parent('552'));
        $this->assertSame('605', $parent('6051'));
        $this->assertSame('42', $parent('421'));
        $this->assertSame('24', $parent('244'));
        $this->assertSame('421', ChartSyscohada::current('425'));

        // Seeding again adds nothing, and the command finds nothing to do.
        $count = ChartOfAccount::count();
        $this->seed(OhadaChartOfAccountsSeeder::class);
        $this->assertSame($count, ChartOfAccount::count());
        [$code, $out] = $this->syscohada(true);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('0 accounts renumbered', $out);
        $this->assertSame($count, ChartOfAccount::count());
    }

    public function test_reseeding_an_old_chart_never_adds_standard_twins(): void
    {
        $this->oldChart();
        $count = ChartOfAccount::count();
        $this->seed(OhadaChartOfAccountsSeeder::class);
        $this->assertSame($count, ChartOfAccount::count());
        $this->assertFalse(ChartOfAccount::where('account_code', '7061')->exists());
    }
}
