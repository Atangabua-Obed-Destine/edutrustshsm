<?php

namespace App\Http\Controllers\ParentPortal;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Guardian;
use App\Support\StaffAsParent;
use Illuminate\Http\Request;

/** Seeing the parent portal as one parent (App\Support\StaffAsParent). */
class StaffAsParentController extends Controller
{
    public function enter(Request $request, Guardian $guardian)
    {
        StaffAsParent::begin($request, $request->user('web'), $guardian);
        AuditLog::log('impersonated', Guardian::class, $guardian->id, null, ['parent' => $guardian->display_name]);

        return redirect()->route('parent.dashboard');
    }

    /** Open to anyone on purpose: the way back must work even if the parent's access was withdrawn meanwhile. */
    public function leave(Request $request)
    {
        if (! StaffAsParent::active()) {
            return redirect()->route('parent.login');
        }
        $guardian = StaffAsParent::end($request);
        if (! $request->user('web')) {
            return redirect()->route('login');
        }
        if ($guardian) {
            // Written under the member of staff, whichever guard spoke last.
            auth()->shouldUse('web');
            AuditLog::log('impersonation_ended', Guardian::class, $guardian);
        }

        return $guardian && Guardian::whereKey($guardian)->exists()
            ? redirect()->route('admin.parent-portal.show', $guardian)
            : redirect()->route('admin.parent-portal.index');
    }
}
