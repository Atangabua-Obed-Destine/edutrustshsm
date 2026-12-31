<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A report card is entered in the register once, the first time it is drawn,
 * and keeps that serial and check code however often it is printed again:
 * the check page reads the card's results as the school holds them now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issued_documents', function (Blueprint $table) {
            $table->foreignId('term_result_id')->nullable()->after('student_id')->unique()->constrained('term_results')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('issued_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('term_result_id');
        });
    }
};
