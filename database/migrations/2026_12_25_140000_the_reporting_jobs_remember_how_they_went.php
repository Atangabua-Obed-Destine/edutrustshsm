<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the nightly reporting jobs went, one line per branch and job.
 *
 * A budget sheet that could not be built said so on a screen nobody was
 * looking at, at half past three in the morning, and nowhere else. The last
 * result is kept here: the settings page shows it in words, the check-in tells
 * the console, and the hourly delivery tries a failed job again.
 *
 * built_with is the version of the rules a report was worked out with, so that
 * a month already sent is compared in full once when the rules change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edutrustpay_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('job', 20);                     // report | daybook | budget_sheet
            $table->boolean('ok')->nullable();
            $table->string('problem', 40)->nullable();     // see App\Services\EdutrustPay\RunLog
            $table->string('months', 255)->nullable();     // the months it could not prepare
            $table->text('detail')->nullable();            // for whoever looks after the system
            $table->unsignedSmallInteger('tries')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('last_ok_at')->nullable();
            $table->timestamp('failed_since')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'job'], 'etp_runs_unique');
        });

        Schema::table('edutrustpay_outbox', function (Blueprint $table) {
            $table->unsignedSmallInteger('built_with')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('edutrustpay_outbox', function (Blueprint $table) {
            $table->dropColumn('built_with');
        });

        Schema::dropIfExists('edutrustpay_runs');
    }
};
