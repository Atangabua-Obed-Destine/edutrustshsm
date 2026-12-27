<?php

namespace App\Support;

use App\Models\Guardian;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A member of staff seeing the parent portal as one parent sees it, as
 * paxhitestbed's "Login as student" does for its students. The staff session
 * stays signed in beside it; the parent's own password and last sign-in are
 * not touched.
 *
 * Stricter than paxhitestbed on purpose: it only reads. A receipt sent, a
 * password changed or a WhatsApp answer given in the parent's name would be
 * the school speaking for the parent.
 */
class StaffAsParent
{
    public const KEY = 'staff_as_parent';

    public static function begin(Request $request, User $staff, Guardian $guardian): void
    {
        $request->session()->forget(ParentContext::SESSION_KEY);
        // Marked first, so the sign-in is not written down as the parent's own.
        $request->session()->put(self::KEY, ['by' => $staff->id, 'guardian' => $guardian->id]);
        Auth::guard('guardians')->login($guardian);
    }

    public static function active(): bool
    {
        return session()->has(self::KEY);
    }

    /** The member of staff, while they are still signed in and still allowed to. */
    public static function staff(): ?User
    {
        $seen = session(self::KEY);
        $staff = Auth::guard('web')->user();

        return $seen && $staff instanceof User && $staff->id === $seen['by'] && $staff->is_active
            && $staff->can('parent-portal.impersonate') && Auth::guard('guardians')->id() === $seen['guardian'] ? $staff : null;
    }

    /** @return int|null the parent whose portal was being seen */
    public static function end(Request $request): ?int
    {
        $guardian = session(self::KEY)['guardian'] ?? null;
        Auth::guard('guardians')->logout();
        $request->session()->forget([self::KEY, ParentContext::SESSION_KEY]);

        return $guardian;
    }
}
