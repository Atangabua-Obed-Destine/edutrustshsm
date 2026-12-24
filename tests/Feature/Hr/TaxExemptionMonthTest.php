<?php

namespace Tests\Feature\Hr;

use App\Models\Branch;
use App\Models\Payroll;
use App\Models\StaffTaxExemption;
use App\Models\TaxSetting;
use App\Models\User;
use App\Services\PayrollCalculator;
use App\Services\TaxCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A tax exemption is judged on the payroll's month, not on the day the
 * payroll is prepared (paxhitestbed cc18923): an exemption is in force for a
 * month when it had not expired at that month's start, so one ending in the
 * middle of a month still covers it. The payslip and the tax report use the
 * same rule.
 */
class TaxExemptionMonthTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private TaxSetting $irpp;

    protected function setUp(): void
    {
        parent::setUp();
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $this->staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'staff_id' => 'STF001', 'email' => 'staff@example.test',
            'password' => 'password', 'role' => 'teacher', 'is_active' => true, 'basic_salary' => 200000, 'salary_type' => 1]);
        $this->irpp = TaxSetting::create(['branch_id' => $branch->id, 'tax_title' => 'IRPP', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee',
            'min_amount' => 0, 'max_amount' => 0, 'status' => true]);
        // Exempt from income tax until 15 October.
        StaffTaxExemption::create(['branch_id' => $branch->id, 'user_id' => $this->staff->id, 'tax_setting_id' => $this->irpp->id,
            'custom_percentage' => 0, 'reason' => 'Intern until mid-October', 'expires_at' => '2026-10-15']);
    }

    private function irppFor(string $month): float
    {
        // IRPP is the only tax set up, so the payslip's tax is IRPP.
        return (float) app(PayrollCalculator::class)->calculate($this->staff->fresh(), $month)['tax'];
    }

    public function test_the_exemption_is_judged_on_the_payroll_month_not_today(): void
    {
        // Prepared in December, long after the exemption ended.
        $this->travelTo(Carbon::parse('2026-12-20 10:00'));

        $this->assertEqualsWithDelta(0, $this->irppFor('2026-09'), 0.01, 'September: exempt, though prepared in December');
        $this->assertEqualsWithDelta(0, $this->irppFor('2026-10'), 0.01, 'October: the exemption ran into the month, so it covers it');
        $this->assertEqualsWithDelta(20000, $this->irppFor('2026-11'), 0.01, 'November: it had ended, so the tax is due');

        // Prepared ahead, while it was still running: November is still taxed.
        $this->travelTo(Carbon::parse('2026-10-01 10:00'));
        $this->assertEqualsWithDelta(20000, $this->irppFor('2026-11'), 0.01, 'November: taxed even when prepared before the exemption ended');
    }

    public function test_the_tax_report_uses_the_same_rule_as_the_payslip(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00'));
        $tax = app(TaxCalculationService::class);

        $this->assertEqualsWithDelta(0, $tax->calculate(200000, '2026-10-31', $this->staff)['employee_tax'], 0.01);
        $this->assertEqualsWithDelta(20000, $tax->calculate(200000, '2026-11-30', $this->staff)['employee_tax'], 0.01);
    }

    public function test_payslips_made_under_the_old_rule_are_listed_and_left_alone(): void
    {
        $make = fn (string $month, float $tax) => Payroll::create(['user_id' => $this->staff->id, 'basic_salary' => 200000, 'salary_type' => 1,
            'salary_month' => $month, 'gross_salary' => 200000, 'taxable_salary' => 200000, 'total_earning' => 200000, 'total_allowance' => 0,
            'total_deduction' => 0, 'tax' => $tax, 'employer_tax' => 0, 'net_salary' => 200000 - $tax, 'status' => 0]);

        $novemberExempted = $make('2026-11', 0);   // prepared early, kept the exemption that had ended by November
        $make('2026-10', 0);                       // right: October was covered
        $septemberTaxed = $make('2026-09', 20000); // prepared late, lost the exemption that covered September

        $this->artisan('payroll:expired-exemptions')
            ->expectsOutputToContain('2 payslip(s) differ')
            ->expectsOutputToContain('2026-11')
            ->expectsOutputToContain('2026-09')
            ->doesntExpectOutputToContain('2026-10')
            ->assertSuccessful();

        $this->assertEqualsWithDelta(0, (float) $novemberExempted->fresh()->tax, 0.01, 'reported, not changed');
        $this->assertEqualsWithDelta(20000, (float) $septemberTaxed->fresh()->tax, 0.01, 'reported, not changed');
    }
}
