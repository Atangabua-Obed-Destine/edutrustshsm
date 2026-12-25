<?php

namespace Tests\Feature\Auth;

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Nobody hands out more than they hold (paxhitestbed round 4, U2): only a
 * super admin touches a super admin's account or gives the Super Admin role,
 * and nobody gives a role, or puts on one, rights they do not hold.
 */
class PrivilegeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $owner;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->owner = $this->person('owner@example.test', ['super_admin'], 'super_admin');
        $this->admin = $this->person('head@example.test', ['admin'], 'admin');
    }

    private function person(string $email, array $roles, string $primary): User
    {
        $u = User::create(['first_name' => 'Pat', 'last_name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'password',
            'role' => User::primaryRoleFor([$primary]), 'is_active' => true, 'basic_salary' => 100000, 'salary_type' => 1]);
        $u->roles()->sync(Role::whereIn('name', $roles)->pluck('id'));
        $u->branches()->attach($this->branch->id, ['is_default' => true]);

        return $u->fresh();
    }

    private function roleIds(array $names): array
    {
        return Role::whereIn('name', $names)->pluck('id')->all();
    }

    public function test_an_admin_cannot_change_the_super_admins_account(): void
    {
        $this->actingAs($this->admin)->put(route('admin.users.update', $this->owner), ['first_name' => 'Pat', 'last_name' => 'Owner',
            'email' => 'taken@example.test', 'roles' => $this->roleIds(['super_admin']), 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'super admin'));
        $this->assertSame('owner@example.test', $this->owner->fresh()->email);
        $this->assertTrue(Hash::check('password', $this->owner->fresh()->password));

        $this->actingAs($this->admin)->put(route('admin.staff.update', $this->owner), ['first_name' => 'Pat', 'last_name' => 'Owner', 'email' => $this->owner->email,
            'roles' => ['staff'], 'salary_type' => 1, 'basic_salary' => 100000, 'password' => 'new-password-2'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'super admin'));
        $this->assertTrue(Hash::check('password', $this->owner->fresh()->password));

        $this->actingAs($this->admin)->patch(route('admin.users.toggle-active', $this->owner))->assertSessionHas('error');
        $this->assertTrue((bool) $this->owner->fresh()->is_active);
    }

    public function test_an_admin_cannot_make_anyone_a_super_admin(): void
    {
        $this->actingAs($this->admin)->post(route('admin.users.store'), ['first_name' => 'New', 'last_name' => 'Boss', 'email' => 'boss@example.test',
            'roles' => $this->roleIds(['super_admin']), 'password' => 'password-123', 'password_confirmation' => 'password-123'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Super Admin role'));
        $this->assertNull(User::where('email', 'boss@example.test')->first());

        $clerk = $this->person('clerk@example.test', ['receptionist'], 'receptionist');
        $this->actingAs($this->admin)->put(route('admin.users.update', $clerk), ['first_name' => 'Pat', 'last_name' => 'Clerk', 'email' => $clerk->email,
            'roles' => $this->roleIds(['receptionist', 'super_admin'])])->assertSessionHas('error');
        $this->assertNotContains('super_admin', $clerk->fresh()->roles()->pluck('name')->all());

        // An ordinary role is fine.
        $this->actingAs($this->admin)->put(route('admin.users.update', $clerk), ['first_name' => 'Pat', 'last_name' => 'Clerk', 'email' => $clerk->email,
            'roles' => $this->roleIds(['receptionist', 'accountant'])])->assertSessionMissing('error');
        $this->assertContains('accountant', $clerk->fresh()->roles()->pluck('name')->all());
    }

    public function test_nobody_gives_or_builds_a_role_with_rights_they_lack(): void
    {
        // A role that manages rights: the admin does not hold role-and-permission.*.
        $keys = Role::create(['name' => 'it_officer', 'display_name' => 'IT officer', 'is_system' => false]);
        $keys->permissions()->sync(Permission::whereIn('name', ['role-and-permission.view', 'role-and-permission.edit', 'role-and-permission.create'])->pluck('id'));
        $clerk = $this->person('clerk@example.test', ['receptionist'], 'receptionist');

        $this->actingAs($this->admin)->put(route('admin.users.update', $clerk), ['first_name' => 'Pat', 'last_name' => 'Clerk', 'email' => $clerk->email,
            'roles' => $this->roleIds(['receptionist', 'it_officer'])])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'rights you do not hold') && str_contains($m, 'role-and-permission'));
        $this->assertNotContains('it_officer', $clerk->fresh()->roles()->pluck('name')->all());

        // Someone who manages roles but cannot approve payslips cannot build a role that does.
        $officer = $this->person('it@example.test', ['it_officer', 'receptionist'], 'receptionist');
        $this->actingAs($officer)->post(route('admin.roles.store'), ['display_name' => 'Payroll boss',
            'permissions' => Permission::whereIn('name', ['payroll.view', 'payroll.approve'])->pluck('id')->all()])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'payroll.approve'));
        $this->assertNull(Role::where('name', 'payroll_boss')->first());

        $teacher = Role::where('name', 'teacher')->firstOrFail();
        $before = $teacher->permissions()->count();
        $this->actingAs($officer)->put(route('admin.roles.update', $teacher), ['display_name' => $teacher->display_name,
            'permissions' => $teacher->permissions()->pluck('permissions.id')->push(Permission::where('name', 'payroll.approve')->value('id'))->all()])
            ->assertSessionHas('error');
        $this->assertSame($before, $teacher->permissions()->count());
    }

    public function test_the_super_admin_is_never_refused(): void
    {
        $this->actingAs($this->owner)->post(route('admin.users.store'), ['first_name' => 'Second', 'last_name' => 'Owner', 'email' => 'second@example.test',
            'roles' => $this->roleIds(['super_admin']), 'password' => 'password-123', 'password_confirmation' => 'password-123'])->assertSessionMissing('error');
        $this->assertSame('super_admin', User::where('email', 'second@example.test')->value('role'));
    }
}
