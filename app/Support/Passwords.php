<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Auth\User as Account;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Setting a password, and saying so in the audit log (round 4, P2 and P5).
 *
 * One chosen by somebody else opens the account once: the owner then picks
 * their own, so nobody goes on knowing another person's password.
 */
class Passwords
{
    /** A temporary one, easy to read out over the phone. */
    public static function temporary(): string
    {
        return Str::password(10, symbols: false);
    }

    /** Given by somebody else: to be replaced at the next sign-in. */
    public static function give(Account $account, string $password, string $how = 'password_reset'): void
    {
        // A new token ends every "remember me" on the old password.
        $account->forceFill([
            'password' => Hash::make($password), 'must_change_password' => true, 'remember_token' => Str::random(60),
        ])->save();
        AuditLog::log($how, $account::class, $account->getKey(), null, ['account' => self::nameOf($account)]);
    }

    /** Typed on an office screen: another person's, or one's own. */
    public static function fromOffice(User $account, string $password): void
    {
        if ($account->getKey() !== auth()->id()) {
            self::give($account, $password);

            return;
        }
        self::choose($account, $password);
        self::remember('web', $account);
    }

    /** Chosen by the owner. */
    public static function choose(Account $account, string $password): void
    {
        $account->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)]);
        if (array_key_exists('must_change_password', $account->getAttributes())) {
            $account->forceFill(['must_change_password' => false]);
        }
        $account->save();
        AuditLog::log('password_changed', $account::class, $account->getKey(), null, ['account' => self::nameOf($account)]);
    }

    /** The session in hand goes on with the new password. */
    public static function remember(string $guard, Account $account): void
    {
        session()->put(self::sessionKey($guard, $account), self::mark($account));
    }

    public static function sessionKey(string $guard, Account $account): string
    {
        return 'password_mark_'.$guard.'_'.$account->getKey();
    }

    /** Who an audit entry is about, for its reader. */
    public static function nameOf(Account $account): string
    {
        return (string) ($account->full_name ?? $account->display_name ?? $account->email);
    }

    /** What a session remembers of the password it was opened with. */
    public static function mark(Account $account): string
    {
        return substr(hash('sha256', (string) $account->getAuthPassword()), 0, 24);
    }
}
