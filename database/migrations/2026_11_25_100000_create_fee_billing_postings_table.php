<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fees on accrual: what each pupil owes is in the books, on 411.
 *
 * Billing a fee posts Dr 411 / Cr the income account of its category's
 * fee_payment mapping, dated on the day the fee was assigned; receipts and
 * credit used on a billed fee then settle 411 instead of earning income again
 * (App\Services\Accounting\FeeAccrual). Each row here is one billing entry. A
 * billing that is no longer right (the fee's amount, category or pupil
 * changed, or the fee was removed or waived) is reversed and written again:
 * rows are marked reversed, never deleted.
 *
 * Accrual ships switched OFF. `php artisan fees:accrual --enable` switches it
 * on and brings every existing fee and receipt into line in one go, so the
 * ledger is never half-switched (receipts settling 411 with no bill behind them).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fee_billing_postings')) {
            Schema::create('fee_billing_postings', function (Blueprint $table) {
                $table->id();
                // No foreign key: a removed fee keeps the record of its billing and reversal.
                $table->unsignedBigInteger('student_fee_id');
                $table->unsignedBigInteger('student_id')->nullable();
                $table->unsignedBigInteger('academic_session_id')->nullable();
                $table->unsignedBigInteger('fee_category_id')->nullable();
                $table->decimal('amount', 12, 2);
                $table->date('entry_date');
                $table->unsignedBigInteger('debit_account_id');
                $table->unsignedBigInteger('credit_account_id');
                $table->unsignedBigInteger('journal_entry_id')->nullable();
                $table->string('status', 16)->default('active');
                $table->unsignedBigInteger('reversal_entry_id')->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['student_fee_id', 'status']);
                $table->index('status');
            });
        }

        // The two settings, school-wide. Off until the school runs the command.
        $receivable = DB::table('chart_of_accounts')->whereNull('deleted_at')->where('account_code', '411')->orderBy('id')->value('id');
        foreach ([
            ['fee_accrual_enabled', '0', 'bool'],
            ['fee_receivable_account_id', $receivable ? (string) $receivable : null, 'int'],
        ] as [$key, $value, $type]) {
            if (! DB::table('settings')->where('key', $key)->exists()) {
                DB::table('settings')->insert([
                    'branch_id' => null, 'group' => 'accounting', 'key' => $key, 'value' => $value,
                    'type' => $type, 'is_encrypted' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        $this->forgetSettingsCache();
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_billing_postings');
        DB::table('settings')->whereIn('key', ['fee_accrual_enabled', 'fee_receivable_account_id'])->delete();
        $this->forgetSettingsCache();
    }

    /** App\Models\Setting caches each branch's settings forever. */
    private function forgetSettingsCache(): void
    {
        try {
            cache()->forget('settings.branch.global');
            foreach (DB::table('branches')->pluck('id') as $id) {
                cache()->forget('settings.branch.'.$id);
            }
        } catch (\Throwable) {
            // No cache store yet (fresh install): nothing to forget.
        }
    }
};
