<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A phone number someone can dial (paxhitestbed round 4, H4/H5): digits with
 * the usual separators, 8 to 15 digits, one number per box. "call me", "abc",
 * a six-digit slip, 0000000000 and a date were all accepted.
 *
 * Given the number already on file, an unchanged number passes: correcting a
 * first name must not be refused because an old box holds two numbers.
 * Those are warned about instead (see self::check).
 */
class PhoneNumber implements ValidationRule
{
    public function __construct(private ?string $onFile = null) {}

    public static function check(?string $value): bool
    {
        $value = trim((string) $value);
        if ($value === '') {
            return true;
        }
        $digits = preg_replace('/\D+/', '', $value);

        return (bool) preg_match('#^\+?[0-9\s().\-/]+$#', $value)
            && strlen($digits) >= 8 && strlen($digits) <= 15
            && ! preg_match('/^(\d)\1+$/', $digits)    // 0000000000, 11111111
            && ! self::isDate($value);                     // 12/05/2018, 2018-05-12
    }

    /**
     * A real date, day-month-year or year-month-day, year 1900 to 2100: not
     * a mobile written 677-12-3456 nor an old number written 2233.44.55.
     */
    private static function isDate(string $value): bool
    {
        if (! preg_match('#^\s*(\d{1,4})\s*([/.\-])\s*(\d{1,2})\s*\2\s*(\d{1,4})\s*$#', $value, $m)) {
            return false;
        }
        [$a, $b, $c] = [(int) $m[1], (int) $m[3], (int) $m[4]];
        $year = fn (int $y) => $y >= 1900 && $y <= 2100;

        return ($year($c) && strlen($m[4]) === 4 && (checkdate($b, $a, $c) || checkdate($a, $b, $c)))   // 12/05/2018, 05/12/2018
            || ($year($a) && strlen($m[1]) === 4 && checkdate($b, $c, $a));                            // 2018-05-12
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ($this->onFile !== null && $value === trim($this->onFile)) {
            return;
        }
        if (! self::check($value)) {
            $fail(__('The :attribute ":value" is not a phone number: use 8 to 15 digits, one number per box.', ['value' => $value]));
        }
    }
}
