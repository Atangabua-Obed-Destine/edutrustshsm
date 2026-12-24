<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Marks changed since these cards were calculated" (paxhitestbed round 4,
 * A1): set by every change that alters what a card would say, cleared when the
 * card is calculated again. Publishing refuses while it is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('term_results', function (Blueprint $table) {
            $table->timestamp('marks_changed_at')->nullable()->after('calculated_at');
            $table->string('marks_changed_reason', 190)->nullable()->after('marks_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('term_results', function (Blueprint $table) {
            $table->dropColumn(['marks_changed_at', 'marks_changed_reason']);
        });
    }
};
