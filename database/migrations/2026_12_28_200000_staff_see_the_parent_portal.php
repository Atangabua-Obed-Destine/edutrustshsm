<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Staff may see the parent portal as one parent sees it (App\Support\StaffAsParent),
 * as paxhitestbed's "Login as student". Administrators get the right; a school
 * gives it to another role on the Roles screen if it wants to.
 * Kept in step with RolesAndPermissionsSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A school being installed gets its rights from the seeder afterwards.
        if (! DB::table('permissions')->where('name', 'parent-portal.view')->exists()) {
            return;
        }
        DB::table('permissions')->insertOrIgnore([
            'name' => 'parent-portal.impersonate', 'display_name' => 'See the portal as the parent', 'group_name' => 'Parent Portal',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $right = DB::table('permissions')->where('name', 'parent-portal.impersonate')->value('id');
        foreach (DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->pluck('id') as $role) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $right, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $right = DB::table('permissions')->where('name', 'parent-portal.impersonate')->value('id');
        if ($right) {
            DB::table('role_permission')->where('permission_id', $right)->delete();
            DB::table('permissions')->where('id', $right)->delete();
        }
    }
};
