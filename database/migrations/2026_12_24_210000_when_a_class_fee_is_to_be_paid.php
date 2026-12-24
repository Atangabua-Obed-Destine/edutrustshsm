<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a class fee is to be paid: one day, or a part by each of several days.
 *
 * A bill had no date, so late fines, reminders and the ageing report never
 * touched an ordinary fee (round 4, M11). The dates are set on the class fee
 * and copied to each pupil's bill, where a family's own arrangement can still
 * differ. Nothing is dated by this migration: a fee stays without a date
 * until the school gives one.
 *
 * A sum taken off "all fees" was taken off each of them. From now on it is
 * taken once, and the discount remembers which fee carried how much (M13).
 * Discounts already given keep their figures.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_structures', fn (Blueprint $table) => $table->json('instalments')->nullable()->after('amount'));
        Schema::table('student_fees', fn (Blueprint $table) => $table->json('instalments')->nullable()->after('due_date'));
        Schema::table('fee_discounts', fn (Blueprint $table) => $table->json('shares')->nullable()->after('value'));
    }

    public function down(): void
    {
        Schema::table('fee_structures', fn (Blueprint $table) => $table->dropColumn('instalments'));
        Schema::table('student_fees', fn (Blueprint $table) => $table->dropColumn('instalments'));
        Schema::table('fee_discounts', fn (Blueprint $table) => $table->dropColumn('shares'));
    }
};
