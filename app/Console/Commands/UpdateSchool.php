<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Updates a school's installation, the way posinnova's innova:update does
 * (posinnova deploy/windows, first real install 2026-12-27): a backup first,
 * the new code from GitHub, new libraries when they changed, the tables, the
 * caches. Nothing is changed when the backup fails.
 *
 * The steps after the new code run in a fresh PHP, so they see that code.
 */
class UpdateSchool extends Command
{
    protected $signature = 'edutrust:update
        {--no-backup : Skip the backup (only with another backup at hand)}
        {--no-pull : Do not get new code (it was copied by hand, or the setup has just put it there)}';

    protected $description = 'Update this school\'s EduTrust to the latest version';

    public function handle(): int
    {
        $this->newLine();
        $this->line('  <options=bold>EduTrust</> update');
        $this->newLine();

        if (! $this->option('no-backup')) {
            $this->output->write('  Backing up the school ... ');
            $b = $this->proc([PHP_BINARY, 'artisan', 'edutrust:backup', '--no-ansi'], 3600);
            if (! $b->isSuccessful()) {
                $this->line('<fg=red>FAILED</>');
                $this->line('  '.trim($b->getErrorOutput() ?: $b->getOutput()));
                $this->error('  The backup failed, so nothing was updated. Run with --no-backup only if you have another backup.');

                return self::FAILURE;
            }
            $this->line('<fg=green>done</>');
        }

        $lockBefore = $this->hashOf(base_path('composer.lock'));

        if (! $this->option('no-pull')) {
            if (! is_dir(base_path('.git'))) {
                $this->error('  This folder was not cloned with git: copy the new code by hand, then run: php artisan edutrust:update --no-pull');

                return self::FAILURE;
            }
            $this->output->write('  Getting the new code ... ');
            $git = $this->proc(['git', 'pull', '--ff-only']);
            if (! $git->isSuccessful()) {
                $this->line('<fg=red>FAILED</>');
                $this->line('  '.trim($git->getErrorOutput() ?: $git->getOutput()));
                $this->line('  (If files were changed on this computer, "git status" shows which.)');

                return self::FAILURE;
            }
            $this->line('<fg=green>done</>');
        }

        if ($this->hashOf(base_path('composer.lock')) !== $lockBefore || ! is_file(base_path('vendor/autoload.php'))) {
            $this->output->write('  Installing new libraries ... ');
            $composer = $this->composer();
            if ($composer === null) {
                $this->line('<fg=red>FAILED</>');
                $this->error('  Composer is needed: install it, then run "composer install --no-dev" in this folder and this command again with --no-pull.');

                return self::FAILURE;
            }
            $c = $this->proc(array_merge($composer, ['install', '--no-dev', '--no-interaction', '--optimize-autoloader']), 1800);
            $this->line($c->isSuccessful() ? '<fg=green>done</>' : '<fg=red>FAILED</>');
            if (! $c->isSuccessful()) {
                $this->line('  '.trim($c->getErrorOutput()));

                return self::FAILURE;
            }
        }

        $this->output->write('  Updating the tables ... ');
        $this->proc([PHP_BINARY, 'artisan', 'down', '--retry=60']);
        $m = $this->proc([PHP_BINARY, '-d', 'memory_limit=1024M', 'artisan', 'migrate', '--force', '--no-ansi'], 1800);
        $this->line($m->isSuccessful() ? '<fg=green>done</>' : '<fg=red>FAILED</>');
        if (! $m->isSuccessful()) {
            $this->line('  '.trim($m->getErrorOutput() ?: $m->getOutput()));
            $this->line('  EduTrust stays closed. Put it right and run this again, or put the backup back with edutrust:restore.');

            return self::FAILURE;
        }

        $cached = file_exists(base_path('bootstrap/cache/config.php'));
        $this->proc([PHP_BINARY, 'artisan', 'optimize:clear']);
        if ($cached) {
            $this->proc([PHP_BINARY, 'artisan', 'config:cache']);
        }
        if (! file_exists(public_path('storage'))) {
            $this->proc([PHP_BINARY, 'artisan', 'storage:link']);
        }
        $this->proc([PHP_BINARY, 'artisan', 'up']);

        $this->newLine();
        $this->info('  Up to date.');
        $this->newLine();

        return self::SUCCESS;
    }

    /** @param  list<string>  $command */
    private function proc(array $command, int $timeout = 600): Process
    {
        $p = new Process($command, base_path(), null, null, $timeout);
        $p->run();

        return $p;
    }

    private function hashOf(string $file): ?string
    {
        return is_file($file) ? md5_file($file) : null;
    }

    /**
     * Composer as a command line: composer itself, or composer.phar beside PHP
     * (where the Windows setup puts it).
     *
     * @return list<string>|null
     */
    private function composer(): ?array
    {
        $phar = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'composer.phar';
        if (is_file($phar)) {
            return [PHP_BINARY, '-d', 'memory_limit=-1', $phar];
        }
        $found = (new ExecutableFinder)->find('composer');

        return $found ? [$found] : null;
    }
}
