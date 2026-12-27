<?php

namespace App\Http\Middleware;

use App\Support\Passwords;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whether the account behind the session may still go on, asked on every
 * page. Two rules about passwords (round 4, P2):
 *
 *  - a password changed anywhere closes the sessions opened with the old one,
 *    or whoever knew it stays in;
 *  - an account whose password was given by somebody else goes no further
 *    until its owner has chosen their own.
 */
class OwnPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        [$name, $login, $page] = match (true) {
            $request->is('parent', 'parent/*') => ['guardians', 'parent.login', 'parent.password'],
            $request->is('apply', 'apply/*') => ['applicant', 'apply.login', 'apply.password'],
            default => ['web', 'login', 'account.show'],
        };
        $guard = Auth::guard($name);
        // Staff seeing the portal as a parent (StaffAsParent) are not that parent:
        // a password the parent changes, or has yet to choose, is not theirs to meet.
        if (! $request->hasSession() || ! $guard->check() || ($name === 'guardians' && \App\Support\StaffAsParent::active())) {
            return $next($request);
        }

        $account = $guard->user();
        // A deactivated member of staff is out at the next page, whichever it is.
        if ($name === 'web' && ! $account->is_active) {
            $guard->logout();
            $request->session()->invalidate();
            abort(403, __('This account has been deactivated.'));
        }
        $key = Passwords::sessionKey($name, $account);
        $mark = Passwords::mark($account);
        if ($request->session()->get($key, $mark) !== $mark) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $why = __('The password of this account was changed. Sign in with the new one.');

            return $request->expectsJson() ? response()->json(['message' => $why], 401)
                : redirect()->route($login)->withErrors(['email' => $why]);
        }
        $request->session()->put($key, $mark);

        if ($account->must_change_password && ! $request->routeIs($page, 'parent.password.update', 'account.password', 'logout', 'parent.logout', 'lang.switch', 'admin.keep-alive')) {
            $why = __('Choose your own password first.');

            return $request->expectsJson() ? response()->json(['message' => $why], 403) : redirect()->route($page);
        }

        return $next($request);
    }
}
