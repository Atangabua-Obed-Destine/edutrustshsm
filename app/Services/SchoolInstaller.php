<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The first run of a new school. `php artisan edutrust:install` prepares the
 * server and issues a one-time link; the page behind it names the school and
 * creates its super admin.
 *
 * The link is what keeps the first account safe: without it, anyone on the
 * school's network could reach the page before the technician does.
 */
class SchoolInstaller
{
    private const TOKEN_FILE = '.install-token';

    /** A school is installed once it has an account. */
    public function isInstalled(): bool
    {
        try {
            return DB::table('users')->exists();
        } catch (QueryException $e) {
            // MySQL off is not a new installation: the sign-in page of a
            // working school turned into "set up your school" (round 4, P11).
            if (\App\Support\DatabaseDown::is($e)) {
                throw $e;
            }

            return false;
        }
    }

    /**
     * An installation of ours that broke off while its tables were made, on a
     * power cut for example. MySQL cannot take back half a migration: the table
     * it was making is there, but not written down, and every later run stopped
     * at "table already exists". With no account in it, nobody has worked in it.
     */
    public function brokeOff(): bool
    {
        if (! Schema::hasTable('migrations') || $this->isInstalled()) {
            return false;
        }
        // Accounts can be lost by accident; a school that has pupils is no new one.
        if (Schema::hasTable('students') && DB::table('students')->exists()) {
            return false;
        }

        $ours = array_map(fn (string $file) => basename($file, '.php'), File::glob(database_path('migrations/*.php')));
        $done = DB::table('migrations')->pluck('migration')->all();
        if ($done === []) {
            // Cut in the very first one. Tables of another program are left alone.
            $tables = array_column(Schema::getTables(Schema::getCurrentSchemaListing()), 'name');

            return in_array('migrations', $tables, true) && array_diff($tables, ['migrations', 'users', 'password_reset_tokens', 'sessions', 'sqlite_sequence']) === [];
        }

        return array_diff($done, $ours) === [] && array_diff($ours, $done) !== [];
    }

    public function issueToken(): string
    {
        $token = Str::random(48);
        Storage::disk('local')->put(self::TOKEN_FILE, $token);

        return $token;
    }

    public function tokenIsValid(?string $token): bool
    {
        $disk = Storage::disk('local');

        return $token !== null
            && $disk->exists(self::TOKEN_FILE)
            && hash_equals(trim((string) $disk->get(self::TOKEN_FILE)), $token);
    }

    /**
     * @param  array{school_name: string, school_short_name: ?string, school_code: string, school_level_mode: string, sections?: ?string, start_with_standard?: bool, accounting_year?: ?string}  $school
     * @param  array{first_name: string, last_name: string, email: string, password: string}  $admin
     */
    public function finish(array $school, array $admin): User
    {
        $user = DB::transaction(function () use ($school, $admin) {
            $code = strtoupper($school['school_code']);

            $branch = Branch::query()->orderBy('id')->firstOrFail();
            $branch->update(['name' => $school['school_name'], 'code' => $code]);

            $settings = SchoolSetting::withoutBranchScope()->first() ?? new SchoolSetting;
            $settings->fill([
                'branch_id' => $branch->id,
                'school_name' => $school['school_name'],
                'school_short_name' => $school['school_short_name'] ?? null,
                'school_code' => $code,
                'school_level_mode' => $school['school_level_mode'],
                'student_id_prefix' => $code,
                'receipt_prefix' => 'RCP',
                'currency' => 'XAF',
                'max_terms_per_session' => 3,
                'max_sequences_per_term' => 2,
                'pass_mark' => 10.00,
                'promotion_threshold' => 10.00,
                'min_attendance_percent' => 80,
                'max_mark' => 20.00,
            ])->save();

            $user = User::create([
                'first_name' => $admin['first_name'],
                'last_name' => $admin['last_name'],
                'email' => $admin['email'],
                'password' => Hash::make($admin['password']),
                'role' => 'super_admin',
                'is_active' => true,
            ]);

            // Permission checks resolve through the role row, for this account
            // exactly as for anyone created on the user screens.
            $user->roles()->sync(Role::where('name', 'super_admin')->pluck('id'));
            $user->branches()->syncWithoutDetaching([$branch->id => ['is_default' => true]]);

            // The classes are there already; the French section and what the
            // school year and the accounts need come from its answers.
            $standard = app(SchoolStandard::class);
            if (in_array($school['sections'] ?? null, ['french', 'both'], true)) {
                $standard->addFrenchSection();
                $school['sections'] === 'french' && $standard->dropEnglishSection();
            }
            if ($school['start_with_standard'] ?? true) {
                $standard->add(accountingYear: $school['accounting_year'] ?? 'calendar');
            }
            // After the accounts, so that its practicals fee has one.
            if ($school['technical'] ?? false) {
                $standard->addTechnicalSection();
            }

            return $user;
        });

        Storage::disk('local')->delete(self::TOKEN_FILE);

        return $user;
    }
}
