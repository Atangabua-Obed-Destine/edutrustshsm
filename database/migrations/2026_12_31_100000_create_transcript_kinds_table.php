<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The transcripts a school gives out, each as the school names it: an O Level
 * transcript over Form 1 to 5, an A Level one over the Sixth Form, a relevé
 * de notes over 6e to 3e, a TVEE or CAP one in a technical or commercial
 * school. Which classes count, what the exam is called and what a stream is
 * called there are the school's own words (App\Models\TranscriptKind).
 *
 * Adds only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transcript_kinds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name', 120);                  // the title printed: "GCE O Level Transcript"
            $table->string('exam_name', 120)->nullable(); // "GCE Ordinary Level", "CAP", "Baccalauréat technique"
            $table->string('series_label', 40)->nullable(); // what a stream is called there: Series, Stream, Speciality
            $table->string('language', 2)->default('en'); // the language it is printed in
            $table->json('form_ids');                     // the classes that count
            $table->text('footer_note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transcript_kinds');
    }
};
