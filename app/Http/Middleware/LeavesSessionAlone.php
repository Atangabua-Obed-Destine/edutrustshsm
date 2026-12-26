<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\NullSessionHandler;
use Symfony\Component\HttpFoundation\Response;

/**
 * For what a page asks by itself, every half minute, with nobody there.
 *
 * Each request renews the sign-in, so a computer left alone would never be
 * signed out while the activity bubble polls. It would also use up a "Saved"
 * message meant for the page about to open. Such a request reads the session
 * and writes nothing back.
 */
class LeavesSessionAlone
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->hasSession()) {
            $request->session()->setHandler(new NullSessionHandler);
        }

        return $response;
    }
}
