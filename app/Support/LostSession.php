<?php

namespace App\Support;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A form that arrives after its sign-in has gone (round 4, P14): signed out
 * in another window, or the session ran out. The page said "419" and a whole
 * sheet of marks was lost. The page now holds what was typed, and sends it
 * again once the person has signed in.
 */
class LostSession
{
    /** The answer to a form whose token no longer counts, or null for the plain 419 page. */
    public static function respond(Request $request): ?Response
    {
        // This failure comes before the language is chosen.
        app(SetLocale::class)->handle($request, fn () => response(''));

        if ($request->expectsJson()) {
            return response()->json(['message' => __('Your sign-in ran out and nothing was saved. Sign in again in another window, then press the button again.')], 419);
        }

        $typed = $request->except('_token');
        $secret = array_filter(array_keys(Arr::dot($typed)), fn ($name) => Str::contains($name, ['password', 'secret'], true));

        // Written on a page, a password can be read by the next person at the
        // computer: that form is opened again without it.
        if ($secret !== []) {
            return redirect()->to(url()->previous())->withInput(Arr::except($typed, $secret))
                ->withErrors(['email' => __('The page had been open too long and nothing was sent. Please try again.')]);
        }

        if (! self::sentFromHere($request) || Arr::except($typed, ['_method']) === []) {
            return null;
        }
        [$guard, $portal, $login] = self::portal($request);

        return response()->view('errors.lost', [
            'fields' => self::fields(Arr::except($typed, array_keys($request->allFiles()))),
            'hadFiles' => $request->allFiles() !== [],
            'action' => $request->fullUrl(),
            'from' => self::cameFrom($request),
            'name' => self::name($guard),
            'login' => route($login),
            'standing' => route('session.standing', ['portal' => $portal]),
        ], 419);
    }

    /** Who is signed in now, for the page to ask before it sends again. */
    public static function standing(Request $request): array
    {
        $guard = match ($request->query('portal')) {
            'parent' => 'guardians',
            'apply' => 'applicant',
            default => 'web',
        };

        return ['name' => self::name($guard), 'token' => csrf_token()];
    }

    /**
     * Whether the form was sent from one of our own pages. A form from
     * another site must not come back as ours with a button to press.
     * Browsers say so themselves; over plain http they only name the origin.
     */
    private static function sentFromHere(Request $request): bool
    {
        if ($site = $request->headers->get('Sec-Fetch-Site')) {
            return $site === 'same-origin';
        }
        $from = $request->headers->get('Origin') ?: $request->headers->get('Referer');

        return $from !== null && parse_url($from, PHP_URL_HOST) === $request->getHost();
    }

    /**
     * The page a form was filled in on, when it is one of ours. The answer to
     * a form goes back to the page it came from, and the kept page has the
     * address the form was sent to, which cannot be opened.
     */
    public static function cameFrom(Request $request): ?string
    {
        $from = (string) $request->headers->get('Referer');

        return $from !== '' && str_starts_with($from, $request->getSchemeAndHttpHost().'/') ? $from : null;
    }

    /** @return array{0: string, 1: string, 2: string} guard, portal, sign-in route */
    private static function portal(Request $request): array
    {
        return match (true) {
            $request->is('parent', 'parent/*') => ['guardians', 'parent', 'parent.login'],
            $request->is('apply', 'apply/*') => ['applicant', 'apply', 'apply.login'],
            default => ['web', 'staff', 'login'],
        };
    }

    private static function name(string $guard): ?string
    {
        $account = auth($guard)->user();

        return $account ? Passwords::nameOf($account) : null;
    }

    /**
     * What was typed, as the names a form gives its boxes.
     *
     * @return array<string, string>
     */
    private static function fields(array $typed, string $within = ''): array
    {
        $fields = [];
        foreach ($typed as $name => $value) {
            $box = $within === '' ? (string) $name : $within.'['.$name.']';
            is_array($value) ? $fields += self::fields($value, $box) : $fields[$box] = (string) $value;
        }

        return $fields;
    }
}
