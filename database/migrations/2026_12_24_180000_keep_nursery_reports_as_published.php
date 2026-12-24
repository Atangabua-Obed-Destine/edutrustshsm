<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * paxhitestbed round 4.
 *
 * A13: a nursery report was drawn from the list of competences as it is
 * today, so rewording the list for next year reworded last year's reports.
 * The report is now kept as the parents were given it.
 *
 * A11: a sheet's highest and lowest mark, to two decimals like the marks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('term_results', fn (Blueprint $table) => $table->json('published_card')->nullable());
        Schema::table('marks_submissions', function (Blueprint $table) {
            $table->decimal('highest_mark', 5, 2)->nullable()->change();
            $table->decimal('lowest_mark', 5, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('term_results', fn (Blueprint $table) => $table->dropColumn('published_card'));
        Schema::table('marks_submissions', function (Blueprint $table) {
            $table->decimal('highest_mark', 4, 1)->nullable()->change();
            $table->decimal('lowest_mark', 4, 1)->nullable()->change();
        });
    }
};
