<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Can the project's secrets be downloaded over the network?
 *
 * EduTrust is often installed in a web folder (C:\xampp\htdocs\edutrust) and
 * reached as http://server/edutrust/public. Without the root .htaccess, the
 * same server then also hands out http://server/edutrust/.env (database
 * password, app key), .git and the logs. This asks the server for them, the
 * way anyone on the network could, and reports which answered. What they
 * contain is never kept or shown.
 */
class SecretExposure
{
    private const PROBES = ['.env', '.git/HEAD', 'storage/logs/laravel.log'];

    /**
     * @param  string  $appUrl  the address the school types, e.g. http://192.168.1.10/edutrust/public
     * @return array{checked: bool, exposed: list<string>}
     */
    public static function check(string $appUrl): array
    {
        $appUrl = rtrim($appUrl, '/');
        if ($appUrl === '') {
            return ['checked' => false, 'exposed' => []];
        }

        // The project folder: one level above public/ when the address ends in /public.
        $roots = [$appUrl];
        if (str_ends_with($appUrl, '/public')) {
            $roots[] = substr($appUrl, 0, -strlen('/public'));
        }

        $checked = false;
        $exposed = [];
        foreach (array_unique($roots) as $root) {
            foreach (self::PROBES as $probe) {
                $url = $root.'/'.$probe;
                try {
                    $response = Http::timeout(3)->withoutRedirecting()->get($url);
                } catch (Throwable) {
                    continue;
                }
                $checked = true;
                if ($response->status() === 200 && self::looksLike($probe, (string) $response->body())) {
                    $exposed[] = $url;
                }
            }
        }

        return ['checked' => $checked, 'exposed' => $exposed];
    }

    /** A 200 that is really the file, not a page answering every address. */
    private static function looksLike(string $probe, string $body): bool
    {
        return match ($probe) {
            '.env' => str_contains($body, 'APP_KEY') || str_contains($body, 'DB_PASSWORD'),
            '.git/HEAD' => str_starts_with(trim($body), 'ref:') || (bool) preg_match('/^[0-9a-f]{40}$/', trim($body)),
            default => ! str_contains(strtolower(substr($body, 0, 200)), '<html'),
        };
    }
}
