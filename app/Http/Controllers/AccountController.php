<?php

namespace App\Http\Controllers;

use App\Support\Passwords;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

/**
 * My account: who I am signed in as, and my own password (round 4, P2).
 *
 * Nobody could change their own password on any portal: it was whatever the
 * office had typed. The same rules serve staff, parents and applicants.
 */
class AccountController extends Controller
{
    /** guard => [view, where to go after] */
    private const PORTALS = [
        'web' => 'account.show',
        'guardians' => 'parent.password',
        'applicant' => 'apply.password',
    ];

    public function show(Request $request)
    {
        $guard = $this->guard($request);

        return view(self::PORTALS[$guard], ['account' => Auth::guard($guard)->user()]);
    }

    public function update(Request $request)
    {
        $guard = $this->guard($request);
        $request->validate([
            'current_password' => ['required', 'current_password:'.$guard],
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(8)],
        ], [
            'current_password.current_password' => __('This is not your present password.'),
            'password.different' => __('Choose a password other than the present one.'),
            'password.confirmed' => __('The two new passwords are not the same.'),
        ]);

        $account = Auth::guard($guard)->user();
        $given = (bool) $account->must_change_password;
        Passwords::choose($account, $request->input('password'));
        // This session goes on; every other one opened with the old password ends.
        Passwords::remember($guard, $account);
        $request->session()->regenerate();

        $done = __('Your password is changed. Use it from now on.');
        $home = match ($guard) {
            'web' => $account->homeRoute() ?? 'account.show',
            'guardians' => 'parent.dashboard',
            default => 'apply.dashboard',
        };

        return ($given ? redirect()->route($home) : back())->with('success', $done);
    }

    private function guard(Request $request): string
    {
        return match (true) {
            $request->is('parent/*') => 'guardians',
            $request->is('apply/*') => 'applicant',
            default => 'web',
        };
    }
}
