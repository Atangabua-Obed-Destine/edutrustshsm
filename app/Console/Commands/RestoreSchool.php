<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Backup\BackupFailed;
use App\Services\Backup\CannotTry;
use App\Services\Backup\DatabaseDump;
use App\Services\Backup\SchoolBackup;
use App\Services\PaymentRecorder;
use App\Support\WindowsInstaller;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Puts a backup back: on a new computer, or over a damaged database.
 *
 * Nothing is removed before the backup has been read through and, where MySQL
 * allows it, loaded into a second database and counted. What is there now is
 * kept first, as far as it can be read, and somebody has to type the word.
 * The school is closed meanwhile, and opens again when its database is whole.
 */
class RestoreSchool extends Command
{
    protected $signature = 'edutrust:restore
        {file : The backup, a .zip made by EduTrust}
        {--replace : Do not ask before replacing what the database holds}
        {--last-receipt= : Number of the last receipt given out, from the receipt book}
        {--half-update : What is there is half an update, and nobody worked in it: replace it also when it cannot be copied, and leave EduTrust closed}';

    protected $description = 'Put a backup back in the place of what this computer holds';

    /** The database was emptied and is not whole again yet. */
    private bool $half = false;

    /** Whether a person is there to answer. */
    private ?bool $keyboard = null;

    public function __construct(private SchoolBackup $backup, private DatabaseDump $database)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        if (! is_file($file)) {
            $this->error("No file at {$file}.");

            return self::FAILURE;
        }

        try {
            // Neither the button nor the daily run makes a backup meanwhile.
            return $this->backup->alone(fn () => $this->restore($file));
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function restore(string $file): int
    {
        $work = storage_path('app/tmp/restore-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($work, 0750);
        // Closed by somebody's own hand, it is not for this command to open.
        $byHand = $this->option('half-update') || $this->laravel->isDownForMaintenance() && ! ($this->backup->remembered()['restore_unfinished'] ?? false);
        $closed = false;
        $safety = null;

        try {
            [$about, $trial] = $this->read($file, $work);
            if ($about === null) {
                return $this->unchanged();
            }
            if ($left = $this->database->leftovers(array_unique([...array_keys($about['rows'] ?? []), ...SchoolBackup::ownTables()]))) {
                $this->error(DatabaseDump::moveAway($left));

                return $this->unchanged();
            }

            if (($now = $this->holds()) !== null && ! $this->agreed($now)) {
                return $this->unchanged();
            }

            $closed = $this->close();
            if ($now !== null && ! $this->keepWhatIsThere($safety)) {
                return $this->unchanged();
            }

            $this->line('Putting the backup back...');
            $this->putBack($trial, $work);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            $this->half && $safety && $this->goBack($safety, $work);
            if (! $this->half) {
                $this->line('EduTrust holds what it held before.');
            }

            return self::FAILURE;
        } finally {
            if ($this->half) {
                $this->warn('EduTrust stays closed: its database is not whole, and nobody should work in it.');
                $this->line(WindowsInstaller::say('Put a backup back, this one or another, and it opens again: php artisan edutrust:restore "the address of the file"'));
            } elseif ($closed && ! $byHand && ! ($this->backup->remembered()['restore_unfinished'] ?? false)) {
                Artisan::call('up', ['--no-interaction' => true]);
            }
            File::deleteDirectory($work);
        }

        $this->info('The backup is back in place.');
        if ($this->option('half-update')) {
            $this->noteInTrail($about);

            return self::SUCCESS;
        }
        $byHand && $this->line(WindowsInstaller::say('EduTrust was closed before this began and still is. To open it: php artisan up'));
        $this->afterwards($about);

        return self::SUCCESS;
    }

    /**
     * Read the file through before anything is asked or removed.
     *
     * @return array{0: ?array, 1: ?array<string, int>} what it says about itself, or null when somebody would rather not; and what the trial counted
     */
    private function read(string $file, string $work): array
    {
        $this->line('Reading the backup through...');
        $about = $this->backup->unpack($file, $work, files: true);
        $this->line("Backup of {$about['school']}, made ".Carbon::parse($about['made_at'])->format('d/m/Y H:i').'.');
        if ($about['damaged']) {
            $this->warn(count($about['damaged']).' of the files in it are damaged and are left out: '.implode(', ', $about['damaged']));
        }

        try {
            $back = $this->database->tryOut($work.'/database.sql');
        } catch (CannotTry $e) {
            $this->warn($e->getMessage().' The file itself is whole.');

            return [$about, null];
        }
        $read = 'Read into a database of its own first: '.array_sum($back).' rows in '.count($back).' tables';
        if (! $differs = $this->backup->differences($about, $back)) {
            $this->line($read.', as many as were saved.');

            return [$about, $back];
        }

        // The file is whole. This is for a person to judge, and no reason to
        // leave a school without its only backup.
        $this->line($read.'.');
        $this->warn('Not all is as it was counted when the backup was made. '.implode(' ', $differs));
        $this->line('A row or two is what happens when people are at work while a backup is made. Many rows are not: take another backup if there is one.');

        return $this->said('Type replace to go on all the same') === 'replace' ? [$about, $back] : [null, null];
    }

    private function agreed(array $now): bool
    {
        $say = fn (?int $n) => $n ?? 'an unknown number of';
        $this->warn("The database of this computer holds {$say($now['pupils'])} pupils and {$say($now['payments'])} payments, the last recorded {$now['last']}. They will be replaced.");
        if ($now['unread']) {
            $this->warn('It is damaged. These could not be read: '.implode(', ', $now['unread']).'.');
        }

        return $this->option('replace') || $this->said('Type replace to go on') === 'replace';
    }

    /** @param  array<string, mixed>|null  $safety  the backup made of it, when it could be made */
    private function keepWhatIsThere(?array &$safety): bool
    {
        try {
            $safety = $this->backup->make();
            $this->line("What was there is kept in {$safety['path']}");

            return true;
        } catch (BackupFailed $e) {
            $this->warn('What is there now could not be backed up. '.$e->getMessage());
        }
        if ($this->option('half-update')) {
            return true;
        }

        $this->line('Copying what can still be read, table by table...');
        $kept = $this->backup->rescue();
        $this->line(count($kept['saved'])." tables are kept in {$kept['path']}");
        if ($kept['lost']) {
            $this->warn('These could not be read, or not to the end: '.implode(', ', $kept['lost']).'.');
        }

        // Also with --replace: that was said before anybody knew this.
        return $this->said('Type replace to go on without it') === 'replace';
    }

    private function putBack(?array $trial, string $work): void
    {
        $this->replace($trial, $work.'/database.sql');

        foreach (['public' => 'public', 'private' => 'local'] as $folder => $disk) {
            // The database is whole by now: a photo is no reason to go back.
            if (is_dir("{$work}/files/{$folder}") && ! rescue(fn () => File::copyDirectory("{$work}/files/{$folder}", Storage::disk($disk)->path('')), false)) {
                $this->warn("Not all uploaded files could be put back in ".Storage::disk($disk)->path('').'. They are in the backup, under files/'.$folder.'. Is the disk full?');
            }
        }
        // Settings and rights are remembered between pages.
        rescue(fn () => Artisan::call('cache:clear', ['--no-interaction' => true]));
        Setting::forget();
    }

    /** @param  array<string, int>|null  $trial  what the trial of the same file counted, where one was made */
    private function replace(?array $trial, string $sql): void
    {
        $this->half = true;
        // Read after a power cut, when this command cannot say it any more.
        $this->backup->remember(['restore_unfinished' => true]);

        $this->database->replaceWith($sql);
        $trial === null || $this->backup->sameAsTrial($trial, $this->database->rows());
        // A backup made before an update has to follow it. The one of half an
        // update belongs to the very code that is back by now.
        if (! $this->option('half-update') && Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
            throw new BackupFailed('The database could not be brought up to date: '.trim(Artisan::output()));
        }

        $this->backup->remember(['restore_unfinished' => false]);
        $this->half = false;
    }

    /** It broke off with the database emptied: what was there goes in again. */
    private function goBack(array $safety, string $work): void
    {
        $this->line('Putting back what was there...');
        try {
            File::cleanDirectory($work);
            $this->backup->unpack($safety['path'], $work);
            $this->replace(null, $work.'/database.sql');
            $this->info('What was there is back.');
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            $this->line("What was there is kept in {$safety['path']}");
        }
    }

    private function close(): bool
    {
        // Drawn now: the page cannot ask the database for the school's name later.
        return Artisan::call('down', ['--render' => 'errors::503', '--retry' => 60, '--refresh' => 60, '--no-interaction' => true]) === 0
            || Artisan::call('down', ['--retry' => 60, '--no-interaction' => true]) === 0;
    }

    private function unchanged(): int
    {
        $this->line('Nothing was changed.');

        return self::FAILURE;
    }

    private function noteInTrail(array $about): void
    {
        rescue(fn () => AuditLog::log('backup_restored', null, null, null, ['file' => basename((string) $this->argument('file')), 'made_at' => $about['made_at']]));
    }

    /** What the office has to do by hand once the backup is back. */
    private function afterwards(array $about): void
    {
        $this->noteInTrail($about);

        // A backup from the cloud holds the database only: its files are in
        // the cloud, and come back now.
        if ($about['files_in_cloud'] ?? false) {
            $cloud = app(\App\Services\Backup\CloudCopy::class);
            if ($cloud->configured()) {
                $this->line('Bringing the uploaded files back from the cloud...');
                $done = rescue(fn () => $cloud->bringBack(), ['back' => 0, 'failed' => -1]);
                $this->line("{$done['back']} files brought back.");
                if ($done['failed'] !== 0) {
                    $this->warn('Not all files came back. Run: php artisan edutrust:cloud --bring-back');
                }
            } else {
                $this->warn('This backup holds the database only; its files are in the cloud. Set up the cloud key in .env, then run: php artisan edutrust:cloud --bring-back');
            }
        }

        $receipts = app(PaymentRecorder::class);
        $last = $receipts->lastReceiptNumber();
        $this->line('');
        $this->line('Everything recorded after '.Carbon::parse($about['made_at'])->format('d/m/Y H:i').' has to be recorded again: payments, pupils, marks, expenses.');
        $this->line('The last receipt in the backup is '.($last ?? 'none').'. Receipts given out since then must not have their number used twice.');

        $said = $this->option('last-receipt') ?? $this->said('Number of the last receipt given out (look in the receipt book, or press Enter to leave it)');
        if (preg_match('/(\d+)\s*$/', (string) $said, $m)) {
            $receipts->continueAfter((int) $m[1]);
            $this->info('The next receipt will be '.$receipts->nextReceiptNumber().'.');
        } elseif (trim((string) $said) !== '') {
            $this->warn('That is not a receipt number. Say it again in School Settings, before the next payment is taken.');
        }
    }

    /** An answer, or null where nobody is at the keyboard. */
    private function said(string $question): ?string
    {
        // --no-interaction: nobody answers, so nothing is read. Without this a
        // program that keeps standard input open would wait here for ever.
        if (! $this->input->isInteractive()) {
            $this->line($question.': (not asked: --no-interaction)');

            return null;
        }
        // Looked at once: asked again it would lose the lines still to be read.
        $this->keyboard ??= $this->laravel->runningUnitTests() || stream_isatty(STDIN);
        if (! $this->keyboard) {
            // Started by a program, not by a person. On Windows the question
            // would wait for an answer for ever, with the school closed.
            $this->line($question.':');
            $said = fgets(STDIN);

            return $said === false ? null : trim($said);
        }
        try {
            return $this->ask($question);
        } catch (\Symfony\Component\Console\Exception\MissingInputException) {
            return null;
        }
    }

    /**
     * What the database holds, as far as it can be counted.
     *
     * @return array{pupils: ?int, payments: ?int, last: string, unread: list<string>}|null null for a database with nobody in it
     */
    private function holds(): ?array
    {
        $unread = [];
        $read = function (string $table, \Closure $ask) use (&$unread) {
            if (! Schema::hasTable($table)) {
                return 0;
            }
            try {
                return $ask(DB::table($table));
            } catch (\Throwable) {
                $unread[$table] = $table;

                return null;
            }
        };
        $users = $read('users', fn ($q) => $q->count());
        $pupils = $read('students', fn ($q) => $q->count());
        $payments = $read('payments', fn ($q) => $q->count());
        if ($users === 0 && $pupils === 0 && $payments === 0) {
            return null;
        }
        $last = $read('payments', fn ($q) => $q->max('created_at'));

        return [
            'pupils' => $pupils,
            'payments' => $payments,
            'last' => $last ? Carbon::parse($last)->format('d/m/Y H:i') : (isset($unread['payments']) ? 'at an unknown time' : 'never'),
            'unread' => array_values($unread),
        ];
    }
}
