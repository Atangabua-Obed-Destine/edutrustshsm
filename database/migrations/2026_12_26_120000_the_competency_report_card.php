<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The report card of the Competency-Based Approach (CBA, APC in French):
 * what was assessed in a subject in a sequence is written on its marks sheet,
 * and a student's hours of absence, lateness and sanctions of the term on the
 * term's result.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marks_submissions', function (Blueprint $table) {
            $table->string('competence', 300)->nullable()->after('sequence_id');
        });
        Schema::table('term_results', function (Blueprint $table) {
            $table->json('discipline')->nullable()->after('conduct');
        });
    }

    public function down(): void
    {
        Schema::table('marks_submissions', fn (Blueprint $table) => $table->dropColumn('competence'));
        Schema::table('term_results', fn (Blueprint $table) => $table->dropColumn('discipline'));
    }
};
