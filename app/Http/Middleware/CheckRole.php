<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        // The app icon and old bookmarks lead to the dashboard: whoever has
        // none begins on their own first screen.
        $home = $request->routeIs('admin.dashboard') ? $request->user()?->homeRoute() : null;
        if ($home !== null && $home !== 'admin.dashboard') {
            return redirect()->route($home);
        }

        // Any role the person holds opens the section; what they may do
        // inside it is each screen's own permission check. A role the school
        // made itself opens the screens ticked for it (round 4, P6).
        if (! $request->user() || ! \App\Support\ScreenAccess::roleOpens($request->user(), $request->route(), $roles)) {
            abort(403, 'Unauthorized access.');
        }

        // Deactivation used to be checked only at login, so a live session
        // outlasted it. Now it ends at the next request.
        if (! $request->user()->is_active) {
            auth()->logout();
            $request->session()->invalidate();
            abort(403, __('This account has been deactivated.'));
        }

        return $next($request);
    }
}
