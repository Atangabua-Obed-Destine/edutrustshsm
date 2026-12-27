<?php

namespace App\Http\Middleware;

use App\Services\Licence;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Without a licence the school can sign in and read everything, and nothing
 * can be added or changed. Everything that is not a plain page is an
 * operation, except the few named in config('licence.open'): a new screen is
 * refused until somebody decides otherwise, never the other way round.
 */
class LicenceKeeps
{
    public function handle(Request $request, Closure $next): Response
    {
        $why = $request->isMethodSafe() ? null : self::refuses($request);
        if ($why === null) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => $why, 'errors' => ['licence' => [$why]]], 423);
        }
        // What was typed is kept, but never a password.
        $typed = array_filter($request->input(), fn ($key) => ! str_contains((string) $key, 'password'), ARRAY_FILTER_USE_KEY);

        return redirect()->back()->withInput($typed)->with('error', $why);
    }

    /** The latest day known is written after the page has gone out. */
    public function terminate(Request $request, Response $response): void
    {
        rescue(fn () => Schema::hasTable('licence_state') ? app(Licence::class)->seeToday() : null, null, false);
    }

    /** Why this is refused, in words for whoever sent it; null when it is not. */
    private static function refuses(Request $request): ?string
    {
        $route = $request->route();
        // The sign-in form of the staff is sent to an address without a name.
        if (! $route || $request->is('login') || $route->named(...(array) config('licence.open'))) {
            return null;
        }
        $licence = app(Licence::class);
        // Parents and applicants are told what they can do, not what the school owes.
        $family = $request->is('parent', 'parent/*', 'apply', 'apply/*');
        $closed = __('Nothing can be sent to the school from here at the moment. Please contact the school.');

        if ($licence->readOnly()) {
            return $family ? $closed : __('Not saved: the licence of this school has run out, so everything can be read but nothing can be added or changed. An administrator can enter a new code on the Licence page.');
        }
        foreach ((array) config('licence.items') as $key => $item) {
            if ($route->named(...$item['routes']) && ! $licence->has($key)) {
                return $family ? $closed : __('":part" is not in the licence of this school, so it can only be read. Ask EduTrust to add it.', ['part' => __($item['name'])]);
            }
        }

        return null;
    }
}
