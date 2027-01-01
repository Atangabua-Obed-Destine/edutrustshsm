<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A school that is an approved GCE centre (2027-01-01).
 *
 * Until now only the school's own pupils could be entered, the fee was a base
 * plus so much a subject, and "paid" was one figure typed over the last one.
 *
 *  - gce_external_candidates: people from outside who come to register. They
 *    are not pupils and have no place in any list of pupils.
 *  - gce_candidates: either a pupil or an outside person, exactly one, held by
 *    the database itself. Neither may be deleted while it has an entry.
 *  - gce_candidate_fee_lines: what an entry costs, line by line, as it was on
 *    the day. A later change of price does not rewrite it.
 *  - gce_payments: each payment, refund and reversal, split into the Board's
 *    money (held for the Board, a liability) and the school's service charge.
 *  - gce_board_payments: the Board's money paid over to the Board (or to the
 *    centre a school registers its pupils through).
 *
 * Existing entries: their fee becomes one "fee as registered" line, and
 * whatever was typed as paid is kept as one payment marked "carried over, not
 * posted". It may already be in the books as other income, so it is listed
 * for the accountant rather than posted a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gce_subjects', function (Blueprint $table) {
            $table->boolean('is_compulsory')->default(false)->after('subject_id');
            $table->boolean('allows_eleventh')->default(false)->after('is_compulsory');
            $table->boolean('has_practical')->default(false)->after('allows_eleventh');
        });

        Schema::table('gce_registration_sessions', function (Blueprint $table) {
            // The centre the school enters its pupils through when it is not a centre itself.
            $table->string('centre_name', 150)->nullable()->after('centre_number');
            $table->decimal('practical_fee', 12, 2)->default(0)->after('base_fee');
            $table->decimal('g3_fee', 12, 2)->default(0)->after('practical_fee');
            $table->decimal('service_charge_pupil', 12, 2)->default(0)->after('g3_fee');
            $table->decimal('service_charge_external', 12, 2)->default(0)->after('service_charge_pupil');
            // 0 on series made before these rules: they are not judged again.
            $table->unsignedTinyInteger('passes_for_single')->default(0)->after('max_subjects');
            $table->unsignedTinyInteger('o_passes_for_a_level')->default(0)->after('passes_for_single');
            $table->boolean('check_compulsory')->default(false)->after('o_passes_for_a_level');
        });

        Schema::create('gce_external_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $table->string('last_name', 100);
            $table->string('first_name', 100);
            $table->string('other_names', 100)->nullable();
            $table->enum('gender', ['male', 'female']);
            $table->date('date_of_birth');
            $table->string('place_of_birth', 120)->nullable();
            $table->string('id_card_number', 40)->nullable()->unique();
            $table->string('phone', 30)->nullable();
            $table->string('photo')->nullable();
            $table->json('documents')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['last_name', 'first_name', 'date_of_birth'], 'gce_external_person');
        });

        // Earlier GCE results, of an outside person or of a pupil (a repeater).
        Schema::create('gce_prior_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gce_external_candidate_id')->nullable()->constrained('gce_external_candidates')->cascadeOnDelete();
            $table->foreignId('student_id')->nullable()->constrained('students')->cascadeOnDelete();
            $table->unsignedSmallInteger('exam_year');
            $table->enum('level', ['o_level', 'a_level']);
            $table->string('subject', 150);
            $table->string('grade', 5);
            $table->timestamps();
        });

        Schema::table('gce_candidates', function (Blueprint $table) {
            $table->dropForeign(['student_id']);
        });
        Schema::table('gce_candidates', function (Blueprint $table) {
            $table->unsignedBigInteger('student_id')->nullable()->change();
            $table->foreign('student_id')->references('id')->on('students')->restrictOnDelete();
            $table->foreignId('gce_external_candidate_id')->nullable()->after('student_id')
                ->constrained('gce_external_candidates')->restrictOnDelete();
            $table->text('o_level_equivalent')->nullable()->after('notes');
            $table->text('override_reason')->nullable()->after('o_level_equivalent');
            $table->foreignId('override_by')->nullable()->after('override_reason')->constrained('users')->nullOnDelete();
            $table->text('withdrawn_reason')->nullable()->after('override_by');
            $table->timestamp('sent_to_board_at')->nullable()->after('withdrawn_reason');
            $table->date('slip_received_on')->nullable()->after('sent_to_board_at');
            $table->date('certificate_received_on')->nullable()->after('slip_received_on');
            $table->string('collected_by', 150)->nullable()->after('certificate_received_on');
            $table->date('collected_on')->nullable()->after('collected_by');
            $table->string('collected_id_shown', 100)->nullable()->after('collected_on');
            $table->foreignId('handed_over_by')->nullable()->after('collected_id_shown')->constrained('users')->nullOnDelete();

            $table->unique(['gce_registration_session_id', 'gce_external_candidate_id'], 'gce_candidate_external_unique');
        });

        $this->exactlyOnePerson();

        Schema::create('gce_candidate_fee_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gce_candidate_id')->constrained('gce_candidates')->cascadeOnDelete();
            $table->string('kind', 20);          // base, subject, practical, g3, service, registered
            $table->string('label', 150);
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->decimal('unit_amount', 12, 2)->default(0);
            $table->decimal('amount', 12, 2)->default(0);
            $table->boolean('for_board')->default(true);
            $table->timestamps();
        });

        Schema::create('gce_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $table->foreignId('gce_candidate_id')->constrained('gce_candidates')->restrictOnDelete();
            $table->enum('kind', ['payment', 'refund'])->default('payment');
            $table->string('receipt_number', 30)->unique();
            $table->decimal('amount', 12, 2);
            $table->decimal('board_part', 12, 2)->default(0);
            $table->decimal('service_part', 12, 2)->default(0);
            $table->date('payment_date');
            $table->string('payment_method', 30)->nullable();
            $table->string('reference', 100)->nullable();
            $table->foreignId('payment_account_id')->nullable()->constrained('payment_accounts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            // Typed as "paid" before payments were recorded one by one: kept, never posted.
            $table->boolean('carried_over')->default(false);
            $table->text('note')->nullable();
            $table->foreignId('taken_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reversal_reason')->nullable();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();   // a carried-over payment the accountant has dealt with
            $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('gce_board_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $table->foreignId('gce_registration_session_id')->constrained('gce_registration_sessions')->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->string('payee', 150);
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->string('payment_method', 30)->nullable();
            $table->string('reference', 100)->nullable();
            $table->foreignId('payment_account_id')->constrained('payment_accounts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reversal_reason')->nullable();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamps();
        });

        $this->carryOver();
        $this->rights();
    }

    /** A candidate is a pupil or an outside person: one of the two, never both, never neither. */
    private function exactlyOnePerson(): void
    {
        $bad = DB::table('gce_candidates')
            ->whereRaw('(student_id IS NULL) = (gce_external_candidate_id IS NULL)')
            ->count();
        if ($bad > 0) {
            throw new RuntimeException("{$bad} GCE entries name no pupil. Fix them before updating.");
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::statement('CREATE TRIGGER gce_candidate_one_person_'.strtolower($event)." BEFORE {$event} ON gce_candidates
                    FOR EACH ROW WHEN (NEW.student_id IS NULL) = (NEW.gce_external_candidate_id IS NULL)
                    BEGIN SELECT RAISE(ABORT, 'A GCE entry is for a pupil or for an outside candidate, exactly one.'); END");
            }

            return;
        }

        DB::statement('ALTER TABLE gce_candidates ADD CONSTRAINT gce_candidate_one_person
            CHECK ((student_id IS NULL) <> (gce_external_candidate_id IS NULL))');
    }

    private function carryOver(): void
    {
        $carried = 0;
        foreach (DB::table('gce_candidates')->orderBy('id')->get() as $candidate) {
            $now = now();
            DB::table('gce_candidate_fee_lines')->insert([
                'gce_candidate_id' => $candidate->id, 'kind' => 'registered', 'label' => 'Fee as registered',
                'quantity' => 1, 'unit_amount' => $candidate->fee_amount, 'amount' => $candidate->fee_amount,
                'for_board' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);

            if ((float) $candidate->amount_paid > 0) {
                $carried++;
                $board = min((float) $candidate->amount_paid, (float) $candidate->fee_amount);
                DB::table('gce_payments')->insert([
                    'branch_id' => $candidate->branch_id,
                    'gce_candidate_id' => $candidate->id,
                    'kind' => 'payment',
                    'receipt_number' => 'GCE-C'.str_pad((string) $candidate->id, 6, '0', STR_PAD_LEFT),
                    'amount' => $candidate->amount_paid,
                    'board_part' => $board,
                    'service_part' => round((float) $candidate->amount_paid - $board, 2),
                    'payment_date' => substr((string) $candidate->updated_at, 0, 10) ?: $now->toDateString(),
                    'carried_over' => true,
                    'note' => 'Typed as paid before payments were recorded one by one. Not posted to the books.',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        if ($carried > 0) {
            $message = "GCE: {$carried} entr".($carried === 1 ? 'y had' : 'ies had')." an amount typed as paid. Kept as \"carried over, not posted\" for the accountant.";
            Log::info($message);
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                fwrite(STDOUT, '  '.$message.PHP_EOL);
            }
        }
    }

    /** Rights of their own, given to no role: the school decides who holds them. */
    private function rights(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $rights = [
            'gce-external.view' => 'See outside candidates',
            'gce-external.enter' => 'Enter outside candidates',
            'gce-money.collect' => 'Take GCE payments',
            'gce-money.manage' => 'Refunds, reversals and paying the Board',
            'gce-rules.override' => 'Enter a candidate the rules would refuse',
            'gce-centre.setting' => 'GCE centre settings',
        ];
        foreach ($rights as $name => $shown) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $name, 'display_name' => $shown, 'group_name' => 'GCE Centre',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $rights = DB::table('permissions')->where('group_name', 'GCE Centre')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $rights)->delete();
        DB::table('permissions')->whereIn('id', $rights)->delete();

        Schema::dropIfExists('gce_board_payments');
        Schema::dropIfExists('gce_payments');
        Schema::dropIfExists('gce_candidate_fee_lines');

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS gce_candidate_one_person_insert');
            DB::statement('DROP TRIGGER IF EXISTS gce_candidate_one_person_update');
        } else {
            DB::statement('ALTER TABLE gce_candidates DROP CONSTRAINT gce_candidate_one_person');
        }

        DB::table('gce_candidates')->whereNotNull('gce_external_candidate_id')->delete();
        Schema::table('gce_candidates', function (Blueprint $table) {
            $table->dropUnique('gce_candidate_external_unique');
            $table->dropForeign(['gce_external_candidate_id']);
            $table->dropForeign(['override_by']);
            $table->dropForeign(['handed_over_by']);
            $table->dropColumn(['gce_external_candidate_id', 'o_level_equivalent', 'override_reason', 'override_by',
                'withdrawn_reason', 'sent_to_board_at', 'slip_received_on', 'certificate_received_on',
                'collected_by', 'collected_on', 'collected_id_shown', 'handed_over_by']);
            $table->dropForeign(['student_id']);
        });
        Schema::table('gce_candidates', function (Blueprint $table) {
            $table->unsignedBigInteger('student_id')->nullable(false)->change();
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
        });

        Schema::dropIfExists('gce_prior_results');
        Schema::dropIfExists('gce_external_candidates');

        Schema::table('gce_registration_sessions', function (Blueprint $table) {
            $table->dropColumn(['centre_name', 'practical_fee', 'g3_fee', 'service_charge_pupil', 'service_charge_external',
                'passes_for_single', 'o_passes_for_a_level', 'check_compulsory']);
        });
        Schema::table('gce_subjects', function (Blueprint $table) {
            $table->dropColumn(['is_compulsory', 'allows_eleventh', 'has_practical']);
        });
    }
};
