<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money put into or taken out of a cash box or bank by hand says what it is
 * for, and reaches the ledger account that goes with it (the school owner's
 * decision, 24 December 2026). It moved the cash book alone until now, and
 * the cash book and the ledger then disagreed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_account_transactions', function (Blueprint $table) {
            $table->string('reason', 30)->nullable()->after('reference_id');
            // The other side of the entry: where the money came from, or went.
            $table->foreignId('chart_of_account_id')->nullable()->after('reason')->constrained('chart_of_accounts')->nullOnDelete();
        });

        $this->addAccounts();
    }

    /** The owner's account and the loans: where most money that is not income comes from. */
    private function addAccounts(): void
    {
        if (! DB::table('chart_of_accounts')->exists()) {
            return;   // a new school gets its chart from the seeder
        }
        $branchId = DB::table('chart_of_accounts')->whereNotNull('branch_id')->value('branch_id');

        // [code, EN, FR, type, category, parent heading]
        $rows = [
            ['10', 'Capital & Reserves', 'Capital et Réserves', 'equity', 'heading', null],
            ['104', "Owner's Account", "Compte de l'exploitant", 'equity', 'detail', '10'],
            ['16', 'Loans and Similar Debts', 'Emprunts et dettes assimilées', 'liability', 'heading', null],
            ['162', 'Loans from Banks', 'Emprunts et dettes auprès des établissements de crédit', 'liability', 'detail', '16'],
            ['168', 'Other Loans and Debts', 'Autres emprunts et dettes', 'liability', 'detail', '16'],
        ];

        foreach ($rows as [$code, $en, $fr, $type, $category, $parent]) {
            // Also when it was deleted: the school decided it does not want it.
            if (DB::table('chart_of_accounts')->where('account_code', $code)->exists()) {
                continue;
            }
            DB::table('chart_of_accounts')->insert([
                'branch_id' => $branchId, 'account_code' => $code, 'account_name' => $en, 'account_name_fr' => $fr,
                'class_number' => 1, 'account_type' => $type, 'account_category' => $category,
                'normal_balance' => 'credit', 'is_system' => true, 'is_active' => true,
                'parent_id' => $parent ? DB::table('chart_of_accounts')->where('account_code', $parent)->value('id') : null,
                'opening_balance' => 0, 'current_balance' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('payment_account_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('chart_of_account_id');
            $table->dropColumn('reason');
        });
    }
};
