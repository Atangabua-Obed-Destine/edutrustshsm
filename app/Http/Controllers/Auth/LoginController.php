<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SchoolInstaller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
    public function showLoginForm(SchoolInstaller $installer)
    {
        if (Auth::check()) {
            return redirect()->route(Auth::user()->homeRoute() ?? 'login');
        }

        // No account can log in yet: the school still has to create its first.
        if (! $installer->isInstalled()) {
            return redirect()->route('install.show');
        }

        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        // With the right password, the account may still be one that does not
        // open: deactivated, or a parent's or pupil's, who have no staff screens.
        $why = null;
        $opens = function (User $user) use (&$why) {
            $why = match (true) {
                ! $user->is_active => __('Your account has been deactivated. Contact administration.'),
                $user->homeRoute() === null => __('No portal is available for your role yet. Please contact administration.'),
                default => null,
            };

            return $why === null;
        };

        if (Auth::attemptWhen($credentials, $opens, $request->boolean('remember'))) {
            $user = Auth::user();
            $home = $user->homeRoute();
            $user->update(['last_login_at' => now()]);
            $request->session()->regenerate();

            return redirect()->intended(route($home));
        }

        return back()->withErrors([
            'email' => $why ?? __('auth.failed'),
        ])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
