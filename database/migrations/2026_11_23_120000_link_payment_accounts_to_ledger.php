<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each cash box or bank account points at its account in the books (a class 5
 * detail account: 571 cash, 521 bank, 55x mobile money). Postings then land
 * in the account the money really went into, transfers between accounts get
 * recorded in the books, and the health check can compare each book with
 * its ledger account. Agreed with paxhitestbed, 2026-11-23.
 *
 * Nullable: an account left unlinked posts as before, through the mapping's
 * own cash account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->foreignId('chart_of_account_id')->nullable()->after('account_type_id')
                ->constrained('chart_of_accounts')->nullOnDelete();
            // From when the book and its ledger account move together. The
            // ledger account may hold years of history from before the link,
            // so the health check compares movements since this date only.
            $table->timestamp('ledger_linked_at')->nullable()->after('chart_of_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropColumn('ledger_linked_at');
            $table->dropConstrainedForeignId('chart_of_account_id');
        });
    }
};
