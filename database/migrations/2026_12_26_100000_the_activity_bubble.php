<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The activity bubble (App\Services\Activity), as in paxhitestbed.
 *
 * activity_settings holds "Ask" on or off for each portal and how many
 * questions a person may put in a day: one row, off everywhere to begin with.
 * ask_questions has one row for each question, only to count them; what was
 * asked and what was answered are not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('ask_staff')->default(false);
            $table->boolean('ask_parent')->default(false);
            $table->boolean('ask_applicant')->default(false);
            $table->unsignedSmallInteger('limit_staff')->default(30);
            $table->unsignedSmallInteger('limit_parent')->default(15);
            $table->unsignedSmallInteger('limit_applicant')->default(10);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ask_questions', function (Blueprint $table) {
            $table->id();
            $table->string('portal', 12);
            $table->unsignedBigInteger('person_id');
            $table->boolean('answered')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->index(['portal', 'person_id', 'created_at']);
        });

        // A school being installed gets its rights from the seeder afterwards.
        if (! DB::table('permissions')->exists()) {
            return;
        }
        foreach (['view' => 'View', 'edit' => 'Edit'] as $verb => $shown) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'activity-bubble.'.$verb, 'display_name' => $shown, 'group_name' => 'Activity Bubble',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (DB::table('permissions')->where('group_name', 'Activity Bubble')->pluck('id') as $right) {
            foreach (DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->pluck('id') as $role) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $right, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        $rights = DB::table('permissions')->where('group_name', 'Activity Bubble')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $rights)->delete();
        DB::table('permissions')->whereIn('id', $rights)->delete();
        Schema::dropIfExists('ask_questions');
        Schema::dropIfExists('activity_settings');
    }
};
