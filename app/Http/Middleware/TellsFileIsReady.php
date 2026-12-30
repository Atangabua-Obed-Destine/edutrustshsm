<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Says to the page that the file it asked for has come.
 *
 * A download leaves the page where it is, and the browser tells the page
 * nothing, so the loading screen (partials/going) could not know when to go
 * away. A cookie sent with the file is seen by the page, which removes it.
 */
class TellsFileIsReady
{
    public const COOKIE = 'edutrust_file';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->opensAFile($request, $response)) {
            $response->headers->setCookie(new Cookie(
                self::COOKIE, '1', time() + 120, '/', null, $request->secure(), false, false, Cookie::SAMESITE_LAX
            ));
        }

        return $response;
    }

    private function opensAFile(Request $request, Response $response): bool
    {
        // Asked for by a script or as a picture on the page, not by a press.
        // A browser says so only over https and on this computer.
        if (! in_array($request->headers->get('Sec-Fetch-Dest', 'document'), ['document', 'iframe', 'frame'], true)) {
            return false;
        }

        return str_starts_with(strtolower((string) $response->headers->get('Content-Disposition')), 'attachment')
            || str_starts_with(strtolower((string) $response->headers->get('Content-Type')), 'application/pdf');
    }
}
