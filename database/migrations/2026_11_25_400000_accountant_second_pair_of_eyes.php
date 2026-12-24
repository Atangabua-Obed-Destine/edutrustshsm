<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The accountant enters; the admin approves (paxhitestbed parity, 2026-11-25).
 *
 * In paxhitestbed the Accountant role enters journal entries, supplier bills,
 * bank reconciliations and tax payments, but posting or reversing an entry,
 * approving or voiding a bill, completing a reconciliation, closing a month
 * or year and voiding a tax payment are the Admin's. Here the accountant held
 * all of them, so one person could create a debt and authorise it. This takes
 * those verbs off the accountant role and makes sure the admin has them.
 * Users given them directly, or through another role, keep them. Deleting a
 * draft entry stays with the accountant: drafts cannot be edited here, so
 * deleting and re-entering is how a wrong draft is put right (paxhitestbed's
 * accountant edits drafts instead).
 */
return new class extends Migration
{
    /** Kept in step with RolesAndPermissionsSeeder::SECOND_PAIR_OF_EYES. */
    private const VERBS = [
        'journal-entry.post', 'journal-entry.unpost', 'journal-entry.reverse',
        'supplier-bill.approve', 'supplier-bill.void',
        'bank-reconciliation.complete',
        'fiscal-year.close', 'fiscal-year.delete',
        'tax-remittance.void',
    ];

    public function up(): void
    {
        $accountant = DB::table('roles')->where('name', 'accountant')->value('id');
        $admin = DB::table('roles')->where('name', 'admin')->value('id');
        $ids = DB::table('permissions')->whereIn('name', self::VERBS)->pluck('id');

        if ($admin) {
            foreach ($ids as $id) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $admin, 'permission_id' => $id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        if ($accountant) {
            DB::table('role_permission')->where('role_id', $accountant)->whereIn('permission_id', $ids)->delete();
        }
    }

    public function down(): void
    {
        $accountant = DB::table('roles')->where('name', 'accountant')->value('id');
        if (! $accountant) {
            return;
        }
        foreach (DB::table('permissions')->whereIn('name', self::VERBS)->pluck('id') as $id) {
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => $accountant, 'permission_id' => $id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
