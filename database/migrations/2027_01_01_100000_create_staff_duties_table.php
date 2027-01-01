<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Duties a member of staff does for classes that are not their own, as on
 * paxhitestbed: the office typing the marks of paper mark sheets. A duty
 * reaches a whole class level (form_id), one class (class_section_id), and
 * all its subjects or one (subject_id). For marks it says whether the
 * subject teacher may still type them (teacher_keeps_entry).
 *
 * The sheet keeps who typed it last (typed_by); its teacher stays the one
 * who teaches the subject.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_duties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('duty', 30)->default('marks');
            $table->foreignId('form_id')->nullable()->constrained('forms')->cascadeOnDelete();
            $table->foreignId('class_section_id')->nullable()->constrained('class_sections')->cascadeOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->cascadeOnDelete();
            $table->boolean('teacher_keeps_entry')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['duty', 'user_id']);
        });

        Schema::table('marks_submissions', function (Blueprint $table) {
            $table->foreignId('typed_by')->nullable()->after('teacher_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('marks_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('typed_by');
        });
        Schema::dropIfExists('staff_duties');
    }
};
