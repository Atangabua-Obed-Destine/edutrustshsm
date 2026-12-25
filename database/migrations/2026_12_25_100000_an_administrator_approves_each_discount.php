<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A discount is asked for, with the reason, and an administrator says yes or
 * no; what the family owes changes only then (the school owner's decision,
 * 24 December 2026). The accountant role gave discounts alone until now.
 *
 * Requests have a table of their own, so that everything that reads
 * fee_discounts goes on seeing only the discounts really given.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_discount_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('student_enrollment_id')->constrained()->cascadeOnDelete();
            $table->string('discount_type', 20);
            $table->decimal('value', 12, 2);
            $table->string('reason', 40);
            $table->text('description')->nullable();
            $table->string('apply_to', 30);
            $table->foreignId('fee_category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('requested')->index();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            // The discount it became. Taken away later, the request still says it was given.
            $table->foreignId('fee_discount_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        // A school being installed gets its rights from the seeder afterwards.
        $creates = DB::table('permissions')->where('name', 'fee-discount.create')->first();
        if (! $creates) {
            return;
        }
        DB::table('permissions')->insertOrIgnore([
            'name' => 'fee-discount.approve', 'display_name' => 'Approve', 'group_name' => $creates->group_name,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $approve = DB::table('permissions')->where('name', 'fee-discount.approve')->value('id');
        foreach (DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->pluck('id') as $role) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $approve, 'created_at' => now(), 'updated_at' => now()]);
        }

        // Taking a discount away undoes what an administrator decided: no
        // other role keeps that right, a bursar role the school made itself
        // no more than the accountant. The school can tick it again on purpose.
        DB::table('role_permission')
            ->whereIn('permission_id', DB::table('permissions')->where('name', 'fee-discount.delete')->select('id'))
            ->whereNotIn('role_id', DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->select('id'))->delete();
    }

    public function down(): void
    {
        $delete = DB::table('permissions')->where('name', 'fee-discount.delete')->value('id');
        $accountant = DB::table('roles')->where('name', 'accountant')->value('id');
        if ($delete && $accountant) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $accountant, 'permission_id' => $delete, 'created_at' => now(), 'updated_at' => now()]);
        }
        $approve = DB::table('permissions')->where('name', 'fee-discount.approve')->value('id');
        DB::table('role_permission')->where('permission_id', $approve)->delete();
        DB::table('permissions')->where('id', $approve)->delete();
        Schema::dropIfExists('fee_discount_requests');
    }
};
