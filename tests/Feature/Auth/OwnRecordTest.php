<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Payroll;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Nobody changes their own roles, their own salary or the rights of a role
 * they hold, except a super admin, so a school with one administrator does
 * not lock itself out (paxhitestbed 09ee472). A payslip is never approved by
 * the person it pays; paying one's own is allowed, since one bursar often runs
 * the whole payroll, and it is marked in the audit log.
 */
class OwnRecordTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
    }

    private function person(string $email, array $roles, string $primary, float $salary = 150000): User
    {
        $u = User::create(['first_name' => 'Pat', 'last_name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'password',
            'role' => $primary, 'is_active' => true, 'basic_salary' => $salary, 'salary_type' => 1, 'staff_id' => strtoupper(substr($email, 0, 4))]);
        $u->roles()->sync(Role::whereIn('name', $roles)->pluck('id'));
        $u->branches()->attach($this->branch->id, ['is_default' => true]);

        return $u->fresh();
    }

    private function staffPayload(User $u, array $over = []): array
    {
        return array_merge(['first_name' => $u->first_name, 'last_name' => $u->last_name, 'email' => $u->email, 'roles' => ['accountant'],
            'salary_type' => 1, 'basic_salary' => (float) $u->basic_salary], $over);
    }

    public function test_an_administrator_cannot_change_their_own_roles_but_a_super_admin_can(): void
    {
        $admin = $this->person('head@example.test', ['admin'], 'admin');
        $this->actingAs($admin)->put(route('admin.users.update', $admin), ['first_name' => 'Pat', 'last_name' => 'Head', 'email' => $admin->email,
            'roles' => Role::whereIn('name', ['admin', 'accountant'])->pluck('id')->all()])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'your own roles'));
        $this->assertSame(['admin'], $admin->fresh()->roles()->pluck('name')->all());

        // The name may still be corrected when the roles stay as they are.
        $this->actingAs($admin)->put(route('admin.users.update', $admin), ['first_name' => 'Patricia', 'last_name' => 'Head', 'email' => $admin->email,
            'roles' => Role::where('name', 'admin')->pluck('id')->all()])->assertSessionMissing('error');
        $this->assertSame('Patricia', $admin->fresh()->first_name);

        $super = $this->person('owner@example.test', ['super_admin'], 'super_admin');
        $this->actingAs($super)->put(route('admin.users.update', $super), ['first_name' => 'Pat', 'last_name' => 'Owner', 'email' => $super->email,
            'roles' => Role::whereIn('name', ['super_admin', 'accountant'])->pluck('id')->all()])->assertSessionMissing('error');
        $this->assertContains('accountant', $super->fresh()->roles()->pluck('name')->all());
    }

    public function test_nobody_raises_their_own_salary_but_may_edit_their_other_details(): void
    {
        $admin = $this->person('head@example.test', ['admin', 'accountant'], 'admin', 150000);

        $this->actingAs($admin)->put(route('admin.staff.update', $admin), $this->staffPayload($admin, ['basic_salary' => 300000]))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'your own roles or salary'));
        $this->assertEqualsWithDelta(150000, (float) $admin->fresh()->basic_salary, 0.01);

        $this->actingAs($admin)->put(route('admin.staff.update', $admin), $this->staffPayload($admin, ['phone' => '677112233']))->assertSessionMissing('error');
        $this->assertSame('677112233', $admin->fresh()->phone);

        // Someone else may change it.
        $other = $this->person('deputy@example.test', ['admin'], 'admin');
        $this->actingAs($other)->put(route('admin.staff.update', $admin), $this->staffPayload($admin, ['basic_salary' => 300000]))->assertSessionMissing('error');
        $this->assertEqualsWithDelta(300000, (float) $admin->fresh()->basic_salary, 0.01);
    }

    /** A role made for someone who manages rights, held by that person. */
    private function customRole(string $name, array $permissions): Role
    {
        $role = Role::create(['name' => $name, 'display_name' => ucfirst(str_replace('_', ' ', $name)), 'is_system' => false]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

        return $role;
    }

    public function test_nobody_changes_the_rights_of_a_role_they_hold(): void
    {
        $itRole = $this->customRole('it_officer', ['role-and-permission.view', 'role-and-permission.edit']);
        $admin = $this->person('head@example.test', ['admin', 'it_officer'], 'admin');
        $before = $itRole->permissions()->pluck('permissions.id')->all();
        $wider = array_merge($before, Permission::where('name', 'payroll.approve')->pluck('id')->all());

        $this->actingAs($admin)->put(route('admin.roles.update', $itRole), ['display_name' => $itRole->display_name, 'permissions' => $wider])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'a role you hold'));
        $this->assertEqualsCanonicalizing($before, $itRole->permissions()->pluck('permissions.id')->all());

        // A role they do not hold may be changed.
        $teacher = Role::where('name', 'teacher')->firstOrFail();
        $teacherPerms = $teacher->permissions()->pluck('permissions.id')->all();
        $this->actingAs($admin)->put(route('admin.roles.update', $teacher), ['display_name' => $teacher->display_name, 'permissions' => array_slice($teacherPerms, 1)])
            ->assertSessionMissing('error');
        $this->assertSame(count($teacherPerms) - 1, $teacher->permissions()->count());
    }

    public function test_a_payslip_is_never_approved_by_the_person_it_pays_and_paying_ones_own_is_marked(): void
    {
        // A bursar who also approves payslips: staff, so the bulk screen acts on them too.
        $this->customRole('payroll_officer', ['payroll.view', 'payroll.approve', 'payroll.pay']);
        $bursar = $this->person('bursar@example.test', ['accountant', 'payroll_officer'], 'accountant');
        $other = $this->person('head@example.test', ['admin'], 'admin');
        $own = Payroll::create(['user_id' => $bursar->id, 'basic_salary' => 150000, 'salary_type' => 1, 'salary_month' => '2026-11', 'gross_salary' => 150000,
            'taxable_salary' => 150000, 'total_earning' => 150000, 'total_allowance' => 0, 'total_deduction' => 0, 'tax' => 0, 'employer_tax' => 0, 'net_salary' => 150000, 'status' => 0]);

        $this->actingAs($bursar)->post(route('admin.payroll.approve', $own))->assertSessionHas('error', fn ($m) => str_contains($m, 'your own payslip'));
        $this->assertNull($own->fresh()->approved_by);
        $this->actingAs($bursar)->post(route('admin.payroll.bulk'), ['action' => 'approve', 'salary_month' => '2026-11', 'users' => [$bursar->id]])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => $r['done'] === [] && str_contains($r['skipped'][0], 'your own payslip'));

        $this->actingAs($other)->post(route('admin.payroll.approve', $own))->assertSessionHas('success');
        $this->assertSame($other->id, $own->fresh()->approved_by);

        // The books payroll posts to.
        \App\Models\FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY', 'start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString(), 'is_active' => true])->generatePeriods();
        foreach ([['447', 4, 'liability', 'credit'], ['571', 5, 'asset', 'debit'], ['661', 6, 'expense', 'debit'], ['664', 6, 'expense', 'debit']] as [$code, $class, $type, $normal]) {
            \App\Models\ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => 'Account '.$code, 'class_number' => $class,
                'account_type' => $type, 'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }
        $paid = $this->actingAs($bursar)->post(route('admin.payroll.pay', $own), ['payment_method' => 'Cash', 'pay_date' => now()->toDateString(), 'reviewed' => 1]);
        $this->assertNull(session('error'), 'pay refused: '.session('error'));
        $paid->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue($own->fresh()->isPaid(), 'paying one\'s own payslip is allowed');
        $this->assertTrue(AuditLog::where('action', 'paid_own_payslip')->where('model_id', $own->id)->where('user_id', $bursar->id)->exists());
    }

    private function withBank(User $u): array
    {
        return ['bank_accounts' => [['bank_name' => 'Afriland', 'account_name' => $u->full_name, 'account_number' => '0001', 'bank_branch' => 'Bamenda']], 'default_bank' => 0];
    }

    /** Nobody changes where their own pay is sent; every change of anyone's account is logged (review A5). */
    public function test_nobody_changes_their_own_bank_account_and_every_change_is_logged(): void
    {
        $admin = $this->person('head@example.test', ['admin', 'accountant'], 'admin');
        $other = $this->person('deputy@example.test', ['admin'], 'admin');
        $this->actingAs($other)->put(route('admin.staff.update', $admin), $this->staffPayload($admin, $this->withBank($admin)))->assertSessionMissing('error');
        $this->assertTrue(AuditLog::where('action', 'bank_accounts_changed')->where('model_id', $admin->id)->where('user_id', $other->id)->exists());
        $accountId = $admin->bankAccounts()->value('id');

        $redirect = $this->withBank($admin);
        $redirect['bank_accounts'][0]['account_number'] = '9999';
        $this->actingAs($admin)->put(route('admin.staff.update', $admin), $this->staffPayload($admin, $redirect))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'your own bank account'));
        $this->assertSame('0001', $admin->fresh()->bankAccounts()->value('account_number'));

        // Saving one's own record unchanged keeps the same account row (payslips point at it), and logs nothing.
        $logged = AuditLog::where('action', 'bank_accounts_changed')->count();
        $this->actingAs($admin)->put(route('admin.staff.update', $admin), $this->staffPayload($admin, $this->withBank($admin) + ['phone' => '677000111']))->assertSessionMissing('error');
        $this->assertSame($accountId, $admin->fresh()->bankAccounts()->value('id'));
        $this->assertSame($logged, AuditLog::where('action', 'bank_accounts_changed')->count());
    }

    /** Bulk pay sends the salary to the account marked default, not the newest one (review A6). */
    public function test_bulk_pay_uses_the_default_bank_account(): void
    {
        $this->customRole('payroll_officer', ['payroll.view', 'payroll.approve', 'payroll.pay']);
        $officer = $this->person('officer@example.test', ['accountant', 'payroll_officer'], 'accountant');
        $teacher = $this->person('teacher@example.test', ['teacher'], 'teacher');
        $default = \App\Models\StaffBankAccount::create(['user_id' => $teacher->id, 'bank_name' => 'Afriland', 'account_number' => 'DEFAULT', 'is_default' => true]);
        \App\Models\StaffBankAccount::create(['user_id' => $teacher->id, 'bank_name' => 'UBA', 'account_number' => 'NEWER', 'is_default' => false]);
        $payroll = Payroll::create(['user_id' => $teacher->id, 'basic_salary' => 150000, 'salary_type' => 1, 'salary_month' => '2026-11', 'gross_salary' => 150000,
            'taxable_salary' => 150000, 'total_earning' => 150000, 'total_allowance' => 0, 'total_deduction' => 0, 'tax' => 0, 'employer_tax' => 0, 'net_salary' => 150000, 'status' => 0]);
        \App\Models\FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY', 'start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString(), 'is_active' => true])->generatePeriods();
        foreach ([['447', 4, 'liability', 'credit'], ['571', 5, 'asset', 'debit'], ['661', 6, 'expense', 'debit'], ['664', 6, 'expense', 'debit']] as [$code, $class, $type, $normal]) {
            \App\Models\ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => 'Account '.$code, 'class_number' => $class,
                'account_type' => $type, 'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }

        $this->actingAs($officer)->post(route('admin.payroll.bulk'), ['action' => 'pay', 'salary_month' => '2026-11', 'users' => [$teacher->id],
            'payment_method' => 'Bank', 'pay_date' => now()->toDateString(), 'reviewed' => 1])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1);
        $this->assertSame($default->id, (int) $payroll->fresh()->bank_account_id);
    }
}
