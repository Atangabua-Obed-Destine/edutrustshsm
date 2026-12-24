<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A password given by somebody else is for one sign-in (round 4, P2). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'guardians'] as $table) {
            if (! Schema::hasColumn($table, 'must_change_password')) {
                Schema::table($table, fn (Blueprint $t) => $t->boolean('must_change_password')->default(false)->after('password'));
            }
        }
    }

    public function down(): void
    {
        foreach (['users', 'guardians'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('must_change_password'));
        }
    }
};
