<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One precision for a mark, end to end (paxhitestbed round 4, R3/A11).
 *
 * The box took quarter marks (step 0.25) but the column kept one decimal:
 * 9.75 was stored as 9.8, the class average still used 9.75, and 9.8 then
 * failed the box's own step, so the browser refused every later save of the
 * whole sheet. Two decimals keep quarters exactly. Widening changes no value
 * already stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marks', fn (Blueprint $table) => $table->decimal('score', 5, 2)->nullable()->change());
        // The card's sequence columns carry the same marks.
        Schema::table('subject_term_results', function (Blueprint $table) {
            foreach (['sequence_1_score', 'sequence_2_score', 'sequence_3_score'] as $column) {
                $table->decimal($column, 5, 2)->nullable()->change();
            }
        });
        if (Schema::hasTable('mark_corrections')) {
            Schema::table('mark_corrections', function (Blueprint $table) {
                $table->decimal('old_score', 5, 2)->nullable()->change();
                $table->decimal('new_score', 5, 2)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        Schema::table('marks', fn (Blueprint $table) => $table->decimal('score', 4, 1)->nullable()->change());
        Schema::table('subject_term_results', function (Blueprint $table) {
            foreach (['sequence_1_score', 'sequence_2_score', 'sequence_3_score'] as $column) {
                $table->decimal($column, 4, 1)->nullable()->change();
            }
        });
        if (Schema::hasTable('mark_corrections')) {
            Schema::table('mark_corrections', function (Blueprint $table) {
                $table->decimal('old_score', 5, 1)->nullable()->change();
                $table->decimal('new_score', 5, 1)->nullable()->change();
            });
        }
    }
};
