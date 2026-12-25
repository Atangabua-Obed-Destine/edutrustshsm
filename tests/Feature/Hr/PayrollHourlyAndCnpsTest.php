<?php

namespace Tests\Feature\Hr;

use App\Models\Branch;
use App\Models\Payroll;
use App\Models\TaxSetting;
use App\Models\User;
use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Staff paid by the hour get no payslip while no hours are entered for the
 * month, rather than their hourly rate as a month's salary (paxhitestbed
 * round 4, point 6; the hours themselves are in PayrollHoursTest);
 * and CNPS is withheld when there is no income tax (paxhitestbed 3038642,
 * point 8: there, switching income tax off silently dropped CNPS too).
 */
class PayrollHourlyAndCnpsTest extends TestCase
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
    }

    private function staff(string $id, int $type, float $salary): User
    {
        $u = User::create(['first_name' => 'Staff', 'last_name' => $id, 'staff_id' => $id, 'email' => strtolower($id).'@example.test',
            'password' => 'password', 'role' => 'teacher', 'is_active' => true, 'basic_salary' => $salary, 'salary_type' => $type]);
        $u->branches()->attach($this->branch->id, ['is_default' => true]);

        return $u;
    }

    public function test_an_hourly_member_of_staff_is_refused_not_paid_a_month_of_their_rate(): void
    {
        $hourly = $this->staff('PT01', 2, 2500); // 2,500 an hour

        $this->post(route('admin.payroll.store', $hourly), ['salary_month' => '2026-11'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'No hours have been entered'));
        $this->assertSame(0, Payroll::count(), 'no payslip of 2,500 for the month');
    }

    public function test_bulk_generation_skips_and_names_hourly_staff_and_does_the_rest(): void
    {
        $monthly = $this->staff('FT01', 1, 150000);
        $hourly = $this->staff('PT01', 2, 2500);

        $this->post(route('admin.payroll.bulk'), ['action' => 'generate', 'salary_month' => '2026-11', 'users' => [$monthly->id, $hourly->id]])
            ->assertSessionHas('payroll_bulk_result', function ($r) {
                return count($r['done']) === 1 && str_contains($r['done'][0], 'FT01')
                    && count($r['skipped']) === 1 && str_contains($r['skipped'][0], 'PT01') && str_contains($r['skipped'][0], 'No hours have been entered');
            });
        $this->assertSame(1, Payroll::count());
        $this->assertSame($monthly->id, Payroll::first()->user_id);
    }

    public function test_cnps_is_withheld_when_there_is_no_income_tax(): void
    {
        // CNPS set up, income tax not (or switched off): CNPS must still be charged.
        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'CNPS', 'tax_type' => 1, 'percentage' => 4.2, 'employer_percentage' => 11.2,
            'paid_by' => 'both', 'min_amount' => 0, 'max_amount' => 0, 'status' => true]);
        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'IRPP', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee',
            'min_amount' => 0, 'max_amount' => 0, 'status' => false]);
        $staff = $this->staff('FT01', 1, 200000);

        $calc = app(PayrollCalculator::class)->calculate($staff, '2026-11');

        $this->assertEqualsWithDelta(8400, $calc['tax'], 0.01, 'CNPS 4.2% withheld from the staff member');
        $this->assertEqualsWithDelta(22400, $calc['employer_tax'], 0.01, 'the school\'s 11.2% share');
        $this->assertSame(['CNPS'], array_column($calc['tax_lines'], 'title'), 'income tax off, CNPS itemised');
        $this->assertEqualsWithDelta(191600, $calc['net_salary'], 0.01);
    }
}
