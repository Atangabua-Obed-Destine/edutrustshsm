<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\Payroll;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\SchoolSetting;
use App\Models\TaxSetting;
use App\Models\User;
use App\Services\PaymentAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The same salaries entered as an expense and paid through payroll are
 * counted twice (paxhitestbed round 4, point 10). A school that does not use
 * payroll pays salaries as expenses, so neither side refuses on its own:
 * an expense is refused only once that month's payroll is paid, and both
 * directions otherwise need a tick. Other staff costs are never questioned,
 * and paying the tax withheld is not touched.
 */
class SalaryDoubleCountTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private array $a = [];
    private PaymentAccount $bank;
    private ExpenseCategory $salaries;
    private ExpenseCategory $bonuses;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-25 10:00'));
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();
        foreach ([['101', 'equity', 'credit'], ['447', 'liability', 'credit'], ['521', 'asset', 'debit'], ['661', 'expense', 'debit'], ['663', 'expense', 'debit']] as [$code, $type, $normal]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => 'Account '.$code,
                'class_number' => (int) $code[0], 'account_type' => $type, 'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }
        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Bank', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        app(PaymentAccountService::class)->credit($this->bank->fresh(), 2000000, ['transaction_date' => '2026-01-02', 'title' => 'Capital']);

        foreach (['Salaries' => '661', 'Staff bonuses' => '663'] as $title => $code) {
            $cat = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => $title, 'slug' => \Illuminate\Support\Str::slug($title), 'status' => true]);
            DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $cat->id,
                'debit_account_id' => $this->a[$code]->id, 'credit_account_id' => $this->a['521']->id, 'status' => 'active']);
            $title === 'Salaries' ? $this->salaries = $cat : $this->bonuses = $cat;
        }
        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'IRPP', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['447']->id]);

        $this->staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'staff_id' => 'ST01', 'email' => 'sam@example.test', 'password' => 'password',
            'role' => 'teacher', 'is_active' => true, 'basic_salary' => 100000, 'salary_type' => 1]);
        $this->staff->branches()->attach($this->branch->id, ['is_default' => true]);
    }

    private function expense(ExpenseCategory $category, string $date, array $extra = [])
    {
        return $this->post(route('admin.account.expense.store'), array_merge(['category_id' => $category->id, 'title' => $category->title.' '.$date,
            'amount' => 100000, 'date' => $date, 'payment_account_id' => $this->bank->id], $extra));
    }

    private function payroll(): Payroll
    {
        $this->post(route('admin.payroll.store', $this->staff), ['salary_month' => '2026-10'])->assertSessionHas('success');

        return Payroll::where('salary_month', '2026-10')->firstOrFail();
    }

    private function pay(Payroll $payroll, array $extra = [])
    {
        return $this->post(route('admin.payroll.pay', $payroll), array_merge(['payment_method' => 'Bank', 'payment_account_id' => $this->bank->id,
            'pay_date' => '2026-10-31', 'reviewed' => 1], $extra));
    }

    public function test_a_salary_expense_needs_a_tick_and_payroll_then_needs_one_too(): void
    {
        $this->expense($this->salaries, '2026-10-28')->assertSessionHasErrors('salary_expense_checked');
        $this->assertSame(0, Expense::count(), 'nothing saved without the tick');
        $this->get(route('admin.account.expense.create'))->assertOk();

        $this->expense($this->salaries, '2026-10-28', ['salary_expense_checked' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, Expense::count());

        // The reverse: paying October's payroll names the expense and waits for a tick.
        $payroll = $this->payroll();
        $this->get(route('admin.payroll.generate', ['staff' => $this->staff, 'month' => 10, 'year' => 2026]))->assertOk()->assertSee('Salaries 2026-10-28');
        $this->pay($payroll)->assertSessionHas('error', fn ($m) => str_contains($m, 'Salaries 2026-10-28') && str_contains($m, 'count them twice'));
        $this->assertFalse($payroll->fresh()->isPaid());

        $this->pay($payroll, ['salary_expense_ok' => 1])->assertSessionHas('success');
        $this->assertTrue($payroll->fresh()->isPaid());
    }

    public function test_once_the_months_payroll_is_paid_a_salary_expense_is_refused_even_ticked(): void
    {
        $this->pay($this->payroll())->assertSessionHas('success');

        $this->expense($this->salaries, '2026-10-30', ['salary_expense_checked' => 1])->assertSessionHasErrors('category_id');
        $this->assertSame(0, Expense::count());

        // Another month is not refused: that is a question, not a double count.
        $this->expense($this->salaries, '2026-11-20', ['salary_expense_checked' => 1])->assertSessionHasNoErrors();
    }

    public function test_other_staff_costs_and_the_tax_paid_over_are_not_questioned(): void
    {
        $this->pay($this->payroll())->assertSessionHas('success');

        $this->expense($this->bonuses, '2026-10-30')->assertSessionHasNoErrors();
        $this->assertSame(1, Expense::count(), 'a bonus is a staff cost, not a salary');

        $this->post(route('admin.tax-remittances.store'), ['liability_account_id' => $this->a['447']->id, 'source_account_id' => $this->a['521']->id,
            'salary_month' => '2026-10', 'amount' => 10000, 'payment_date' => '2026-11-14', 'payment_account_id' => $this->bank->id, 'reviewed' => 1])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
    }

    /** Salaries typed early the next month: last month's paid payroll is named in the question (review A1). */
    public function test_a_salary_expense_typed_after_last_months_paid_payroll_names_it(): void
    {
        $this->pay($this->payroll())->assertSessionHas('success');   // October paid on 31 October

        $this->expense($this->salaries, '2026-11-05')->assertSessionHasErrors('salary_expense_checked');
        $this->assertStringContainsString('October 2026\'s payroll was paid on 31/10/2026 (1 payslips): is this the same money?', session('errors')->first('salary_expense_checked'));
        $this->expense($this->salaries, '2026-11-05', ['salary_expense_checked' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, Expense::count(), 'a tick, not a refusal');
    }

    /** Correcting a note or adding a receipt to an old salary expense is not questioned again (review A2). */
    public function test_editing_an_old_salary_expense_without_moving_it_is_not_questioned(): void
    {
        $this->expense($this->salaries, '2026-10-28', ['salary_expense_checked' => 1])->assertSessionHasNoErrors();
        $this->pay($this->payroll(), ['salary_expense_ok' => 1])->assertSessionHas('success');
        $expense = Expense::firstOrFail();

        $same = ['category_id' => $this->salaries->id, 'title' => $expense->title, 'amount' => 100000, 'date' => '2026-10-28',
            'payment_account_id' => $this->bank->id, 'note' => 'Receipt filed in the October box'];
        $this->put(route('admin.account.expense.update', $expense), $same)->assertSessionHasNoErrors();
        $this->assertSame('Receipt filed in the October box', $expense->fresh()->note);

        // Moving it (a different amount) is questioned: October's payroll is paid.
        $this->put(route('admin.account.expense.update', $expense), array_merge($same, ['amount' => 120000, 'salary_expense_checked' => 1]))
            ->assertSessionHasErrors('category_id');
    }
}
