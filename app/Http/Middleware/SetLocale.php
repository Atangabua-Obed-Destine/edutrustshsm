<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    /** The language last chosen on this computer; not secret, so not encrypted (bootstrap/app.php). */
    public const COOKIE = 'edutrust_lang';

    /** The language chosen in this session, else the last one chosen on this computer, else the school's. */
    public static function speak(Request $request): void
    {
        $chosen = [$request->hasSession() ? $request->session()->get('locale') : null, $request->cookies->get(self::COOKIE), config('app.locale')];
        foreach ($chosen as $locale) {
            if (in_array($locale, ['en', 'fr'], true)) {
                App::setLocale($locale);

                return;
            }
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        self::speak($request);

        // A nursery and primary school has pupils and a head teacher, not
        // students and a principal. When the school runs only that level,
        // its word list applies on top of the usual one, in either language;
        // a secondary school keeps its own words.
        try {
            $loader = app('translator')->getLoader();
            if ($loader instanceof \App\Support\LevelFileLoader && \App\Support\LevelContext::options() === ['nursery_primary']) {
                $loader->addOverridePath(lang_path('nursery-primary'));
            }
        } catch (\Throwable) {
            // No settings table yet (a fresh install): nothing to adjust.
        }

        return $next($request);
    }
}
