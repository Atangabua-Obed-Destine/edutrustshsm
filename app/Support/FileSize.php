<?php

namespace App\Support;

/**
 * The size of a file, for somebody to read: 27 KB, 1.4 GB.
 *
 * Laravel's own Number::fileSize() needs PHP's intl extension, which XAMPP
 * leaves off and Ubuntu does not install: the backup was made and then
 * reported as failed, and the Backups screen did not open.
 */
class FileSize
{
    public static function of(int|float $bytes, int $decimals = 1): string
    {
        $french = app()->getLocale() === 'fr';
        $units = $french ? ['o', 'Ko', 'Mo', 'Go', 'To'] : ['B', 'KB', 'MB', 'GB', 'TB'];

        $size = max(0, (float) $bytes);
        $unit = 0;
        // 1023.96 KB would round to "1,024.0 KB".
        while ($unit < count($units) - 1 && round($size, $decimals) >= 1024) {
            $size /= 1024;
            $unit++;
        }

        return number_format($size, $unit === 0 ? 0 : $decimals, $french ? ',' : '.', $french ? ' ' : ',').' '.$units[$unit];
    }
}
