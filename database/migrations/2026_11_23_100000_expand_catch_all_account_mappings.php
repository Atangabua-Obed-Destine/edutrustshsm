<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Income, expense and fee rules are now per category, with no catch-all
 * (2026-11-23). A school that relied on a catch-all rule would otherwise stop
 * posting the moment it upgrades. So each active catch-all is copied onto
 * every category of its kind that has no rule of its own, then switched off.
 * Postings come out exactly as before; from here on a NEW category must be
 * mapped before its money posts.
 */
return new class extends Migration
{
    private const KINDS = [
        'income' => 'income_categories',
        'expense' => 'expense_categories',
        'fee_payment' => 'fee_categories',
    ];

    public function up(): void
    {
        foreach (self::KINDS as $type => $table) {
            $catchAlls = DB::table('default_account_mappings')
                ->where('mapping_type', $type)->whereNull('category_id')->where('status', 'active')
                ->whereNotNull('debit_account_id')->whereNotNull('credit_account_id')->get();

            foreach ($catchAlls as $rule) {
                $mapped = DB::table('default_account_mappings')
                    ->where('mapping_type', $type)->whereNotNull('category_id')->pluck('category_id')->all();

                $categories = DB::table($table)->whereNotIn('id', $mapped)->pluck('id');

                foreach ($categories as $categoryId) {
                    DB::table('default_account_mappings')->insert([
                        'branch_id' => $rule->branch_id,
                        'mapping_type' => $type,
                        'category_id' => $categoryId,
                        'budget_line_id' => $rule->budget_line_id ?? null,
                        'debit_account_id' => $rule->debit_account_id,
                        'credit_account_id' => $rule->credit_account_id,
                        'status' => 'active',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                // Kept, not deleted: the budget sheet may still route by it.
                DB::table('default_account_mappings')->where('id', $rule->id)
                    ->update(['debit_account_id' => null, 'credit_account_id' => null, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // The copies are ordinary per-category rules; nothing to undo safely.
    }
};
