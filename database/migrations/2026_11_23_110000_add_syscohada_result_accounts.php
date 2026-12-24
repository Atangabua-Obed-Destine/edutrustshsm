<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SYSCOHADA result accounts (2026-11-23, the school's choice).
 *
 * The year-end closing now books the year's result to 13 (131 profit / 139
 * loss), and a separate allocation step the next year moves it to reserves
 * (11) and retained earnings carried forward (12). The seeded chart used 120
 * "Income summary" and 110 "Retained earnings" instead, which do not follow
 * the chart.
 *
 * Only ADDS what is missing. The old 110 and 120 are switched off when
 * nothing was ever posted to them, so nobody picks them by mistake; if they
 * carry history they stay active and untouched.
 */
return new class extends Migration
{
    /** [code, EN, FR, category, normal balance] */
    private const ACCOUNTS = [
        ['11', 'Reserves', 'Réserves', 'heading', 'credit'],
        ['111', 'Legal Reserve', 'Réserve légale', 'detail', 'credit'],
        ['118', 'Other Reserves', 'Autres réserves', 'detail', 'credit'],
        ['12', 'Retained Earnings Carried Forward', 'Report à nouveau', 'heading', 'credit'],
        ['121', 'Retained Earnings (credit)', 'Report à nouveau créditeur', 'detail', 'credit'],
        ['129', 'Accumulated Losses (debit)', 'Report à nouveau débiteur', 'detail', 'debit'],
        ['13', 'Net Result for the Year', 'Résultat net de l\'exercice', 'heading', 'credit'],
        ['131', 'Net Result: Profit', 'Résultat net : bénéfice', 'detail', 'credit'],
        ['139', 'Net Result: Loss', 'Résultat net : perte', 'detail', 'debit'],
    ];

    public function up(): void
    {
        // A school whose chart is not seeded yet gets these from the seeder.
        if (! DB::table('chart_of_accounts')->exists()) {
            return;
        }

        $branchId = DB::table('chart_of_accounts')->whereNotNull('branch_id')->value('branch_id');

        foreach (self::ACCOUNTS as [$code, $en, $fr, $category, $normal]) {
            if (DB::table('chart_of_accounts')->where('account_code', $code)->exists()) {
                continue;
            }
            DB::table('chart_of_accounts')->insert([
                'branch_id' => $branchId,
                'account_code' => $code,
                'account_name' => $en,
                'account_name_fr' => $fr,
                'class_number' => 1,
                'account_type' => 'equity',
                'account_category' => $category,
                'normal_balance' => $normal,
                'is_system' => true,
                'is_active' => true,
                'opening_balance' => 0,
                'current_balance' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Link the new detail accounts under their headings.
        foreach (self::ACCOUNTS as [$code]) {
            if (strlen($code) < 3) {
                continue;
            }
            $parent = DB::table('chart_of_accounts')->where('account_code', substr($code, 0, 2))->value('id');
            DB::table('chart_of_accounts')->where('account_code', $code)->whereNull('parent_id')->update(['parent_id' => $parent]);
        }

        foreach (['110', '120'] as $legacy) {
            $id = DB::table('chart_of_accounts')->where('account_code', $legacy)->value('id');
            if ($id && ! DB::table('journal_entry_lines')->where('account_id', $id)->exists()) {
                DB::table('chart_of_accounts')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // Accounts may carry postings by then; nothing is removed.
    }
};
