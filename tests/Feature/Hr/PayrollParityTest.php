<?php

namespace Tests\Feature\Hr;

use App\Mail\PayslipMail;
use App\Models\AllowanceType;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\DeductionType;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\Setting;
use App\Models\StaffBankAccount;
use App\Models\StaffLoan;
use App\Models\TaxSetting;
use App\Models\User;
use App\Services\PaymentAccountService;
use App\Services\PayrollCalculator;
use App\Services\StaffLoanService;
use App\Services\TaxRemittanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Payroll follows paxhitestbed (the school's choice, 2026-11-23): tax on
 * earnings plus taxable allowances before deductions, each tax credited to
 * the authority it is owed to, deductions owed to others posted, approval,
 * loans repaid through payroll, bulk runs, the bank file, emailed payslips.
 */
class PayrollParityTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private User $staff;
    private array $a = [];
    private PaymentAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->staff = User::create([
            'first_name' => 'Sam', 'last_name' => 'Staff', 'email' => 'sam@example.test', 'password' => 'password',
            'role' => 'teacher', 'is_active' => true, 'staff_id' => 'ST001', 'basic_salary' => 200000, 'salary_type' => 1,
        ]);
        StaffBankAccount::create(['user_id' => $this->staff->id, 'bank_name' => 'Afriland', 'account_name' => 'Sam Staff', 'account_number' => '0001234567']);

        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();

        foreach ([
            ['425', 4, 'debit', 'Staff advances'], ['428', 4, 'credit', 'Deductions owed'], ['431', 4, 'credit', 'CNPS'],
            ['447', 4, 'credit', 'State taxes'], ['521', 5, 'debit', 'Bank'], ['571', 5, 'debit', 'Cash'],
            ['661', 6, 'debit', 'Salaries'], ['664', 6, 'debit', 'Social charges'],
        ] as [$code, $class, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => $class === 6 ? 'expense' : ($normal === 'debit' ? 'asset' : 'liability'),
                'normal_balance' => $normal, 'is_active' => true]);
        }

        // Income tax 10% to the State; CNPS 4.2% each side to CNPS.
        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'IRPP', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee',
            'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['447']->id]);
        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'CNPS', 'tax_type' => 1, 'percentage' => 4.2, 'employer_percentage' => 4.2,
            'paid_by' => 'both', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['431']->id]);

        AllowanceType::create(['branch_id' => $this->branch->id, 'title' => 'Housing', 'is_taxable' => true, 'status' => true]);
        AllowanceType::create(['branch_id' => $this->branch->id, 'title' => 'Transport', 'is_taxable' => false, 'status' => true]);
        DeductionType::create(['branch_id' => $this->branch->id, 'title' => 'Union dues', 'liability_account_id' => $this->a['428']->id, 'status' => true]);
        DeductionType::create(['branch_id' => $this->branch->id, 'title' => 'Absence', 'status' => true]);

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'School bank', 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        app(PaymentAccountService::class)->credit($this->bank, 5000000, ['transaction_date' => '2026-01-01', 'title' => 'Float']);
    }

    private function generate(array $lines = []): Payroll
    {
        $this->post(route('admin.payroll.store', $this->staff), ['salary_month' => '2026-03'] + $lines)->assertSessionHas('success');

        return Payroll::where('user_id', $this->staff->id)->where('salary_month', '2026-03')->firstOrFail();
    }

    private function pay(Payroll $payroll)
    {
        return $this->post(route('admin.payroll.pay', $payroll), ['reviewed' => 1, 'payment_method' => 'Bank', 'payment_account_id' => $this->bank->id, 'pay_date' => '2026-03-31']);
    }

    private function settings(array $values): void
    {
        setting($values);
        Setting::forget();
        Setting::forget($this->branch->id);
    }

    // ── The calculation ────────────────────────────────────────────

    public function test_tax_is_on_earnings_and_taxable_allowances_before_deductions(): void
    {
        $calc = app(PayrollCalculator::class)->calculate($this->staff, '2026-03',
            [['title' => 'Housing', 'amount' => 50000], ['title' => 'Transport', 'amount' => 20000]],
            [['title' => 'Union dues', 'amount' => 5000], ['title' => 'Absence', 'amount' => 10000]]);

        $this->assertEquals(250000, $calc['taxable_salary'], 'transport is not taxed; no deduction lowers the base');
        $this->assertEquals(25000 + 10500, $calc['tax']);       // 10% + 4.2% of 250,000
        $this->assertEquals(10500, $calc['employer_tax']);
        $this->assertEquals(200000 + 70000 - 15000, $calc['gross_salary']);
        $this->assertEquals(255000 - 35500, $calc['net_salary']);
        $this->assertEquals($calc['net_salary'] + $calc['tax'] + $calc['employer_tax'], $calc['total_cost']);
    }

    public function test_part_months_are_prorated_when_the_school_asks(): void
    {
        $this->settings(['payroll.prorate_partial_months' => true]);
        $this->staff->update(['joining_date' => '2026-03-17']);   // 15 of 31 days

        $calc = app(PayrollCalculator::class)->calculate($this->staff->fresh(), '2026-03');

        $this->assertEquals(15.0, $calc['paid_days']);
        $this->assertEquals(31.0, $calc['period_days']);
        $this->assertEquals(round(200000 * 15 / 31, 2), $calc['total_earning']);
    }

    // ── The ledger entry ───────────────────────────────────────────

    public function test_paying_credits_each_authority_and_each_deduction_owed(): void
    {
        $payroll = $this->generate([
            'allowances' => [['title' => 'Housing', 'amount' => 50000]],
            'deductions' => [['title' => 'Union dues', 'amount' => 5000], ['title' => 'Absence', 'amount' => 10000]],
        ]);
        $this->assertCount(2, $payroll->taxLines);

        $this->pay($payroll)->assertSessionHas('success');

        $entry = JournalEntry::where('reference_type', 'payroll')->where('reference_id', $payroll->id)->firstOrFail();
        $this->assertTrue($entry->is_posted);
        $this->assertEqualsWithDelta((float) $entry->total_debit, (float) $entry->total_credit, 0.01);

        $this->assertEqualsWithDelta(25000, (float) $this->a['447']->postedBalance(), 0.01, 'income tax to the State');
        $this->assertEqualsWithDelta(10500 + 10500, (float) $this->a['431']->postedBalance(), 0.01, 'both CNPS shares to CNPS');
        $this->assertEqualsWithDelta(10500, (float) $this->a['664']->postedBalance(), 0.01, 'employer charges to 664');
        $this->assertEqualsWithDelta(5000, (float) $this->a['428']->postedBalance(), 0.01, 'union dues owed to the union');
        // Gross after the unposted absence, plus the union dues posted separately.
        $this->assertEqualsWithDelta(250000 - 15000 + 5000, (float) $this->a['661']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(-(float) $payroll->net_salary, (float) $this->a['521']->postedBalance(), 0.01, 'net pay leaves the linked bank');

        $health = collect(app(\App\Services\Accounting\LedgerHealth::class)->checks())->keyBy('key');
        $this->assertSame(0, $health['amount_drift']['count']);
    }

    public function test_remittances_list_only_taxes_not_advances_or_deductions(): void
    {
        $payroll = $this->generate(['deductions' => [['title' => 'Union dues', 'amount' => 5000]]]);
        $this->pay($payroll);

        $accounts = collect(app(TaxRemittanceService::class)->outstanding())->pluck('account_id')->unique()->sort()->values()->all();

        $this->assertEquals(collect([$this->a['431']->id, $this->a['447']->id])->sort()->values()->all(), $accounts);
    }

    // ── Approval ───────────────────────────────────────────────────

    public function test_approval_is_required_when_the_school_asks_and_cleared_by_resaving(): void
    {
        $this->settings(['payroll.require_approval' => true]);
        $payroll = $this->generate();

        $this->pay($payroll)->assertSessionHas('error');
        $this->assertFalse($payroll->fresh()->isPaid());

        $this->post(route('admin.payroll.approve', $payroll))->assertSessionHas('success');
        $this->assertTrue($payroll->fresh()->isApproved());

        $this->generate(['bonus' => 1000]);
        $this->assertFalse($payroll->fresh()->isApproved(), 'changed figures need a fresh approval');

        $this->post(route('admin.payroll.approve', $payroll));
        $this->pay($payroll)->assertSessionHas('success');
        $this->assertTrue($payroll->fresh()->isPaid());
    }

    // ── Loans ──────────────────────────────────────────────────────

    public function test_a_loan_is_given_repaid_through_payroll_and_restored_by_unpay(): void
    {
        $loan = app(StaffLoanService::class)->give($this->staff, [
            'kind' => 'loan', 'title' => 'School fees loan', 'amount' => 60000, 'instalment' => 25000,
            'start_month' => '2026-03', 'given_on' => '2026-02-15', 'payment_account_id' => $this->bank->id,
        ]);
        $this->assertEqualsWithDelta(60000, (float) $this->a['425']->postedBalance(), 0.01);
        $this->assertEquals(5000000 - 60000, (float) $this->bank->fresh()->current_balance);

        $this->get(route('admin.payroll.generate', ['staff' => $this->staff->id, 'month' => 3, 'year' => 2026]))
            ->assertOk()->assertSee('School fees loan');

        $payroll = $this->generate(['deductions' => [['title' => 'School fees loan', 'amount' => 25000, 'staff_loan_id' => $loan->id]]]);
        $this->pay($payroll)->assertSessionHas('success');

        $this->assertEquals(35000, $loan->fresh()->balance());
        $this->assertEqualsWithDelta(35000, (float) $this->a['425']->postedBalance(), 0.01);

        $this->post(route('admin.payroll.unpay', $payroll), ['reviewed' => 1])->assertSessionHas('success');
        $this->assertEquals(60000, $loan->fresh()->balance(), 'un-paying puts the instalment back');

        $this->post(route('admin.staff-loans.cancel', $loan), ['reviewed' => 1])->assertSessionHas('error');
    }

    public function test_an_instalment_cannot_take_more_than_is_owed(): void
    {
        $loan = app(StaffLoanService::class)->give($this->staff, [
            'kind' => 'advance', 'amount' => 20000, 'instalment' => 20000, 'start_month' => '2026-03', 'given_on' => '2026-02-15',
        ]);

        $this->post(route('admin.payroll.store', $this->staff), ['salary_month' => '2026-03',
            'deductions' => [['title' => 'x', 'amount' => 30000, 'staff_loan_id' => $loan->id]]])->assertSessionHas('error');
    }

    public function test_an_unused_loan_is_cancelled_and_its_money_returned(): void
    {
        $loan = app(StaffLoanService::class)->give($this->staff, [
            'kind' => 'loan', 'amount' => 40000, 'instalment' => 10000, 'start_month' => '2026-04', 'given_on' => '2026-03-01', 'payment_account_id' => $this->bank->id,
        ]);

        $this->post(route('admin.staff-loans.cancel', $loan), ['reviewed' => 1])->assertSessionHas('success');

        $this->assertSame(StaffLoan::STATUS_CANCELLED, $loan->fresh()->status);
        $this->assertEqualsWithDelta(0, (float) $this->a['425']->postedBalance(), 0.01);
        $this->assertEquals(5000000, (float) $this->bank->fresh()->current_balance);
        $this->get(route('admin.staff-loans.index'))->assertOk()->assertSee(__('Cancelled'));
    }

    // ── Bulk, bank file, email, self-service ───────────────────────

    public function test_bulk_generates_and_pays_reporting_who_was_skipped(): void
    {
        $other = User::create(['first_name' => 'No', 'last_name' => 'Salary', 'email' => 'no@example.test', 'password' => 'password',
            'role' => 'teacher', 'is_active' => true, 'staff_id' => 'ST002', 'basic_salary' => 0, 'salary_type' => 1]);

        $this->post(route('admin.payroll.bulk'), ['action' => 'generate', 'salary_month' => '2026-03', 'users' => [$this->staff->id, $other->id]])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1 && count($r['skipped']) === 1);

        $this->post(route('admin.payroll.bulk'), ['reviewed' => 1, 'action' => 'pay', 'salary_month' => '2026-03', 'users' => [$this->staff->id],
            'payment_method' => 'Bank', 'payment_account_id' => $this->bank->id, 'pay_date' => '2026-03-31'])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1);

        $this->assertTrue(Payroll::where('user_id', $this->staff->id)->firstOrFail()->isPaid());
    }

    public function test_the_bank_file_follows_the_school_layout(): void
    {
        $this->generate();
        $this->settings(['payroll.bank_file_columns' => ['account_number', 'amount', 'reference'], 'payroll.bank_file_delimiter' => ';']);

        $response = $this->get(route('admin.payroll.bank-file', ['salary_month' => '2026-03']))->assertOk();

        $lines = array_values(array_filter(explode("\n", trim($response->getContent()))));
        $this->assertSame('"Account number";Amount;Reference', $lines[0]);
        $this->assertStringStartsWith('0001234567;', $lines[1]);
        $this->assertStringContainsString('SALARY MAR 2026', $lines[1]);
    }

    public function test_a_paid_payslip_is_emailed(): void
    {
        Mail::fake();
        $payroll = $this->generate();
        $this->pay($payroll);

        $this->post(route('admin.payroll.email', $payroll))->assertSessionHas('success');

        Mail::assertSent(PayslipMail::class, fn ($m) => $m->hasTo('sam@example.test'));
        $this->assertNotNull($payroll->fresh()->payslip_emailed_at);
    }

    public function test_staff_see_only_their_own_paid_payslips(): void
    {
        $payroll = $this->generate();
        $this->pay($payroll);

        $this->actingAs($this->staff)->get(route('admin.my-payslips.index'))->assertNotFound();

        $this->settings(['payroll.staff_payslips_enabled' => true]);
        $this->actingAs($this->staff)->get(route('admin.my-payslips.index'))->assertOk()->assertSee(format_amount($payroll->net_salary));
        $this->actingAs($this->staff)->get(route('admin.my-payslips.pdf', $payroll))->assertOk();

        $other = User::create(['first_name' => 'Ot', 'last_name' => 'Her', 'email' => 'other@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);
        $this->actingAs($other)->get(route('admin.my-payslips.pdf', $payroll))->assertNotFound();
    }

    public function test_the_settings_screen_saves(): void
    {
        $this->get(route('admin.payroll-settings.index'))->assertOk();
        $this->put(route('admin.payroll-settings.update'), [
            'require_approval' => 1, 'carry_over_lines' => 1, 'prorate_partial_months' => 0, 'proration_basis' => 'working_days',
            'email_payslip_on_pay' => 0, 'staff_payslips_enabled' => 1, 'bank_file_columns' => ['name', 'amount'],
            'bank_file_delimiter' => 'tab', 'bank_file_header' => 1, 'bank_file_reference' => 'PAY {YEAR}', 'bank_file_decimals' => 0,
        ])->assertSessionHas('success');

        Setting::forget();
        $this->assertTrue((bool) setting('payroll.require_approval'));
        $this->assertSame(['name', 'amount'], setting('payroll.bank_file_columns'));
    }

    /** The screen offered 31 December on the 24th, and then refused it as a day to come. */
    public function test_the_pay_date_offered_can_be_used(): void
    {
        $offered = function (int $month) {
            $this->post(route('admin.payroll.store', $this->staff), ['salary_month' => sprintf('2026-%02d', $month)])->assertSessionHas('success');
            preg_match('/name="pay_date" value="([^"]+)"/', $this->get(route('admin.payroll.generate', ['staff' => $this->staff->id, 'month' => $month, 'year' => 2026]))->assertOk()->getContent(), $found);

            return $found[1] ?? null;
        };
        \Illuminate\Support\Carbon::setTestNow('2026-04-24 10:00:00');
        $this->assertSame('2026-04-24', $offered(4));
        $this->assertSame('2026-03-31', $offered(3));
        \App\Models\AccountingPeriod::whereDate('start_date', '2026-03-01')->update(['is_closed' => true]);
        $this->assertSame('2026-04-24', $offered(3));
        \Illuminate\Support\Carbon::setTestNow();
    }
}
