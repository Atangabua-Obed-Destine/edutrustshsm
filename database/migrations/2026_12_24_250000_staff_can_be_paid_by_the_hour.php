<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff paid by the hour, as paxhitestbed pays its part-time lecturers (the
 * school's choice, 2026-12-24).
 *
 * hourly_rates is the rate card: a rate and the conditions it applies under
 * (a member of staff, a class, a cycle, what the hours were for), each of them
 * optional. staff_hourly_attendances is the register of the lessons they gave.
 * payroll_hour_lines are the hours a payslip pays, one line per subject and
 * class, with the rate that was used and where it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hourly_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('level', 30)->nullable();              // forms.level: first_cycle, primary...
            // Never set to null when a class goes: the rate of one class would
            // turn into the rate of every class.
            $table->foreignId('form_id')->nullable()->constrained('forms')->cascadeOnDelete();
            $table->string('activity', 30)->nullable();
            $table->decimal('rate', 12, 2);
            $table->date('effective_from')->nullable();
            $table->string('note')->nullable();
            $table->boolean('status')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('staff_hourly_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('academic_session_id')->nullable()->constrained('academic_sessions')->nullOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->foreignId('class_section_id')->nullable()->constrained('class_sections')->nullOnDelete();
            $table->date('date');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->string('status', 20);                          // present, half, absent, leave, holiday
            $table->string('note')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'date', 'class_section_id', 'subject_id', 'start_time'], 'sha_lesson_unique');
            $table->index(['date', 'status']);
        });

        Schema::create('payroll_hour_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')->constrained('payrolls')->cascadeOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->foreignId('form_id')->nullable()->constrained('forms')->nullOnDelete();
            $table->string('activity', 30);
            $table->decimal('quantity', 8, 2);
            $table->decimal('rate', 12, 2);
            $table->decimal('amount', 14, 2);
            $table->string('rate_source', 20);                     // card, staff, typed
            $table->foreignId('hourly_rate_id')->nullable()->constrained('hourly_rates')->nullOnDelete();
            $table->decimal('card_rate', 12, 2)->nullable();       // the rate that would have applied
            $table->string('note')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::table('payrolls', function (Blueprint $table) {
            $table->decimal('hours_worked', 8, 2)->nullable()->after('salary_type');
            $table->string('claim_reference', 100)->nullable()->after('hours_worked');
        });

        $this->addPermissions();
    }

    /**
     * The register goes to whoever keeps the daily staff register. "Mark" and
     * "Report" alone read as school marks and report cards on the Roles screen,
     * so these two say what they are (as in RolesAndPermissionsSeeder).
     */
    private function addPermissions(): void
    {
        $titles = ['view' => 'View', 'mark' => 'Mark lessons', 'report' => 'Monthly report'];
        foreach (['view' => 'view', 'mark' => 'mark', 'report' => 'report'] as $verb => $like) {
            $id = DB::table('permissions')->where('name', 'hourly-attendance.'.$verb)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => 'hourly-attendance.'.$verb, 'display_name' => $titles[$verb], 'group_name' => 'Hourly Attendance',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            $roles = DB::table('role_permission')
                ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
                ->where('permissions.name', 'staff-attendance.'.$like)
                ->pluck('role_permission.role_id')
                ->merge(DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->pluck('id'))->unique();
            foreach ($roles as $roleId) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $roleId, 'permission_id' => $id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'like', 'hourly-attendance.%')->delete();
        Schema::table('payrolls', fn (Blueprint $table) => $table->dropColumn(['hours_worked', 'claim_reference']));
        Schema::dropIfExists('payroll_hour_lines');
        Schema::dropIfExists('staff_hourly_attendances');
        Schema::dropIfExists('hourly_rates');
    }
};
