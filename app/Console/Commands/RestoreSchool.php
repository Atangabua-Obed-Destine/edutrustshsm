<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupFailed;
use App\Services\Backup\DatabaseDump;
use App\Services\Backup\SchoolBackup;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Puts a backup back: on a new computer, or over a damaged database. What is
 * there now is backed up first, and somebody has to type the word.
 */
class RestoreSchool extends Command
{
    protected $signature = 'edutrust:restore
        {file : The backup, a .zip made by EduTrust}
        {--replace : Do not ask before replacing what the database holds}';

    protected $description = 'Put a backup back in the place of what this computer holds';

    public function handle(SchoolBackup $backup, DatabaseDump $database): int
    {
        $file = (string) $this->argument('file');
        if (! is_file($file)) {
            $this->error("No file at {$file}.");

            return self::FAILURE;
        }

        $work = storage_path('app/tmp/restore-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($work, 0750);

        try {
            // Unpacked before anything is removed: a damaged file stops here.
            $about = $backup->unpack($file, $work, files: true);
            $this->line("Backup of {$about['school']}, made ".Carbon::parse($about['made_at'])->format('d/m/Y H:i').'.');

            $now = $this->holds();
            if ($now !== null) {
                $this->warn("The database of this computer holds {$now['pupils']} pupils and {$now['payments']} payments, the last recorded {$now['last']}. They will be replaced.");
                if (! $this->option('replace') && $this->ask('Type replace to go on') !== 'replace') {
                    $this->line('Nothing was changed.');

                    return self::FAILURE;
                }
                $safety = $backup->make();
                $this->line("What was there is kept in {$safety['path']}");
            }

            $this->putBack($database, $work);
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());
            isset($safety) && $this->line("To go back to what was there: php artisan edutrust:restore \"{$safety['path']}\"");

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);
        }

        $this->info('The backup is back in place.');
        $this->line('Now run: php artisan migrate --force');
        $this->line('Then open EduTrust and check the last receipts against the receipt book.');

        return self::SUCCESS;
    }

    private function putBack(DatabaseDump $database, string $work): void
    {
        // Tables made since the backup would stand in the way of the next update.
        Schema::dropAllTables();
        $database->load($work.'/database.sql', DB::connection()->getDatabaseName());

        foreach (['public' => 'public', 'private' => 'local'] as $folder => $disk) {
            if (is_dir("{$work}/files/{$folder}")) {
                File::copyDirectory("{$work}/files/{$folder}", Storage::disk($disk)->path(''));
            }
        }
        // Settings and rights are remembered between pages.
        Artisan::call('cache:clear');
    }

    /** @return array{pupils: int, payments: int, last: string}|null null for a database with nobody in it */
    private function holds(): ?array
    {
        if (! Schema::hasTable('users') || ! DB::table('users')->exists()) {
            return null;
        }
        $last = Schema::hasTable('payments') ? DB::table('payments')->max('created_at') : null;

        return [
            'pupils' => Schema::hasTable('students') ? DB::table('students')->count() : 0,
            'payments' => Schema::hasTable('payments') ? DB::table('payments')->count() : 0,
            'last' => $last ? Carbon::parse($last)->format('d/m/Y H:i') : 'never',
        ];
    }
}
