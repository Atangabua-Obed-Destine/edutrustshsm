<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A report card printed the maximum and the pass mark of the settings of the
 * day it was opened: changed from 20 to 100, a card given out as 17/20 and
 * passed read 17/100 and failed. Each result now keeps those it was
 * calculated with, and each subject the remark it was given.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('term_results', function (Blueprint $table) {
            $table->decimal('max_mark', 5, 1)->nullable();
            $table->decimal('pass_mark', 5, 1)->nullable();
        });
        Schema::table('subject_term_results', fn (Blueprint $table) => $table->string('remark', 100)->nullable());

        foreach (DB::table('school_settings')->get(['branch_id', 'max_mark', 'pass_mark']) as $school) {
            DB::table('term_results')->where('branch_id', $school->branch_id)->update(['max_mark' => $school->max_mark ?: 20, 'pass_mark' => $school->pass_mark ?? 10]);
        }
        DB::table('term_results')->whereNull('max_mark')->update(['max_mark' => 20, 'pass_mark' => 10]);

        // The highest band whose first mark the average reaches.
        foreach (DB::table('grade_scales')->orderByDesc('min_mark')->get() as $band) {
            DB::table('subject_term_results')->where('branch_id', $band->branch_id)->whereNull('remark')
                ->where('term_average', '>=', $band->min_mark)->update(['remark' => $band->description]);
        }
    }

    public function down(): void
    {
        Schema::table('term_results', fn (Blueprint $table) => $table->dropColumn(['max_mark', 'pass_mark']));
        Schema::table('subject_term_results', fn (Blueprint $table) => $table->dropColumn('remark'));
    }
};
