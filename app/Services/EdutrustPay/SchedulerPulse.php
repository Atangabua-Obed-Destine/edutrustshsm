<?php

namespace App\Services\EdutrustPay;

use App\Support\WindowsInstaller;
use Carbon\Carbon;

/**
 * Whether the scheduler is actually running on this computer.
 *
 * Reports are built and delivered by scheduled jobs, and the scheduler only
 * runs if the server has been told to start it every minute (cron on Linux,
 * Task Scheduler on Windows). When nobody has done that, nothing fails and
 * nothing is logged: the institution simply never reports, and from the
 * console it looks like a school that went quiet.
 *
 * So every `schedule:run` leaves a timestamp in a small file, and the
 * EdutrustPay settings screen reads it back. A file rather than the cache, so
 * the answer does not depend on which cache driver this install uses.
 */
class SchedulerPulse
{
    /** Minutes without a run before the scheduler counts as stopped. */
    public const STALE_AFTER_MINUTES = 10;

    public static function path(): string
    {
        return storage_path('app/edutrustpay-scheduler-pulse');
    }

    public static function beat(): void
    {
        @file_put_contents(self::path(), (string) time());
    }

    public static function lastSeen(): ?Carbon
    {
        $path = self::path();

        if (! is_file($path)) {
            return null;
        }

        $time = (int) trim((string) @file_get_contents($path));

        return $time > 0 ? Carbon::createFromTimestamp($time) : null;
    }

    /**
     * @return 'running'|'stopped'|'never'
     */
    public static function state(): string
    {
        $seen = self::lastSeen();

        if ($seen === null) {
            return 'never';
        }

        return $seen->gt(now()->subMinutes(self::STALE_AFTER_MINUTES)) ? 'running' : 'stopped';
    }

    /**
     * How to start the scheduler on this computer, with its real paths.
     *
     * @return array{windows: bool, command: string, trial?: bool}
     */
    public static function setup(): array
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $php = self::phpPath($windows);
        $base = base_path();

        // Set up by install/windows: it has a task of its own, under an account
        // that may do little. Running the installer again puts that one right.
        // A trial never has one, so there is no command that would start it.
        if (WindowsInstaller::folder() !== null) {
            return ['windows' => true, 'command' => WindowsInstaller::command(), 'trial' => WindowsInstaller::isTrial()];
        }

        return [
            'windows' => $windows,
            'command' => $windows
                ? self::windowsCommand()
                : '* * * * * cd '.$base.' && '.$php.' artisan schedule:run >> /dev/null 2>&1',
        ];
    }

    /**
     * The Windows Task Scheduler line that runs `schedule:run` every minute, as
     * SYSTEM, with this computer's PHP and folder. Typed in Command Prompt
     * opened as administrator.
     */
    public static function windowsCommand(): string
    {
        $base = base_path();
        $php = self::phpPath(true);

        // A computer set up by install/windows/setup.ps1 already has its task: the same name puts it right, never a second one.
        $name = basename(dirname($base)) === 'www' && is_file(dirname($base, 2).'/php/php.exe')
            ? 'EduTrust every minute'
            : 'EdutrustPay scheduler ('.basename($base).')';

        return 'schtasks /Create /F /SC MINUTE /MO 1 /RU SYSTEM /TN "'.$name.'" /TR "\"'.$php.'\" \"'.$base.'\\artisan\" schedule:run"';
    }

    private static function phpPath(bool $windows): string
    {
        $binary = (string) PHP_BINARY;
        $name = strtolower(basename($binary));

        if ($name === 'php' || $name === 'php.exe') {
            return $binary;
        }

        // On LiteSpeed (lsphp, as on Hostinger) or CGI hosting, PHP_BINARY is
        // the web server's PHP. Cron needs the command-line php, which those
        // hosts install beside it; open_basedir often hides it from is_file(),
        // so for lsphp it is named without looking.
        if ($binary !== '' && preg_match('/^(lsphp|php-cgi)/', $name)) {
            $sibling = dirname($binary).DIRECTORY_SEPARATOR.($windows ? 'php.exe' : 'php');

            if (str_starts_with($name, 'lsphp') || @is_file($sibling)) {
                return $sibling;
            }
        }

        // Under Apache or PHP-FPM, PHP_BINARY is the web server, not php.
        $ini = php_ini_loaded_file();
        $candidate = $ini ? dirname($ini).DIRECTORY_SEPARATOR.($windows ? 'php.exe' : 'php') : null;

        if ($candidate && is_file($candidate)) {
            return $candidate;
        }

        return $windows ? 'php.exe' : 'php';
    }
}
