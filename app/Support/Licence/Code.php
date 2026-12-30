<?php

namespace App\Support\Licence;

/**
 * A licence code: sixteen letters and figures, short enough to read out over
 * the telephone. EdutrustPay makes them (App\Support\Licence there; the two
 * must stay alike, and one test on each side holds them to the same example).
 *
 * No I, L, O or U: what sounds or looks like another is read as that other.
 */
final class Code
{
    public const LETTERS = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** What was typed, as sixteen characters, or null when it cannot be a code. */
    public static function tidy(?string $typed): ?string
    {
        $code = strtr(preg_replace('/[^0-9A-Z]/', '', strtoupper((string) $typed)) ?? '', ['O' => '0', 'I' => '1', 'L' => '1']);

        return strlen($code) === 16 && strspn($code, self::LETTERS) === 16 ? $code : null;
    }

    /** XXXX-XXXX-XXXX-XXXX */
    public static function show(string $code): string
    {
        return implode('-', str_split($code, 4));
    }

    /** What a school's list holds in the place of the code: ten bytes, from which the code cannot be had back. */
    public static function print(string $school, string $code): string
    {
        return substr(hash('sha256', $school.'|'.$code, true), 0, 10);
    }
}
