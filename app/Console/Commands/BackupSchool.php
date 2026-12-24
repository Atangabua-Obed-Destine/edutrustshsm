<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupFailed;
use App\Services\Backup\CannotTry;
use App\Services\Backup\SchoolBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

/**
 * Makes the school's backup (round 4 review, P1). The scheduler calls it every
 * hour with --if-due, because an office computer is off at night: whatever the
 * hour it is switched on, the day's backup is made.
 */
class BackupSchool extends Command
{
    protected $signature = 'edutrust:backup
        {--if-due : Only when the day\'s backup is still to be made or copied}
        {--test : Also read the newest backup back and count what came}';

    protected $description = 'Back up the database and the uploaded files, and copy them to the second folder';

    public function handle(SchoolBackup $backup): int
    {
        try {
            if (! $this->option('if-due') || $backup->due()) {
                $made = $backup->make();
                $this->info("{$made['name']} (".Number::fileSize($made['size'], 1).')');
            } elseif ($backup->copyDue()) {
                $backup->copy();
            } else {
                $this->line('The backup of today is made.');
            }

            if ($this->option('test') || ($this->option('if-due') && $backup->tryDue())) {
                try {
                    $back = $backup->tryOut($backup->last());
                    $this->info("Read back: {$back['tables']} tables, {$back['rows']} rows".($back['differs'] ? '. '.implode(' ', $back['differs']) : ', as many as were saved.'));
                } catch (CannotTry $e) {
                    $this->warn($e->getMessage());
                }
            }
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($said = $backup->remembered()['copy_error'] ?? null) {
            $this->warn($said);
        }

        return self::SUCCESS;
    }
}
