<?php

namespace App\Support;

use App\Models\Setting;

/**
 * How finely marks are entered. Each school decides (24 December 2026):
 * whole marks, halves, quarters, or any mark with two decimals. Untouched,
 * it is two decimals, as before.
 *
 * It is a rule for marks being typed: on the sheet, and when a mark is
 * corrected after approval. Marks saved before the school chose stay as they
 * are, and averages are worked out as before.
 */
class MarkStep
{
    public const SETTING = 'marks.step';

    public const ANY = '0.01';

    /** step => [what the school chooses, the marks it gives as an example]. */
    public const STEPS = [
        '1' => ['Whole marks only', '12, 13, 14'],
        '0.5' => ['Halves', '12, 12.5, 13'],
        '0.25' => ['Quarters', '12, 12.25, 12.5, 12.75'],
        '0.01' => ['Any mark with up to two decimals', '12.3, 12.75, 12.08'],
    ];

    public static function current(): string
    {
        $step = (string) Setting::get(self::SETTING, self::ANY);

        return isset(self::STEPS[$step]) ? $step : self::ANY;
    }

    public static function fits(float $score, ?string $step = null): bool
    {
        // In hundredths, so that 0.1 + 0.2 is 0.3 here.
        return (int) round($score * 100) % (int) round((float) ($step ?? self::current()) * 100) === 0
            && abs($score * 100 - round($score * 100)) < 0.0001;
    }

    /** "Halves (12, 12.5, 13)". */
    public static function inWords(?string $step = null): string
    {
        [$label, $example] = self::STEPS[$step ?? self::current()];

        return __($label).' ('.$example.')';
    }

    /** Why a mark is not taken. */
    public static function refusal(string $which): string
    {
        return __(':marks: not saved. This school enters marks like this: :step.', ['marks' => $which, 'step' => self::inWords()]);
    }

    /**
     * The step of a number box: the school's, unless the mark already in it
     * would not pass it. Then two decimals, which every saved mark has: never
     * "any", which let a third decimal leave the browser.
     */
    public static function attribute(?string $shown = null): string
    {
        $step = self::current();

        return $shown !== null && $shown !== '' && is_numeric($shown) && ! self::fits((float) $shown, $step) ? self::ANY : $step;
    }
}
