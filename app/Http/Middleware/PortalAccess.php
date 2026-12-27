<?php

namespace App\Http\Middleware;

use App\Support\StaffAsParent;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A parent whose portal access the school withdraws is out at once, not when
 * they next log in: the dashboard, payments and notices stayed open to a
 * browser already logged in (round 4).
 *
 * A member of staff seeing the portal as a parent (StaffAsParent) may look at
 * a parent who cannot sign in yet, and only looks.
 */
class PortalAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (StaffAsParent::active()) {
            if (! StaffAsParent::staff()) {
                StaffAsParent::end($request);

                return redirect()->route('parent.login');
            }
            if (! $request->isMethodSafe()) {
                $why = __('You are seeing the portal as this parent: nothing can be sent or changed in their name.');

                return $request->expectsJson() ? response()->json(['message' => $why], 403) : back()->with('error', $why);
            }

            return $next($request);
        }

        if (Auth::guard('guardians')->user()?->portal_access) {
            return $next($request);
        }

        Auth::guard('guardians')->logout();

        return redirect()->route('parent.login')
            ->withErrors(['email' => __('Portal access for this account has been withdrawn.')]);
    }
}
