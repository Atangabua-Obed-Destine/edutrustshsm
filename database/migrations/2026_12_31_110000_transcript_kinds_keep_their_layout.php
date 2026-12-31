<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each transcript keeps its own arrangement, as report cards do
 * (App\Support\CardLayout, card "transcript"). Empty: as it starts.
 *
 * Adds only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transcript_kinds', function (Blueprint $table) {
            $table->json('layout')->nullable()->after('footer_note');
        });
    }

    public function down(): void
    {
        Schema::table('transcript_kinds', function (Blueprint $table) {
            $table->dropColumn('layout');
        });
    }
};
