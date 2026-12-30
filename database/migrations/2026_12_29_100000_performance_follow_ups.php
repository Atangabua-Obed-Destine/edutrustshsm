<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the school decides to do about something the Performance page found:
 * a student, a subject in a class, a sheet of marks or a class. Who does it,
 * by when, and what came of it. As paxhitestbed's performance follow-ups.
 *
 * Starting one is a right of its own (academic-analytics.follow-up), given to
 * administrators; a school gives it to another role on the Roles screen.
 * Kept in step with RolesAndPermissionsSeeder. Adds only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_session_id')->nullable()->constrained('academic_sessions')->nullOnDelete();
            $table->foreignId('term_id')->nullable()->constrained('terms')->nullOnDelete();
            $table->foreignId('sequence_id')->nullable()->constrained('sequences')->nullOnDelete();
            $table->string('about', 16);           // student | subject | sheet | class
            $table->string('kind', 24)->nullable(); // the finding it came from
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->foreignId('class_section_id')->nullable()->constrained('class_sections')->nullOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->foreignId('marks_submission_id')->nullable()->constrained('marks_submissions')->nullOnDelete();
            $table->string('action', 24);
            $table->text('reason')->nullable();     // what was found, as it was said
            $table->text('note')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->string('status', 12)->default('open'); // open | done | dropped
            $table->text('outcome')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['academic_session_id', 'term_id', 'status']);
        });

        // A school being installed gets its rights from the seeder afterwards.
        if (! DB::table('permissions')->where('name', 'academic-analytics.view')->exists()) {
            return;
        }
        DB::table('permissions')->insertOrIgnore([
            'name' => 'academic-analytics.follow-up', 'display_name' => 'Follow up', 'group_name' => 'Academic Analytics',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $right = DB::table('permissions')->where('name', 'academic-analytics.follow-up')->value('id');
        foreach (DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->pluck('id') as $role) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $right, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $right = DB::table('permissions')->where('name', 'academic-analytics.follow-up')->value('id');
        if ($right) {
            DB::table('role_permission')->where('permission_id', $right)->delete();
            DB::table('permissions')->where('id', $right)->delete();
        }
        Schema::dropIfExists('performance_follow_ups');
    }
};
