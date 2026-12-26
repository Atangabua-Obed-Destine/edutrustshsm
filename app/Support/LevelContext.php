<?php

namespace App\Support;

use App\Models\Form;
use App\Models\SchoolSetting;
use App\Services\TeachingScope;

/**
 * Manages the admin's currently-active "school level" working context
 * (Nursery/Primary vs Secondary/High), stored in the session and used to
 * scope form dropdowns and Academic lists across the portal.
 */
class LevelContext
{
    public const SESSION_KEY = 'active_school_level';

    /** Where the level of the record on this page is kept, for this request only. */
    private const PAGE = 'level-of-page';

    /**
     * Human-readable labels for each school level.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'nursery_primary' => __('Nursery / Primary'),
            'secondary' => __('Secondary / High School'),
        ];
    }

    /**
     * The school-level keys this installation actually operates, driven by the
     * School Level Mode setting (Nursery/Primary only, Secondary only, or Both).
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        // Not array_keys(labels()): those are words, and the words ask here.
        return SchoolSetting::current()?->activeSchoolLevels()
            ?? ['nursery_primary', 'secondary'];
    }

    /**
     * The levels this person works in: the school's, and for a teacher only
     * those they teach at. A teacher of Class 2 opened on an empty Secondary.
     *
     * @return array<int, string>
     */
    public static function choices(): array
    {
        $options = self::options();
        $user = count($options) > 1 ? auth('web')->user() : null;
        $scope = app(TeachingScope::class);
        if (! $user || ! $scope->restricted($user)) {
            return $options;
        }

        return array_values(array_intersect($options, $scope->levels($user))) ?: $options;
    }

    /**
     * Labels for only the levels this installation runs (mode-aware), for the
     * switcher and the Form create/edit dropdown.
     *
     * @return array<string, string>
     */
    public static function availableLabels(): array
    {
        return array_intersect_key(self::labels(), array_flip(self::options()));
    }

    /**
     * Whether this school runs a given level at all.
     *
     * Distinct from current(): a school may run both and be working in one.
     * This asks what the school is, not where the admin is standing — which
     * is the right question for deciding whether a whole feature belongs.
     */
    public static function runs(string $level): bool
    {
        return in_array($level, self::options(), true);
    }

    /** Whether this school runs any secondary level. */
    public static function runsSecondary(): bool
    {
        return self::runs('secondary');
    }

    /** Whether this school runs any nursery or primary level. */
    public static function runsNurseryPrimary(): bool
    {
        return self::runs('nursery_primary');
    }

    /**
     * Whether the header level switcher should be shown — only when the school
     * runs more than one level (mode = Both), and this person works in both.
     */
    public static function showSwitcher(): bool
    {
        return self::isConfigured() && count(self::choices()) > 1;
    }

    /**
     * Whether the installation has chosen its School Level Mode yet.
     */
    public static function isConfigured(): bool
    {
        return (bool) SchoolSetting::current()?->isLevelModeConfigured();
    }

    /**
     * The currently-active school level, clamped to the modes this school runs.
     * A page about one record is in that record's level (followRecord).
     * Falls back to the first allowed level (which, in single-level mode, is the
     * only one).
     */
    public static function current(): string
    {
        $options = self::options();
        if (count($options) === 1) {
            return $options[0];
        }
        $page = request()->attributes->get(self::PAGE);
        if ($page && in_array($page, $options, true)) {
            return $page;
        }
        $options = self::choices();
        $level = session(self::SESSION_KEY);

        if ($level && in_array($level, $options, true)) {
            return $level;
        }

        // Every word on the page asks: read once per request.
        $kept = request()->attributes;
        if (! $kept->has('level-from-data')) {
            $kept->set('level-from-data', Form::query()->distinct()->pluck('school_level')->first());
        }
        $fromData = $kept->get('level-from-data');
        if ($fromData && in_array($fromData, $options, true)) {
            return $fromData;
        }

        return $options[0] ?? 'secondary';
    }

    /**
     * Work in the level of the record this page is about, whatever the header
     * says; the choice in the header stays for the next page.
     */
    public static function followRecord(?string $level): void
    {
        request()->attributes->set(self::PAGE, $level);
    }

    /** The level of the record this page is about, in a school that runs both; null when it is about none. */
    public static function ofPage(): ?string
    {
        return count(self::options()) > 1 ? request()->attributes->get(self::PAGE) : null;
    }

    /**
     * Whether the children are pupils here. A nursery and primary school has
     * pupils, a secondary and high school has students; a school that runs
     * both says it as the page has it.
     */
    public static function hasPupils(): bool
    {
        $options = self::options();
        if (count($options) === 1) {
            return $options === ['nursery_primary'];
        }
        if ($page = self::ofPage()) {
            return $page === 'nursery_primary';
        }

        // Parents, applicants and the sign-in page have chosen no level.
        return auth('web')->check() && ! request()->is('parent', 'parent/*', 'apply', 'apply/*') && self::current() === 'nursery_primary';
    }

    /**
     * Whether any active class at the level the admin is working in is split
     * into streams (Science / Arts / ...). A nursery or primary school never
     * is, so its fee screens should not ask which stream.
     */
    public static function usesStreams(): bool
    {
        // Asked on every row of a list: read once per request.
        $level = self::current();
        $kept = request()->attributes;
        if (! $kept->has($key = 'uses-streams:'.$level)) {
            $kept->set($key, Form::query()->where('school_level', $level)->where('is_active', true)->where('has_streams', true)->exists());
        }

        return $kept->get($key);
    }

    /**
     * The label for the currently-active school level.
     */
    public static function currentLabel(): string
    {
        return self::labels()[self::current()] ?? self::current();
    }

    /**
     * Set the active school level (ignored if invalid).
     */
    public static function set(string $level): void
    {
        if (in_array($level, self::options(), true)) {
            session([self::SESSION_KEY => $level]);
        }
    }
}
