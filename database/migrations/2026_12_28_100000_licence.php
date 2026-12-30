<?php

use App\Services\Licence;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The school's licence: its list of codes and the days it has seen (one row),
 * and the codes that were entered. What a code opens is not written down: it
 * is read from the signed list each time, so a line added here by hand opens
 * nothing. The trial begins with the first page that is opened once EduTrust
 * holds the key of EdutrustPay, so no school runs out before it can be licensed.
 *
 * Adds only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('licence_state', function (Blueprint $table) {
            $table->id();
            $table->date('started_on');
            $table->date('seen_on');               // the latest day this system has known
            $table->string('mark', 64);            // the two dates as this system wrote them
            $table->mediumText('book')->nullable(); // the signed list
            // Codes run for a hundred years, and a timestamp stops in 2038.
            $table->dateTime('book_loaded_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
        Schema::create('licence_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('entered_at');
        });
        $today = now()->toDateString();
        DB::table('licence_state')->insert(['started_on' => Licence::NOT_BEGUN, 'seen_on' => $today, 'mark' => Licence::mark(Licence::NOT_BEGUN, $today), 'created_at' => now(), 'updated_at' => now()]);

        // A school being installed gets its rights from the seeder afterwards.
        if (! DB::table('permissions')->exists()) {
            return;
        }
        foreach (['view' => 'View', 'enter' => 'Enter a code'] as $verb => $shown) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'licence.'.$verb, 'display_name' => $shown, 'group_name' => 'Licence', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (DB::table('permissions')->where('group_name', 'Licence')->pluck('id') as $right) {
            foreach (DB::table('roles')->whereIn('name', ['super_admin', 'admin'])->pluck('id') as $role) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $right, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        $rights = DB::table('permissions')->where('group_name', 'Licence')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $rights)->delete();
        DB::table('permissions')->whereIn('id', $rights)->delete();
        Schema::dropIfExists('licence_codes');
        Schema::dropIfExists('licence_state');
    }
};
