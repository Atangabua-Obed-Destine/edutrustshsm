<?php

namespace App\Support;

use App\Models\SchoolSetting;
use App\Models\Setting;
use Illuminate\Support\Collection;

/**
 * The grades of the competency report card (App\Services\CompetenceCard): the
 * letter a mark is given, how well its competencies are then acquired, and the
 * code and words that stand for each of these levels, in English and French.
 *
 * All of it is the school's to change in Settings. It is apart from the grade
 * scale of the ordinary cards, whose letters are not those of this approach.
 */
class CompetenceScale
{
    public const SETTING = 'report_card.competence_scale';

    /** How well, the best first. */
    public const LEVELS = ['very_well', 'well', 'acquired', 'averagely', 'not'];

    /** Grade, from this mark out of 20, level: until the school writes its own. */
    private const START = [
        ['A+', 18.0, 'very_well'], ['A', 16.0, 'very_well'], ['B+', 15.0, 'well'], ['B', 14.0, 'well'],
        ['C+', 12.0, 'acquired'], ['C', 10.0, 'averagely'], ['D', 0.0, 'not'],
    ];

    /** @return array<int, array{grade: string, from: float, level: string}> highest first, "from" out of 20 */
    public static function grades(): array
    {
        return self::kept()['grades'] ?? array_map(fn ($g) => ['grade' => $g[0], 'from' => $g[1], 'level' => $g[2]], self::START);
    }

    /**
     * What the card prints, in its language: only the levels some grade leads
     * to, so a school with four levels has four on its cards.
     *
     * @return array<string, array{0: string, 1: string}> level => [code, words]
     */
    public static function levels(): array
    {
        return array_intersect_key(self::wording(app()->getLocale()), array_flip(array_column(self::grades(), 'level')));
    }

    /** @return array<string, array{0: string, 1: string}> all five levels, as the school writes them, else as they come */
    public static function wording(string $language): array
    {
        $own = self::kept()['wording'][$language] ?? [];
        $all = [];
        foreach (self::stock($language) as $level => [$code, $words]) {
            $all[$level] = [($own[$level][0] ?? null) ?: $code, ($own[$level][1] ?? null) ?: $words];
        }

        return $all;
    }

    /** @return array{0: string, 1: ?string} the letter and the level, for a mark out of what the school marks out of */
    public static function rate(float|string|null $mark, float|string $outOf): array
    {
        if ($mark === null || (float) $outOf <= 0) {
            return ['', null];
        }
        // To four decimals: a grade from 5 out of 30 is one from 3.3333 out of 20.
        $of20 = round((float) $mark * 20 / (float) $outOf, 4);
        foreach ($grades = self::grades() as $grade) {
            if ($of20 >= $grade['from']) {
                return [$grade['grade'], $grade['level']];
            }
        }

        return [end($grades)['grade'], end($grades)['level']];
    }

    public static function isOwn(): bool
    {
        return self::kept() !== [];
    }

    /**
     * What is wrong with the grades typed, or null.
     *
     * @param  Collection<int, array<string, mixed>>  $grades  highest first, "from" out of what the school marks out of
     */
    public static function error(Collection $grades): ?string
    {
        $write = fn ($mark) => SchoolSetting::writeMark($mark);
        foreach ($grades as $i => $grade) {
            $above = $grades[$i - 1] ?? null;
            if ($above === null) {
                continue;
            }
            if ((float) $above['from'] === (float) $grade['from']) {
                return __(':a and :b start from the same mark.', ['a' => $above['grade'], 'b' => $grade['grade']]);
            }
            if (array_search($grade['level'], self::LEVELS, true) < array_search($above['level'], self::LEVELS, true)) {
                return __(':b is a lower grade than :a, but its competencies are said to be better acquired.', ['a' => $above['grade'], 'b' => $grade['grade']]);
            }
        }
        if ((float) $grades->last()['from'] > 0) {
            return __('No grade for marks between :from and :to.', ['from' => '0', 'to' => $write($grades->last()['from'])]);
        }

        return null;
    }

    /**
     * Null puts everything back as it came.
     *
     * @param  Collection<int, array<string, mixed>>|null  $grades  highest first, "from" out of what the school marks out of
     * @param  array<string, array<string, array<int, ?string>>>  $wording  language => level => [code, words]
     */
    public static function keep(?Collection $grades, array $wording = []): void
    {
        $outOf = (float) SchoolSetting::outOf();
        $own = [];
        foreach (['en', 'fr'] as $language) {
            foreach (self::stock($language) as $level => $stock) {
                foreach ($stock as $i => $said) {
                    $typed = trim((string) ($wording[$language][$level][$i] ?? ''));
                    // Only what differs, so what the school left alone stays ours to correct.
                    if ($typed !== '' && $typed !== $said) {
                        $own[$language][$level][$i] = $typed;
                    }
                }
            }
        }

        Setting::put(self::SETTING, $grades === null ? null : [
            'grades' => $grades->map(fn ($g) => ['grade' => trim($g['grade']), 'from' => round((float) $g['from'] * 20 / $outOf, 4), 'level' => $g['level']])->values()->all(),
            'wording' => $own,
        ], 'report-paper', 'json');
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function stock(string $language): array
    {
        return [
            'very_well' => [__('CVWA', [], $language), __('Competencies very well acquired', [], $language)],
            'well' => [__('CWA', [], $language), __('Competencies well acquired', [], $language)],
            'acquired' => [__('CA', [], $language), __('Competencies acquired', [], $language)],
            'averagely' => [__('CAA', [], $language), __('Competencies averagely acquired', [], $language)],
            'not' => [__('CNA', [], $language), __('Competencies not acquired', [], $language)],
        ];
    }

    /** @return array{grades?: array<int, array{grade: string, from: float, level: string}>, wording?: array<string, array<string, array<int, string>>>} */
    private static function kept(): array
    {
        $kept = setting(self::SETTING);

        return is_array($kept) && ! empty($kept['grades']) ? $kept : [];
    }
}
