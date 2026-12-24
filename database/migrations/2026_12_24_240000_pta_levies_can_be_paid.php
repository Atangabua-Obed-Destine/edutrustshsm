<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A PTA levy could be asked for and never recorded as paid: no screen wrote a
 * payment, so parents saw "Outstanding" for ever (round 4, M14).
 *
 * A payment has a receipt number, and says whether the PTA keeps the money or
 * it went into the school's accounts (then it has an income record). One taken
 * back stays on the list with who did it and why: a receipt was given for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pta_levy_payments', function (Blueprint $table) {
            $table->string('reference')->nullable()->after('payment_method');
            $table->foreignId('income_id')->nullable()->after('receipt_ref')->constrained('incomes')->nullOnDelete();
            $table->string('taken_back_reason')->nullable();
            $table->foreignId('taken_back_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('pta_levy_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('income_id');
            $table->dropConstrainedForeignId('taken_back_by');
            $table->dropColumn(['reference', 'taken_back_reason', 'deleted_at']);
        });
    }
};
