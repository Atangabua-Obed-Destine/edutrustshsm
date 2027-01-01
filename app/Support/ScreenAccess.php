<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;

/**
 * Who a part of the school opens to (round 4, P6).
 *
 * The route groups admit the roles EduTrust ships with. A role the school
 * made itself, and the librarian's, was in none of the lists, so every screen
 * ticked for it answered 403. Such a role opens the screens whose permission
 * was ticked for it, and nothing else. The shipped roles stay within their
 * own parts of the school, whatever is ticked for them.
 */
class ScreenAccess
{
    /** The roles named in the route groups. */
    public const NAMED = ['super_admin', 'admin', 'teacher', 'accountant', 'receptionist'];

    /**
     * Routes that carry no permission of their own: they serve the screens
     * one is already in, or ask for the permission in the controller.
     */
    private const DECIDE_THEMSELVES = [
        'admin.level-context.switch', 'admin.branch-context.switch', 'admin.files.show', 'admin.review.dry-run', 'admin.edutrustpay.*', 'admin.whatsapp-send.*',
    ];

    /** @param  array<int, string>  $roles  the roles the route's group admits */
    public static function roleOpens(User $user, ?Route $route, array $roles): bool
    {
        if ($user->holdsRole(...$roles)) {
            return true;
        }

        $own = $user->ownRolePermissions();
        // A duty opens the mark sheets to whoever holds it, whatever their role.
        if ($user->hasPermission(\App\Services\MarkDuties::ABILITY)) {
            $own[] = \App\Services\MarkDuties::ABILITY;
        }
        if (! $route || $own === [] || $roles === ['super_admin']) {
            return false;
        }
        if ($route->named(...self::DECIDE_THEMSELVES)) {
            return true;
        }

        $asked = self::asked($route, 'permission');

        return $asked !== [] && collect($asked)->every(fn (array $any) => array_intersect($any, $own) !== []);
    }

    /** Whether this person may open the screen of that name. */
    public static function may(User $user, string $name): bool
    {
        $route = Routes::getRoutes()->getByName($name);

        return $route !== null
            && collect(self::asked($route, 'role'))->every(fn (array $roles) => self::roleOpens($user, $route, $roles))
            && collect(self::asked($route, 'permission'))->every(fn (array $any) => collect($any)->contains(fn ($p) => $user->can($p)));
    }

    /**
     * What each `role:` or `permission:` check on the route asks for; any one
     * of the names in a check satisfies it.
     *
     * @return array<int, array<int, string>>
     */
    private static function asked(Route $route, string $check): array
    {
        return collect($route->gatherMiddleware())
            ->filter(fn ($m) => is_string($m) && str_starts_with($m, $check.':'))
            ->map(fn (string $m) => array_values(array_filter(array_map('trim', preg_split('/[|,]/', substr($m, strlen($check) + 1))))))
            ->filter()->values()->all();
    }

    /**
     * The menu without the links that would answer "forbidden" to this
     * person, and without the groups that have no link left. The routes alone
     * say what is open: a list of rights kept beside each group forgot some.
     */
    public static function openLinks(string $menu, ?User $user): string
    {
        if (! $user || $user->isSuperAdmin()) {
            return $menu;
        }
        $screens = Routes::getRoutes()->get('GET');
        $root = rtrim(url('/'), '/').'/';

        $menu = preg_replace_callback('~<a\s+href="([^"]+)"[^>]*>.*?</a>~s', function (array $link) use ($screens, $root, $user) {
            $path = strtok(str_replace($root, '', html_entity_decode($link[1])), '?#');
            $name = ($screens[$path] ?? null)?->getName();

            return $name === null || self::may($user, $name) ? $link[0] : '';
        }, $menu) ?? $menu;

        // A group with nothing left in it goes too.
        return preg_replace_callback('~<div class="sidebar-group">.*?<div id="[^"]*" class="sidebar-submenu[^"]*">(.*?)</div>\s*</div>~s',
            fn (array $group) => str_contains($group[1], '<a ') ? $group[0] : '', $menu) ?? $menu;
    }
}
