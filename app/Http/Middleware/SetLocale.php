<?php

namespace App\Http\Middleware;

use App\Support\HouseWords;
use App\Support\LevelContext;
use App\Support\LevelOfRecord;
use App\Support\ParentContext;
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

        // Nursery and primary have pupils and a head teacher, not students and
        // a principal: their word list applies on top of the usual one, in
        // either language. A school that runs both speaks as the child, class
        // or bill on the page has it, else as the level chosen in the header.
        try {
            if (count(LevelContext::options()) > 1) {
                LevelContext::followRecord($this->levelOf($request));
            }
            HouseWords::tune();
        } catch (\Throwable) {
            // No settings table yet (a fresh install): nothing to adjust.
        }

        return $next($request);
    }

    private function levelOf(Request $request): ?string
    {
        // Choosing the level is about no record.
        if ($request->routeIs('admin.level-context.switch')) {
            return null;
        }

        // Screens of one level only: opened from the menu while the header said
        // Secondary, the nursery sheet found no nursery class at all.
        if ($request->routeIs('admin.nursery.*')) {
            return 'nursery_primary';
        }
        if ($request->routeIs('admin.gce.*', 'admin.streams.*', 'admin.subject-add-drop.*')) {
            return 'secondary';
        }

        return LevelOfRecord::onPage($request)
            // A parent whose children are all in the primary school has pupils.
            ?? ($request->is('parent', 'parent/*') ? LevelOfRecord::ofAll(ParentContext::children()) : null);
    }
}
