<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A charge the pupil's discounts do not touch: a broken window is owed in
 * full by a scholar too (round 4, second review).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_fees', function (Blueprint $table) {
            $table->boolean('full_price')->default(false)->after('fine_amount');
        });
    }

    public function down(): void
    {
        Schema::table('student_fees', function (Blueprint $table) {
            $table->dropColumn('full_price');
        });
    }
};
