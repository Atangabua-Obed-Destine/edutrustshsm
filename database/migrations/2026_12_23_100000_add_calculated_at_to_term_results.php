<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a term result was last calculated from the marks, set by the
 * calculator only (paxhitestbed round 4, R1). updated_at could not say it:
 * saving remarks or publishing moves it too, so results older than a changed
 * mark passed as fresh. Empty on existing rows: "not known", so an
 * unpublished class is asked to generate again before publishing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('term_results', function (Blueprint $table) {
            $table->timestamp('calculated_at')->nullable()->after('is_published');
        });
    }

    public function down(): void
    {
        Schema::table('term_results', function (Blueprint $table) {
            $table->dropColumn('calculated_at');
        });
    }
};
