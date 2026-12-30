<?php

namespace App\Support;

use App\Models\Form;

/**
 * The colour of the paper a school prints its report cards on.
 *
 * Chosen for each part of the school (nursery, primary, secondary, high
 * school), and for a single class that has its own. The paper brings the
 * colour: it is shown on the screen and never printed. What changes on the
 * card is the ink, so that it reads on that paper and on a black and white
 * printer: no shading, dark lines, and no red marks on pink.
 */
class ReportPaper
{
    /** The parts of a school that may each have their own, as classes are filed (Form::LEVELS). */
    public const LEVELS = ['nursery', 'primary', 'first_cycle', 'second_cycle'];

    private const INK = '#111827';

    private const RED = '#991b1b';

    private const GREEN = '#14532d';

    private const BROWN = '#7c2d12';

    /** colour => [as the paper looks, ink of a failing mark, of a passing one, of what is in progress] */
    private const PAPERS = [
        'white' => ['#ffffff', self::RED, self::GREEN, self::BROWN],
        'cream' => ['#fbf1d6', self::RED, self::GREEN, self::BROWN],
        'yellow' => ['#fdec96', self::RED, self::GREEN, self::BROWN],
        'orange' => ['#fbca94', self::INK, self::GREEN, self::INK],
        'pink' => ['#f8c4d1', self::INK, self::GREEN, self::INK],
        'purple' => ['#dacdf0', self::RED, self::GREEN, self::BROWN],
        'blue' => ['#bcdaf1', self::RED, self::GREEN, self::BROWN],
        'green' => ['#bfe5c1', self::RED, self::INK, self::BROWN],
    ];

    /** @return array<int, string> */
    public static function colours(): array
    {
        return array_keys(self::PAPERS);
    }

    public static function setting(string $level): string
    {
        return 'report_paper.'.$level;
    }

    /** The parts of the school this installation runs. @return array<int, string> */
    public static function levels(): array
    {
        return array_values(array_intersect(self::LEVELS, array_merge(...array_map(fn ($l) => Form::levelsFor($l), LevelContext::options()))));
    }

    /** The paper of a class: its own, else that of its part of the school, else white. */
    public static function of(?Form $form): string
    {
        $own = $form ? ((array) setting('report_paper.classes', []))[$form->id] ?? null : null;
        $colour = $own ?: ($form ? setting(self::setting((string) $form->level)) : null);

        return isset(self::PAPERS[$colour]) ? $colour : 'white';
    }

    public static function label(string $colour): string
    {
        return match ($colour) {
            'cream' => __('Cream'),
            'yellow' => __('Yellow'),
            'orange' => __('Orange'),
            'pink' => __('Pink'),
            'purple' => __('Purple'),
            'blue' => __('Blue'),
            'green' => __('Green'),
            default => __('White'),
        };
    }

    public static function levelLabel(string $level): string
    {
        return match ($level) {
            'first_cycle' => __('Secondary (First Cycle)'),
            'second_cycle' => __('High School (Second Cycle)'),
            default => Form::levelLabel($level),
        };
    }

    /**
     * What to draw the card with. White paper keeps its light shading; on any
     * other the lines do that work.
     *
     * @return array{colour: string, sheet: string, ink: string, soft: string, line: string, fail: string, pass: string, progress: string, shaded: bool}
     */
    public static function look(string $colour): array
    {
        [$sheet, $fail, $pass, $progress] = self::PAPERS[$colour] ?? self::PAPERS['white'];
        $white = $sheet === '#ffffff';

        return [
            'colour' => $colour, 'sheet' => $sheet, 'ink' => self::INK,
            'soft' => $white ? '#475569' : '#1f2937', 'line' => $white ? '#94a3b8' : '#374151',
            'fail' => $fail, 'pass' => $pass, 'progress' => $progress, 'shaded' => $white,
        ];
    }
}
