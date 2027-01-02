<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which uploaded files have a copy in the school's area in the cloud, and
 * where (2027-01-02). A file that changes after it went up gets a copy of its
 * own: the area refuses to overwrite anything younger than its lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_file_copies', function (Blueprint $table) {
            $table->id();
            // sha1 of "disk:path": a path may be longer than an index allows.
            $table->char('path_hash', 40)->unique();
            $table->string('disk', 10);
            $table->text('path');
            $table->text('cloud_path');
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('modified');
            $table->timestamp('sent_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_file_copies');
    }
};
