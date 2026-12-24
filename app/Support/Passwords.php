<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\SchoolSetting;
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

    /**
     * The rules for a password its owner chooses: long enough, and not one of
     * the few that anybody would try first. No demand for symbols, which only
     * puts the password on a piece of paper.
     *
     * @param  array<int, string|null>  $about  what everybody knows of the person
     * @return array<int, mixed>
     */
    public static function rules(array $about = []): array
    {
        return ['confirmed', \Illuminate\Validation\Rules\Password::min(8), function ($attribute, $value, $fail) use ($about) {
            if (self::isObvious((string) $value, $about)) {
                $fail(__('Anybody would try this one first. Choose another, for example three words that do not belong together.'));
            }
        }];
    }

    /** What everybody knows of an account, for rules(). */
    public static function knownOf(Account $account): array
    {
        return [$account->email, $account->login_email, $account->phone, $account->guardian_phone, $account->full_name, $account->guardian_name];
    }

    private static function isObvious(string $password, array $about): bool
    {
        $plain = fn (?string $text) => (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii((string) $text)));
        $it = $plain($password);
        $school = SchoolSetting::current();
        $known = [...$about, ...array_map(fn ($a) => Str::before((string) $a, '@'), $about), $school?->school_name, $school?->school_short_name,
            'password', 'password1', 'passw0rd', 'motdepasse', 'azertyuiop', 'azertyui', 'qwertyuiop', 'qwertyui', 'qwerty123', 'azerty123',
            'edutrust', 'edutrustshsm', 'admin123', 'iloveyou', 'cameroon', 'cameroun', 'bienvenue', 'welcome1'];

        // With the country code or without, a phone number is a phone number.
        $same = fn (string $a, string $b) => $a === $b || (ctype_digit($a) && ctype_digit($b) && strlen($a) >= 9 && strlen($b) >= 9 && substr($a, -9) === substr($b, -9));

        return $it === '' && ! preg_match('/[^\x00-\x7F]/', $password)
            || preg_match('/^(.)\1*$/u', $password) === 1
            || ($it !== '' && (str_contains('01234567890123456789', $it) || str_contains('98765432109876543210', $it)))
            || collect($known)->map($plain)->filter(fn ($k) => strlen($k) >= 4)->contains(fn ($k) => $same($it, $k));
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
