<?php

namespace App\Support;

/**
 * A server set up by install/windows. PHP is not on its path, its database is
 * a Windows service and there is no XAMPP, so whatever EduTrust tells people
 * to type or to open has to be said another way there.
 *
 * It is known by the note the installer leaves beside the programs, which is
 * found from MYSQL_BIN: <folder>/programs/mysql/bin. The database is not asked.
 */
class WindowsInstaller
{
    /** The folder it installed into, or null on any other server. */
    public static function folder(): ?string
    {
        $folder = dirname((string) config('backup.mysql_bin'), 3);

        return PHP_OS_FAMILY === 'Windows' && is_file($folder.'/config/install.json') ? str_replace('/', '\\', $folder) : null;
    }

    /** A trial has no services and no scheduler, and answers one computer only. */
    public static function isTrial(): bool
    {
        $folder = self::folder();

        return $folder !== null && (json_decode((string) @file_get_contents($folder.'/config/install.json'), true)['trial'] ?? false) === true;
    }

    /** What starts EduTrust's own commands here. */
    public static function artisan(): string
    {
        $folder = self::folder();

        return match (true) {
            $folder === null => 'php artisan',
            str_contains($folder, ' ') => '& "'.$folder.'\\edutrust"',
            default => $folder.'\\edutrust',
        };
    }

    /** A text that names a command, as it has to be typed on this server. */
    public static function say(string $text): string
    {
        return str_replace('php artisan', self::artisan(), $text);
    }

    /** The line that runs the installer again, which puts right what is missing. */
    public static function command(): string
    {
        return 'powershell -ExecutionPolicy Bypass -File "'.base_path('install\\windows\\Install-EduTrust.ps1').'" -Folder "'.self::folder().'"'
            .(self::isTrial() ? ' -Trial' : '');
    }
}
