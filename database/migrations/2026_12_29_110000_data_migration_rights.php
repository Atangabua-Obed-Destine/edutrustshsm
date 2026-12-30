<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Data migration steps (App\Http\Controllers\Admin\DataMigrationController):
 * seeing them, importing what the school kept on paper, and signing that the
 * figures agree. Administrators get all three. Kept in step with
 * RolesAndPermissionsSeeder.
 */
return new class extends Migration
{
    private const RIGHTS = [
        'data-migration.view' => 'See the data migration steps',
        'data-migration.import' => 'Import what the school kept on paper',
        'data-migration.sign-off' => 'Sign that the figures agree',
    ];

    public function up(): void
    {
        // A school being installed gets its rights from the seeder afterwards.
        if (! DB::table('permissions')->exists()) {
            return;
        }
        $roles = DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->pluck('id');
        foreach (self::RIGHTS as $name => $display) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'display_name' => $display, 'group_name' => 'Data Migration', 'created_at' => now(), 'updated_at' => now()]);
            $right = DB::table('permissions')->where('name', $name)->value('id');
            foreach ($roles as $role) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $right, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::RIGHTS))->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
