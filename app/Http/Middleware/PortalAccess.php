<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A parent whose portal access the school withdraws is out at once, not when
 * they next log in: the dashboard, payments and notices stayed open to a
 * browser already logged in (round 4).
 */
class PortalAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('guardians')->user()?->portal_access) {
            return $next($request);
        }

        Auth::guard('guardians')->logout();

        return redirect()->route('parent.login')
            ->withErrors(['email' => __('Portal access for this account has been withdrawn.')]);
    }
}
