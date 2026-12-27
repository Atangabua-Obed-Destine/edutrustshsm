<?php

namespace App\Support;

/**
 * A phone number as WhatsApp wants it: digits with the country code and
 * nothing else ("677 11 10 01" becomes 237677111001).
 *
 * The phone boxes hold whatever was typed: with or without +237, with spaces,
 * sometimes two numbers in the one box ("677111001 / 699222002"), sometimes a
 * landline, which cannot have WhatsApp here. Only what is certainly a mobile
 * number is offered; a wrong guess would put one student's fees on a
 * stranger's phone.
 */
class WhatsAppNumber
{
    private const HOME = '237';

    /**
     * Every usable number in what was typed, in order, none twice.
     *
     * @return array<int, string>
     */
    public static function all(?string $typed): array
    {
        $typed = trim((string) $typed);
        if ($typed === '') {
            return [];
        }

        // One number, however it was spaced, before looking for several.
        if ($one = self::one($typed)) {
            return [$one];
        }

        $found = [];
        foreach (preg_split('~[/,;|&\r\n]+|\s+(?:or|ou|and|et)\s+|\s{2,}|(?<=\d)\s+(?=\+)~i', $typed) as $part) {
            if ($one = self::one($part)) {
                $found[] = $one;
            }
        }
        if (!$found && preg_match_all('/(?:(?:\+|00)?237)?6\d{8}/', preg_replace('/[^\d+]/', '', $typed), $m)
            && implode('', $m[0]) === preg_replace('/[^\d+]/', '', $typed)) {
            // Two numbers typed one after the other with only a space between.
            $found = array_filter(array_map([self::class, 'one'], $m[0]));
        }

        return array_values(array_unique($found));
    }

    /** One number, or null when it is not certainly a mobile number. */
    public static function one(?string $typed): ?string
    {
        $typed = trim((string) $typed);
        if ($typed === '' || preg_match('/[a-z]/i', $typed)) {
            return null;
        }
        $abroad = str_starts_with($typed, '+') || str_starts_with($typed, '00');
        // More than one + is more than one number.
        if (substr_count($typed, '+') > 1 || preg_match('~[/,;|&]~', $typed)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $typed);
        if (str_starts_with($typed, '00')) {
            $digits = substr($digits, 2);
        }

        // A mobile number here: 6 and eight more, the country code or not.
        if (preg_match('/^(?:237)?(6\d{8})$/', $digits, $m)) {
            return self::HOME . $m[1];
        }
        // Anything else that says it is ours is a landline or a slip.
        if (str_starts_with($digits, self::HOME)) {
            return null;
        }

        // Another country only when the number says so itself.
        return $abroad && preg_match('/^[1-9]\d{8,14}$/', $digits) ? $digits : null;
    }

    /** As a person reads it: +237 677 11 10 01. */
    public static function show(string $number): string
    {
        return preg_match('/^237(\d{3})(\d{2})(\d{2})(\d{2})$/', $number, $m)
            ? "+237 $m[1] $m[2] $m[3] $m[4]"
            : '+' . $number;
    }
}
