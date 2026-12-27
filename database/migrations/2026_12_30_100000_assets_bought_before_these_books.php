<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An asset the school already had before it kept its books here.
 *
 * fixed_assets.depreciation_before: what was charged against it before, in
 * the old books or on paper. Only what is left is spread over the rest of
 * its life.
 *
 * depreciation_schedules.before_books: a period that falls before the first
 * fiscal year here. It counts in what has been depreciated, but it is never
 * posted: those years are not in these books. Adds only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->decimal('depreciation_before', 15, 2)->nullable()->after('declining_rate');
        });

        Schema::table('depreciation_schedules', function (Blueprint $table) {
            $table->boolean('before_books')->default(false)->after('is_posted');
        });
    }

    public function down(): void
    {
        Schema::table('depreciation_schedules', function (Blueprint $table) {
            $table->dropColumn('before_books');
        });

        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->dropColumn('depreciation_before');
        });
    }
};
