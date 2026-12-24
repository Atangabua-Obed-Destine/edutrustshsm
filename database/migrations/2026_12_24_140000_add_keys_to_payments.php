<?php

use App\Support\PaymentReference;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * request_key    one per payment window: the same payment sent twice, because
 *                the answer was lost on the way, is one receipt.
 * reference_key  the reference as it is compared, however it was typed.
 * taken_back_on  the day a receipt of a closed month was reversed: it stays in
 *                its month and is taken off on this day, as in the ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('request_key', 64)->nullable()->unique();
            $table->string('reference_key', 120)->nullable()->index();
            $table->date('taken_back_on')->nullable()->index();
        });
        Schema::table('parent_payment_submissions', function (Blueprint $table) {
            $table->string('reference_key', 120)->nullable()->index();
        });

        foreach (['payments', 'parent_payment_submissions'] as $table) {
            DB::table($table)->whereNotNull('transaction_ref')->select('id', 'transaction_ref')->orderBy('id')
                ->chunkById(500, function ($rows) use ($table) {
                    foreach ($rows as $row) {
                        DB::table($table)->where('id', $row->id)->update(['reference_key' => PaymentReference::key($row->transaction_ref)]);
                    }
                });
        }
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn(['request_key', 'reference_key', 'taken_back_on']));
        Schema::table('parent_payment_submissions', fn (Blueprint $table) => $table->dropColumn('reference_key'));
    }
};
