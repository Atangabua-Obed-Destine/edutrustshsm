<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Columns that were narrower than the forms that fill them. MySQL refused
 * "Academic Year 2026/2027" as the name of a year, and a laboratory, a
 * library or a workshop as a kind of classroom, though the form offers them.
 */
return new class extends Migration
{
    private const ROOMS = ['classroom', 'lab', 'computer_lab', 'library', 'workshop', 'hall', 'office', 'other'];

    public function up(): void
    {
        $this->rooms(self::ROOMS);
        $this->widths();
    }

    public function down(): void
    {
        DB::table('rooms')->whereIn('type', ['library', 'workshop'])->update(['type' => 'other']);
        DB::table('rooms')->where('type', 'computer_lab')->update(['type' => 'lab']);
        $this->rooms(['classroom', 'lab', 'hall', 'office', 'other']);
        // The widths stay: what has been written since would be cut.
    }

    private function rooms(array $kinds): void
    {
        Schema::table('rooms', fn (Blueprint $table) => $table->enum('type', $kinds)->default('classroom')->change());
    }

    private function widths(): void
    {
        // SQLite, which the tests use, has no widths to change.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        Schema::table('academic_sessions', fn (Blueprint $table) => $table->string('name', 50)->change());
        Schema::table('rooms', fn (Blueprint $table) => $table->string('name', 100)->change());
        Schema::table('sequences', fn (Blueprint $table) => $table->string('name', 100)->change());
        Schema::table('grade_scales', fn (Blueprint $table) => $table->string('description', 100)->change());
        Schema::table('guardians', function (Blueprint $table) {
            $table->string('father_address', 300)->nullable()->change();
            $table->string('mother_address', 300)->nullable()->change();
        });
        // A TIMESTAMP ends in January 2038: a notice kept until 2050 was refused.
        Schema::table('announcements', fn (Blueprint $table) => $table->dateTime('expires_at')->nullable()->change());
        // The trail keeps a copy of every long text, with six letters for each accent.
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->mediumText('old_values')->nullable()->change();
            $table->mediumText('new_values')->nullable()->change();
        });
    }
};
