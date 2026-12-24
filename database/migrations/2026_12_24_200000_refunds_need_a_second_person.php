<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money handed back to a family: the accountant asks and pays, the admin
 * approves. The accountant role held all three rights, so one person could
 * give the school's money away alone (round 4, M12). Users given the right
 * directly, or through another role, keep it; asking and approving the same
 * refund is refused to anyone who is not an administrator.
 */
return new class extends Migration
{
    private const VERB = 'student-credit.approve-refund';

    public function up(): void
    {
        $permission = DB::table('permissions')->where('name', self::VERB)->value('id');
        if (! $permission) {
            return;
        }
        if ($admin = DB::table('roles')->where('name', 'admin')->value('id')) {
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => $admin, 'permission_id' => $permission, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('role_permission')->where('permission_id', $permission)
            ->whereIn('role_id', DB::table('roles')->where('name', 'accountant')->select('id'))->delete();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('name', self::VERB)->value('id');
        $accountant = DB::table('roles')->where('name', 'accountant')->value('id');
        if ($permission && $accountant) {
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => $accountant, 'permission_id' => $permission, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
