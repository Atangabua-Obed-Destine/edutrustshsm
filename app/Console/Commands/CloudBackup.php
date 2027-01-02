<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupFailed;
use App\Services\Backup\CloudCopy;
use App\Support\FileSize;
use Illuminate\Console\Command;

/**
 * The school's area in the cloud (2027-01-02). The scheduler runs it every
 * quarter of an hour: it sends the database backups that wait for the
 * internet, and the uploaded files the cloud does not have yet.
 *
 * By hand, on a computer that is to take over from one that was lost:
 *   edutrust:cloud --list               the database backups in the cloud
 *   edutrust:cloud --download=latest    bring one down, then edutrust:restore it
 *   edutrust:cloud --bring-back         the uploaded files, into their folders
 */
class CloudBackup extends Command
{
    protected $signature = 'edutrust:cloud
        {--check : Put a small file in the cloud and read it back}
        {--list : The database backups in the cloud}
        {--download= : Bring a database backup down (a name, or "latest")}
        {--bring-back : Put back every uploaded file this computer does not have}
        {--seconds= : Seconds a run may spend sending files}';

    protected $description = 'Send the backups and the uploaded files to the school\'s area in the cloud, or bring them back';

    public function handle(CloudCopy $cloud): int
    {
        if (! $cloud->configured()) {
            $this->line('The cloud is not set up on this computer (CLOUD_BACKUP_* in .env). Nothing to do.');

            return self::SUCCESS;
        }

        if ($this->option('check')) {
            $why = $cloud->check();
            $why ? $this->error($why) : $this->info("The cloud answers: {$cloud->area()}");

            return $why ? self::FAILURE : self::SUCCESS;
        }

        if ($this->option('list')) {
            $all = $cloud->backups();
            $all->isEmpty() ? $this->line('The cloud holds no backup of this school yet.')
                : $this->table(['Name', 'Made', 'Size'], $all->map(fn ($b) => [$b['name'], $b['at']->format('d/m/Y H:i'), FileSize::of($b['size'])])->all());

            return self::SUCCESS;
        }

        if ($name = $this->option('download')) {
            try {
                $path = $cloud->download($name);
            } catch (BackupFailed $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info("Brought down: {$path}");
            $this->line('Put it back with: php artisan edutrust:restore "'.$path.'"  (the uploaded files come back with it)');

            return self::SUCCESS;
        }

        if ($this->option('bring-back')) {
            $done = $cloud->bringBack(function (int $back, int $failed) {
                if (($back + $failed) % 200 === 0) {
                    $this->line("{$back} files back...");
                }
            });
            $this->info("{$done['back']} files brought back from the cloud.");
            if ($done['failed']) {
                $this->warn("{$done['failed']} could not be brought back. Run this again.");
            }

            return $done['failed'] ? self::FAILURE : self::SUCCESS;
        }

        $done = $cloud->send($this->option('seconds') !== null ? (int) $this->option('seconds') : null);
        $this->line("Sent: {$done['backups']} backups, {$done['files']} files".($done['left'] ? ", {$done['left']} files still to go" : '').'.');
        if ($done['error']) {
            $this->warn($done['error']);
        }

        return self::SUCCESS;
    }
}
