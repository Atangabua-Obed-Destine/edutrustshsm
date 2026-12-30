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
 *
 * Some computers start the reporting commands themselves, each from a task of
 * its own, and never `schedule:run`, which would send fee reminders and apply
 * fines too. The hourly delivery leaves a mark of its own for them, for the
 * reporting page only: backups and everything else still need the scheduler, so
 * state() goes on answering for that alone.
 *
 * A technician runs the same commands by hand. So reporting() says "running"
 * only for what has come back in its own time, the scheduler within minutes and
 * the delivery an hour later: a school where nothing is set up must not look
 * fine because somebody tried it once.
 */
class SchedulerPulse
{
    /** Minutes without a run before the scheduler counts as stopped. */
    public const STALE_AFTER_MINUTES = 10;

    /** The same for the reporting commands started from their own tasks: delivery is hourly. */
    public const TASKS_STALE_AFTER_MINUTES = 130;

    /** The one of those that tells: it comes every hour, the others once a day. */
    private const HOURLY = 'edutrustpay:flush';

    /** An hour, give or take the minutes a busy computer needs. */
    private const AN_HOUR_IN_MINUTES = [55, 65];

    /** How long what has come regularly is still believed after a night, a weekend or a week without power. */
    private const BELIEVED_FOR_DAYS = 7;

    public static function path(): string
    {
        return storage_path('app/edutrustpay-scheduler-pulse'.self::underTest());
    }

    public static function tasksPath(): string
    {
        return storage_path('app/edutrustpay-tasks-pulse'.self::underTest());
    }

    /**
     * Tests start the delivery themselves, under a moved clock: their marks must
     * not reach this computer's own, nor another test process running alongside.
     */
    private static function underTest(): string
    {
        return app()->runningUnitTests() ? '-test'.(\Illuminate\Support\Facades\ParallelTesting::token() ?: '0') : '';
    }

    /**
     * Called for every command this system starts.
     *
     * The delivery counts only when it was not started from a web page, or
     * pressing "Send reports now" would look like a scheduler; and not when the
     * scheduler has just run, since it is then the one that started it.
     */
    public static function commandStarting(?string $command, bool $fromAWebPage): void
    {
        if ($command === 'schedule:run') {
            self::beat();
        } elseif (! $fromAWebPage && $command === self::HOURLY && self::state() !== 'running') {
            self::mark(self::tasksPath(), ...self::AN_HOUR_IN_MINUTES);
        }
    }

    public static function beat(): void
    {
        self::mark(self::path(), 0.5, self::STALE_AFTER_MINUTES);
    }

    /** Write down that it came now, and whether that is as long after the last time as it should be. */
    private static function mark(string $path, float $atLeast, float $atMost): void
    {
        [$last, $regular] = self::marksIn($path);
        $minutes = $last?->diffInMinutes(now());

        if ($minutes !== null && $minutes >= $atLeast && $minutes <= $atMost) {
            $regular = now();
        }

        @file_put_contents($path, now()->getTimestamp().' '.($regular?->getTimestamp() ?? 0));
    }

    public static function lastSeen(): ?Carbon
    {
        return self::marksIn(self::path())[0];
    }

    /** @return array{?Carbon, ?Carbon} when it last came, and when it last came in its own time */
    private static function marksIn(string $path): array
    {
        if (! is_file($path)) {
            return [null, null];
        }

        $times = array_map('intval', explode(' ', trim((string) @file_get_contents($path))));
        // Earlier versions wrote the first time only, and every minute for the scheduler.
        $times[1] ??= $path === self::path() ? $times[0] : 0;

        return array_map(fn (int $time) => $time > 0 ? Carbon::createFromTimestamp($time) : null, array_slice($times, 0, 2));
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
     * 'once' is in between: something started them a moment ago, and it is not
     * known yet whether it will come back.
     *
     * @return array{state: 'running'|'stopped'|'once'|'never', by: 'scheduler'|'tasks', seen: ?Carbon}
     */
    public static function reporting(): array
    {
        $scheduler = self::regularity('scheduler', self::path(), self::STALE_AFTER_MINUTES);
        $tasks = self::regularity('tasks', self::tasksPath(), self::TASKS_STALE_AFTER_MINUTES);

        // What runs, else what used to run and stopped, else what was tried once.
        $says = fn (array $one) => [array_search($one['state'], ['never', 'once', 'stopped', 'running'], true), $one['seen']?->getTimestamp() ?? 0];

        return $says($tasks) > $says($scheduler) ? $tasks : $scheduler;
    }

    /** @return array{state: 'running'|'stopped'|'once'|'never', by: string, seen: ?Carbon} */
    private static function regularity(string $by, string $path, int $staleAfter): array
    {
        [$last, $regular] = self::marksIn($path);

        $state = match (true) {
            $last?->gt(now()->subMinutes($staleAfter)) => $regular?->gt(now()->subDays(self::BELIEVED_FOR_DAYS)) ? 'running' : 'once',
            $regular !== null => 'stopped',
            // Started by hand some time ago, and by nothing since.
            default => 'never',
        };

        return ['state' => $state, 'by' => $by, 'seen' => $state === 'never' ? null : $last];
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
