<?php

namespace App\Http\Controllers;

use App\Models\SchoolSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The staff portal and the parent portal, each installable as an app of its
 * own, as on paxhitestbed (its StaffPwaController and student PwaController).
 *
 * The staff app's manifest is AppShellController::manifest(), which the
 * desktop shell already used: its id is kept, so a copy installed before goes
 * on working. Its scope is the whole site, because the staff sign-in page is
 * /login, not under /admin. The parent app is /parent and nothing else, and
 * a scope more precise wins: a link into the parent portal opens the parent
 * app, never the staff one.
 *
 * The workers keep no page. Staff screens carry money, marks and personal
 * records, and the parent portal a child's fees and report cards: a stale one
 * from a cache is worse than none. They keep the styles, scripts and the icon,
 * and one page for when there is no connection, which names the school only.
 * Pupils' photos and uploads under /storage are never kept on the device.
 */
class PortalAppController extends Controller
{
    public function parentManifest(): JsonResponse
    {
        $school = SchoolSetting::current();
        $name = $school->school_name ?? 'EduTrust';
        $short = $school?->school_short_name ?: (mb_strlen($name) > 12 ? 'EduTrust' : $name);

        return response()->json([
            'id' => $this->parentScope().'/',
            // "Parents" in the name, so that beside the staff app on one phone the two are told apart.
            'name' => __(':school Parents', ['school' => $name]),
            'short_name' => __(':school Parents', ['school' => $short]),
            'description' => __('The parent portal of :school', ['school' => $name]),
            'start_url' => route('parent.login'),
            'scope' => $this->parentScope(),
            'display' => 'standalone',
            'orientation' => 'portrait',
            'theme_color' => config('pwa.parent_theme_color'),
            'background_color' => config('pwa.background_color'),
            'icons' => self::icons(),
        ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function staffWorker(): Response
    {
        return $this->worker('staff', route('app.offline'), url('/').'/');
    }

    public function parentWorker(): Response
    {
        return $this->worker('parent', route('parent.app.offline'), $this->parentScope());
    }

    public function staffOffline(): View
    {
        return $this->offlinePage('staff');
    }

    public function parentOffline(): View
    {
        return $this->offlinePage('parent');
    }

    private function offlinePage(string $portal): View
    {
        $school = SchoolSetting::current();

        return view('pwa.offline', ['school' => $school, 'name' => $school->school_name ?? 'EduTrust', 'portal' => $portal]);
    }

    /** @return list<array{src: string, sizes: string, type: string, purpose: string}> */
    public static function icons(): array
    {
        return [
            ['src' => route('app.icon', 192), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => route('app.icon', 512), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ];
    }

    /** The parent portal, without a closing slash: its dashboard is /parent itself. */
    public function parentScope(): string
    {
        return rtrim(url('parent'), '/');
    }

    private function worker(string $portal, string $offlineUrl, string $scope): Response
    {
        $body = view('pwa.sw', [
            'portal' => $portal,
            'enabled' => (bool) config('pwa.enabled'),
            'version' => (string) config('pwa.version'),
            'offlineUrl' => $offlineUrl,
            'precache' => [$offlineUrl, route('app.icon', 192)],
        ])->render();

        return response($body, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            // Never held by a proxy or the browser, or the kill switch could not reach a phone that has it.
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            // The parent worker is served from /parent/sw.js; without this it may
            // only take /parent/, which leaves out the dashboard at /parent.
            'Service-Worker-Allowed' => parse_url($scope, PHP_URL_PATH) ?: '/',
        ]);
    }
}
