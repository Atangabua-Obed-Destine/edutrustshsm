<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A parent who does something in the portal is named in the audit trail as a
 * parent. Their number was written where the number of a member of staff goes:
 * the trail then named whoever on the staff had that number, and where nobody
 * had it the database refused, so the parent could not send a receipt at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->foreignId('guardian_id')->nullable()->after('user_id')->constrained('guardians')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('guardian_id');
        });
    }
};
