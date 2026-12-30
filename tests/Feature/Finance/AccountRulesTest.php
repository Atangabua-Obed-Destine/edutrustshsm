<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\LedgerHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Accounting review A6 and A7: an account that holds money could change its
 * class and side, or be switched off; mappings took any account.
 */
class AccountRulesTest extends TestCase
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

        $year = FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true, 'is_closed' => false]);
        AccountingPeriod::create(['branch_id' => $this->branch->id, 'fiscal_year_id' => $year->id, 'name' => 'January', 'period_number' => 1,
            'start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'is_closed' => false]);
    }

    private function account(string $code, int $class, string $type, string $normal): ChartOfAccount
    {
        return ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => 'Account '.$code,
            'class_number' => $class, 'account_type' => $type, 'account_category' => 'detail', 'normal_balance' => $normal, 'is_active' => true]);
    }

    private function form(ChartOfAccount $a, array $change = []): array
    {
        return $change + ['account_code' => $a->account_code, 'account_name' => $a->account_name, 'class_number' => $a->class_number,
            'account_type' => $a->account_type, 'account_category' => $a->account_category, 'normal_balance' => $a->normal_balance];
    }

    public function test_an_account_with_entries_keeps_its_code_class_type_and_side(): void
    {
        $expense = $this->account('6058', 6, 'expense', 'debit');
        $bank = $this->account('521', 5, 'asset', 'debit');
        $entry = JournalEntry::create(['branch_id' => $this->branch->id, 'entry_number' => JournalEntry::generateEntryNumber('2026-01-10'),
            'entry_date' => '2026-01-10', 'fiscal_year_id' => FiscalYear::value('id'), 'journal_type' => 'general', 'description' => 'Chalk']);
        $entry->lines()->create(['account_id' => $expense->id, 'line_number' => 1, 'debit' => 7000, 'credit' => 0]);
        $entry->lines()->create(['account_id' => $bank->id, 'line_number' => 2, 'debit' => 0, 'credit' => 7000]);
        $entry->post();

        foreach ([
            ['account_code' => '2458', 'class_number' => 2, 'account_type' => 'asset'],
            ['account_type' => 'revenue', 'normal_balance' => 'credit'],
            ['account_category' => 'heading'],
        ] as $change) {
            $this->put(route('admin.chart-of-accounts.update', $expense), $this->form($expense, $change))
                ->assertSessionHas('error', fn ($m) => str_contains($m, 'already has entries'));
        }
        $this->assertSame('6058', $expense->fresh()->account_code);
        $this->assertSame('detail', $expense->fresh()->account_category);

        // The name stays free.
        $this->put(route('admin.chart-of-accounts.update', $expense), $this->form($expense, ['account_name' => 'Chalk and paper']))
            ->assertSessionHas('success');
        $this->assertSame('Chalk and paper', $expense->fresh()->account_name);

        // Not switched off while it holds money.
        $this->post(route('admin.chart-of-accounts.toggle-status', $expense))->assertSessionHas('error', fn ($m) => str_contains($m, 'still holds'));
        $this->assertTrue($expense->fresh()->is_active);
    }

    public function test_an_account_used_elsewhere_is_not_switched_off(): void
    {
        $bank = $this->account('5211', 5, 'asset', 'debit');
        $income = $this->account('7071', 7, 'revenue', 'credit');
        DefaultAccountMapping::create(['mapping_type' => 'income', 'category_id' => 1, 'debit_account_id' => $bank->id, 'credit_account_id' => $income->id, 'status' => 'active']);

        $this->post(route('admin.chart-of-accounts.toggle-status', $income))->assertSessionHas('error', fn ($m) => str_contains($m, 'account mappings'));
        $this->assertTrue($income->fresh()->is_active);

        $spare = $this->account('7072', 7, 'revenue', 'credit');
        $this->post(route('admin.chart-of-accounts.toggle-status', $spare))->assertSessionHas('success');
        $this->assertFalse($spare->fresh()->is_active);
    }

    public function test_a_new_accounts_class_and_type_must_fit_its_code(): void
    {
        $new = fn (array $a) => $this->post(route('admin.chart-of-accounts.store'), $a + ['account_name' => 'New', 'account_category' => 'detail']);

        $new(['account_code' => '7999', 'class_number' => 6, 'account_type' => 'revenue', 'normal_balance' => 'credit'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'belongs to class 7'));
        $new(['account_code' => '7999', 'class_number' => 7, 'account_type' => 'expense', 'normal_balance' => 'credit'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'class 7 is'));
        $this->assertSame(0, ChartOfAccount::where('account_code', '7999')->count());

        // A contra account keeps its class's type with the other side.
        $new(['account_code' => '2845', 'class_number' => 2, 'account_type' => 'asset', 'normal_balance' => 'credit'])->assertSessionHas('success');
        $new(['account_code' => '7999', 'class_number' => 7, 'account_type' => 'revenue', 'normal_balance' => 'credit'])->assertSessionHas('success');
    }

    public function test_mappings_must_point_at_the_right_kind_of_account(): void
    {
        $bank = $this->account('521', 5, 'asset', 'debit');
        $suppliers = $this->account('401', 4, 'liability', 'credit');
        $tuition = $this->account('7061', 7, 'revenue', 'credit');
        $rent = $this->account('6222', 6, 'expense', 'debit');
        // Real categories: a category that does not exist is refused first.
        $categories = [
            'income' => \App\Models\IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true])->id,
            'expense' => \App\Models\ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Rent', 'slug' => 'rent', 'status' => true])->id,
        ];
        $save = fn (string $type, $debit, $credit) => $this->post(route('admin.account-mappings.save'),
            ['mapping_type' => $type, 'category_id' => $categories[$type], 'debit_account_id' => $debit->id, 'credit_account_id' => $credit->id]);

        $save('income', $bank, $suppliers)->assertSessionHas('error', fn ($m) => str_contains($m, 'cannot receive this money'));
        $save('expense', $tuition, $bank)->assertSessionHas('error', fn ($m) => str_contains($m, 'cannot carry this cost'));
        $this->assertSame(0, DefaultAccountMapping::count());

        $save('income', $bank, $tuition)->assertSessionHas('success');
        $save('expense', $rent, $bank)->assertSessionHas('success');

        // One saved before the rule shows on Ledger Health.
        DefaultAccountMapping::create(['mapping_type' => 'fee_payment', 'category_id' => 9, 'debit_account_id' => $bank->id, 'credit_account_id' => $suppliers->id, 'status' => 'active']);
        $check = collect(app(LedgerHealth::class)->checks())->firstWhere('key', 'mapping_sense');
        $this->assertSame(1, $check['count']);
    }
}
