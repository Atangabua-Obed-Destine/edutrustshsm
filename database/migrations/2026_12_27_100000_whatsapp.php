<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp (App\Services\WhatsApp), as in paxhitestbed.
 *
 * whatsapp_accounts holds the school's own number at Meta and what it is used
 * for: one row, off until somebody connects it. whatsapp_consents says who
 * agreed to be written to, at which number and in which language: no row, no
 * automatic message. whatsapp_batches are the lists an office checks before
 * they go, and whatsapp_messages every message, by hand or automatic, with
 * what became of it.
 *
 * Adds only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->string('phone_number_id', 40)->nullable();
            $table->string('waba_id', 40)->nullable();
            $table->text('access_token')->nullable();    // encrypted
            $table->text('app_secret')->nullable();      // encrypted
            $table->string('verify_token', 64)->nullable();
            // Which copy of the system was connected: a copy of the database
            // put somewhere else must not write to the families.
            $table->string('home', 64)->nullable();
            $table->string('display_number', 40)->nullable();
            $table->string('verified_name')->nullable();
            $table->string('quality', 20)->nullable();
            $table->string('limit_tier', 40)->nullable();
            $table->text('modes')->nullable();           // kind => off | check | auto
            $table->text('settings')->nullable();
            $table->text('templates')->nullable();       // kind => language => name, status, category, reason
            $table->string('problem_code', 20)->nullable();
            $table->string('problem', 500)->nullable();  // why sending stopped, until someone checks the connection again
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('webhook_verified_at')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->date('planned_on')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('whatsapp_consents', function (Blueprint $table) {
            $table->id();
            $table->string('person_type', 12);           // guardian | applicant | staff
            $table->unsignedBigInteger('person_id');
            $table->boolean('agreed');
            $table->string('number', 20)->nullable()->index();  // the number they agreed to, as WhatsApp writes it
            $table->string('language', 2)->default('en');
            $table->string('how', 12);                   // portal | form | office | reply
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
            $table->unique(['person_type', 'person_id']);
        });

        Schema::create('whatsapp_batches', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('about', 191);                // what makes it one list: the day, the term
            $table->string('title');
            $table->string('status', 12)->default('check'); // check | sent | dropped
            $table->longText('left_out')->nullable();    // who is not on it, and why
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'kind']);
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 3)->default('out');
            $table->string('kind', 20);
            $table->unsignedBigInteger('subject_id')->default(0); // the payment, the receipt sent in, the deadline
            $table->string('person_type', 12)->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('whatsapp_batches')->nullOnDelete();
            $table->string('once', 191)->nullable()->unique(); // the same message is never queued twice
            $table->text('about')->nullable();           // what it needs to be written again before sending
            $table->string('language', 2)->nullable();
            $table->string('number', 20);
            $table->text('body');
            $table->string('template', 100)->nullable();
            $table->string('wamid', 191)->nullable()->index(); // Meta's own number for it
            $table->string('status', 12)->default('opened');
            $table->unsignedTinyInteger('tries')->default(0);
            $table->string('error_code', 20)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('send_after')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('seen_at')->nullable();    // a reply the office has read
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'send_after']);
            $table->index(['person_type', 'person_id']);
            $table->index(['kind', 'subject_id']);
            $table->index('number');
        });

        // A school being installed gets its rights from the seeder afterwards.
        if (! DB::table('permissions')->exists()) {
            return;
        }
        foreach (['view' => 'View', 'send' => 'Send', 'setting' => 'Settings'] as $verb => $shown) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'whatsapp.'.$verb, 'display_name' => $shown, 'group_name' => 'WhatsApp',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (DB::table('permissions')->where('group_name', 'WhatsApp')->pluck('id') as $right) {
            foreach (DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->pluck('id') as $role) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $right, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        $rights = DB::table('permissions')->where('group_name', 'WhatsApp')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $rights)->delete();
        DB::table('permissions')->whereIn('id', $rights)->delete();
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_batches');
        Schema::dropIfExists('whatsapp_consents');
        Schema::dropIfExists('whatsapp_accounts');
    }
};
