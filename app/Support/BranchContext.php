<?php

namespace App\Support;

use App\Models\Branch;

/**
 * Resolves the admin's currently-active branch (campus) working context,
 * stored in the session and used by BranchScope to isolate data per branch.
 *
 * Mirrors LevelContext, one tenant level up. "All Branches" is a consolidated
 * mode (super_admin / owners) that widens queries to every accessible branch.
 */
class BranchContext
{
    public const SESSION_KEY = 'active_branch_id';
    public const ALL = 'all';

    /**
     * Per-request memo. BranchScope runs on every query of ~70 models and each
     * pass called accessibleIds() two or three times, every one of them a live
     * branch_user lookup — so a single page could issue hundreds of redundant
     * queries just deciding which branch it was in.
     *
     * @var array<int, int>|null
     */
    private static ?array $accessibleIds = null;

    private static ?int $currentId = null;

    /**
     * Whether we have an authenticated user to scope by. Off during console,
     * migrations and seeders so the global scope is a no-op there.
     */
    public static function isActive(): bool
    {
        return auth('web')->check() || auth('guardians')->check();
    }

    /**
     * Branch ids the current user may access. super_admin sees every branch;
     * everyone else sees the branches they're attached to via branch_user.
     *
     * @return array<int, int>
     */
    public static function accessibleIds(): array
    {
        return self::$accessibleIds ??= self::resolveAccessibleIds();
    }

    /** @return array<int, int> */
    private static function resolveAccessibleIds(): array
    {
        // Parent/guardian portal: a guardian is pinned to their own branch only.
        // Staff context wins when both sessions are held in one browser.
        if (auth('guardians')->check() && ! auth('web')->check()) {
            $branchId = auth('guardians')->user()->branch_id;

            return $branchId ? [(int) $branchId] : [];
        }

        $user = auth('web')->user();
        if (! $user) {
            return [];
        }

        if (($user->role ?? null) === 'super_admin') {
            return self::openIds();
        }

        $linked = $user->branches()->pluck('branches.id')->all();

        // No screen links new staff to a branch: a teacher created on the HR
        // screen logged in to an empty school — no classes, no pupils, every
        // register refused. A school with one branch has nothing to choose,
        // so an unlinked account works in that branch. With several branches
        // an explicit link is still required.
        if ($linked === []) {
            $active = self::openIds();
            if (count($active) === 1) {
                return $active;
            }
        }

        return $linked;
    }

    /**
     * The branches that are open. When every one was closed, all of them:
     * a school with nothing open looked empty, with no reason given.
     *
     * @return array<int, int>
     */
    private static function openIds(): array
    {
        return Branch::where('is_active', true)->pluck('id')->all() ?: Branch::pluck('id')->all();
    }

    /**
     * Whether the user is in consolidated "All Branches" mode.
     */
    public static function isAllBranches(): bool
    {
        return session(self::SESSION_KEY) === self::ALL && count(self::accessibleIds()) > 1;
    }

    /**
     * The active branch id (single-branch mode). Falls back to the user's
     * default/first accessible branch. Returns 0 when none — callers should
     * treat that as "no branch context yet".
     */
    public static function current(): int
    {
        return self::$currentId ??= self::resolveCurrent();
    }

    private static function resolveCurrent(): int
    {
        $accessible = self::accessibleIds();

        if (empty($accessible)) {
            return 0;
        }

        // Parent/guardian portal: pinned to their single branch (Guardian has no
        // branches() pivot relation, so never fall through to the User-only logic).
        // A staff member who is also a parent may hold both sessions in one
        // browser; the staff context wins, or their admin screens go empty.
        if (auth('guardians')->check() && ! auth('web')->check()) {
            return (int) $accessible[0];
        }

        $session = session(self::SESSION_KEY);
        if ($session && $session !== self::ALL && in_array((int) $session, $accessible, true)) {
            return (int) $session;
        }

        // Prefer the user's default branch, else the first accessible one.
        $default = auth('web')->user()?->branches()
            ->wherePivot('is_default', true)
            ->whereIn('branches.id', $accessible)
            ->value('branches.id');

        return (int) ($default ?? $accessible[0]);
    }

    /**
     * Set the active branch ('all' for consolidated mode, or a branch id).
     */
    public static function set(string|int $value): void
    {
        if ($value === self::ALL) {
            session([self::SESSION_KEY => self::ALL]);
            self::flush();
            return;
        }

        if (in_array((int) $value, self::accessibleIds(), true)) {
            session([self::SESSION_KEY => (int) $value]);
            self::flush();
        }
    }

    /**
     * The branch, when the installation has exactly one active branch;
     * otherwise null, because there is a choice nobody has made.
     */
    public static function onlyBranch(): ?int
    {
        $active = Branch::where('is_active', true)->limit(2)->pluck('id');

        return $active->count() === 1 ? (int) $active->first() : null;
    }

    /**
     * Drop the memo. Required whenever the active branch or the authenticated
     * user changes within one request (branch switch, login, tests).
     */
    public static function flush(): void
    {
        self::$accessibleIds = null;
        self::$currentId = null;
    }

    /**
     * Branches the switcher should offer.
     *
     * @return \Illuminate\Support\Collection<int, Branch>
     */
    public static function availableBranches()
    {
        return Branch::whereIn('id', self::accessibleIds())->orderBy('name')->get();
    }

    /**
     * Whether to render the branch switcher (more than one branch available).
     */
    public static function showSwitcher(): bool
    {
        return count(self::accessibleIds()) > 1;
    }

    /**
     * The active Branch model (or null in All-Branches / no-context mode).
     */
    public static function currentBranch(): ?Branch
    {
        if (self::isAllBranches()) {
            return null;
        }
        $id = self::current();

        return $id ? Branch::find($id) : null;
    }
}
