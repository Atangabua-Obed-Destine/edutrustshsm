<?php

namespace App\Services\EdutrustPay;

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
 *
 * Some computers start the reporting commands themselves, each from a task of
 * its own, and never `schedule:run`, which would send fee reminders and apply
 * fines too. Those commands leave a mark of their own, for the reporting page
 * only: backups and everything else still need the scheduler, so state() goes
 * on answering for that alone.
 */
class SchedulerPulse
{
    /** Minutes without a run before the scheduler counts as stopped. */
    public const STALE_AFTER_MINUTES = 10;

    /** The same for the reporting commands started from their own tasks: delivery is hourly. */
    public const TASKS_STALE_AFTER_MINUTES = 130;

    /** The commands a computer may start from a task each. */
    private const TASKS = ['edutrustpay:flush', 'edutrustpay:heartbeat', 'edutrustpay:report', 'edutrustpay:daybook', 'edutrustpay:budget-sheet'];

    public static function path(): string
    {
        return storage_path('app/edutrustpay-scheduler-pulse');
    }

    public static function tasksPath(): string
    {
        return storage_path('app/edutrustpay-tasks-pulse');
    }

    /**
     * Called for every command this system starts.
     *
     * A reporting command counts only when it was not started from a web page,
     * or pressing "Send reports now" would look like a scheduler; and not when
     * the scheduler has just run, since it is then the one that started it.
     */
    public static function commandStarting(?string $command, bool $fromAWebPage): void
    {
        if ($command === 'schedule:run') {
            self::beat();
        } elseif (! $fromAWebPage && in_array($command, self::TASKS, true) && self::state() !== 'running') {
            @file_put_contents(self::tasksPath(), (string) time());
        }
    }

    public static function beat(): void
    {
        @file_put_contents(self::path(), (string) time());
    }

    public static function lastSeen(): ?Carbon
    {
        return self::markIn(self::path());
    }

    private static function markIn(string $path): ?Carbon
    {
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
     * Whether reports go out on their own from this computer, and by what:
     * the scheduler, or tasks that start the reporting commands themselves.
     *
     * @return array{state: 'running'|'stopped'|'never', by: 'scheduler'|'tasks', seen: ?Carbon}
     */
    public static function reporting(): array
    {
        $scheduler = ['state' => self::state(), 'by' => 'scheduler', 'seen' => self::lastSeen()];
        $tasks = self::markIn(self::tasksPath());

        if ($scheduler['state'] === 'running' || $tasks === null) {
            return $scheduler;
        }

        if ($tasks->gt(now()->subMinutes(self::TASKS_STALE_AFTER_MINUTES))) {
            return ['state' => 'running', 'by' => 'tasks', 'seen' => $tasks];
        }

        return $scheduler['seen']?->gt($tasks) ? $scheduler : ['state' => 'stopped', 'by' => 'tasks', 'seen' => $tasks];
    }

    /**
     * How to start the scheduler on this computer, with its real paths.
     *
     * @return array{windows: bool, command: string}
     */
    public static function setup(): array
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $php = self::phpPath($windows);
        $base = base_path();

        return [
            'windows' => $windows,
            'command' => $windows
                ? 'schtasks /Create /SC MINUTE /MO 1 /RU SYSTEM /TN "EdutrustPay scheduler ('.basename($base).')" /TR "\"'.$php.'\" \"'.$base.'\\artisan\" schedule:run"'
                : '* * * * * cd '.$base.' && '.$php.' artisan schedule:run >> /dev/null 2>&1',
        ];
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
