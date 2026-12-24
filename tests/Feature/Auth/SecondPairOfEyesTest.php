<?php

namespace Tests\Feature\Auth;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The accountant enters; the admin authorises (paxhitestbed parity,
 * 2026-11-25): posting or reversing an entry, approving or voiding a supplier
 * bill, completing a bank reconciliation, closing a month or year, voiding a
 * tax payment and approving a payslip are not the accountant's.
 */
class SecondPairOfEyesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_ONLY = [
        'payroll.approve', 'journal-entry.post', 'journal-entry.unpost', 'journal-entry.reverse',
        'supplier-bill.approve', 'supplier-bill.void', 'bank-reconciliation.complete',
        'fiscal-year.close', 'fiscal-year.delete', 'tax-remittance.void',
    ];

    private const ACCOUNTANT_KEEPS = [
        'journal-entry.create', 'journal-entry.delete', 'supplier-bill.create', 'supplier-bill.pay',
        'bank-reconciliation.create', 'fiscal-year.view', 'tax-remittance.create', 'payroll.generate', 'payroll.pay',
        'fixed-asset.depreciate', 'recurring-entry.process', 'fee-collection.collect',
    ];

    private function holder(string $role): User
    {
        $user = User::firstOrCreate(['email' => $role.'@example.test'], ['first_name' => 'Test', 'last_name' => ucfirst($role),
            'password' => 'password', 'role' => $role, 'is_active' => true]);
        $user->roles()->sync([Role::where('name', $role)->firstOrFail()->id]);

        return $user->fresh();
    }

    public function test_a_new_install_gives_the_authorising_verbs_to_the_admin_only(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->assertSame(self::ADMIN_ONLY, array_values(array_intersect(self::ADMIN_ONLY, RolesAndPermissionsSeeder::SECOND_PAIR_OF_EYES)));

        $accountant = $this->holder('accountant');
        $admin = $this->holder('admin');
        foreach (self::ADMIN_ONLY as $permission) {
            if (! Permission::where('name', $permission)->exists()) {
                continue; // added by a migration, not the seeder: covered below
            }
            $this->assertFalse($accountant->can($permission), "the accountant may not $permission");
            $this->assertTrue($admin->can($permission), "the admin may $permission");
        }
        foreach (self::ACCOUNTANT_KEEPS as $permission) {
            if (Permission::where('name', $permission)->exists()) {
                $this->assertTrue($accountant->can($permission), "the accountant keeps $permission");
            }
        }
    }

    public function test_the_migration_takes_them_off_an_existing_accountant_role(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $accountant = Role::where('name', 'accountant')->firstOrFail();
        $admin = Role::where('name', 'admin')->firstOrFail();

        // An install from before: every verb exists and the accountant holds them all.
        foreach (array_merge(self::ADMIN_ONLY, self::ACCOUNTANT_KEEPS) as $name) {
            [$group] = explode('.', $name);
            $permission = Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group_name' => ucfirst($group)]);
            DB::table('role_permission')->insertOrIgnore(['role_id' => $accountant->id, 'permission_id' => $permission->id]);
        }
        DB::table('role_permission')->where('role_id', $admin->id)
            ->whereIn('permission_id', Permission::where('name', 'supplier-bill.approve')->pluck('id'))->delete();

        $migration = require database_path('migrations/2026_11_25_400000_accountant_second_pair_of_eyes.php');
        $migration->up();

        $user = $this->holder('accountant');
        foreach (self::ADMIN_ONLY as $name) {
            if ($name === 'payroll.approve') {
                continue; // never the accountant's, not touched by the migration
            }
            $this->assertFalse($user->can($name), "the accountant no longer may $name");
            $this->assertTrue($this->holder('admin')->can($name), "the admin may $name");
        }
        foreach (self::ACCOUNTANT_KEEPS as $name) {
            $this->assertTrue($user->can($name), "the accountant keeps $name");
        }

        $migration->down();
        $this->assertTrue($this->holder('accountant')->can('supplier-bill.approve'), 'down() gives them back');
    }
}
