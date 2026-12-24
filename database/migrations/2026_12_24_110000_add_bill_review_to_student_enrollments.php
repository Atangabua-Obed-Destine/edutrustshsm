<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "This pupil's bill is still the one of their old class or residence"
 * (paxhitestbed round 4, M2): where the pupil was when the bill was right.
 * Set when the class, stream or residence changes, cleared when somebody
 * decides what the bill becomes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_enrollments', function (Blueprint $table) {
            $table->json('bill_review')->nullable()->after('residence_type');
        });
    }

    public function down(): void
    {
        Schema::table('student_enrollments', function (Blueprint $table) {
            $table->dropColumn('bill_review');
        });
    }
};
