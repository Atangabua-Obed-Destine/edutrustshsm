<?php

namespace App\Services\Activity;

use App\Models\ActivitySetting;
use App\Support\BranchContext;
use App\Support\LevelContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The activity bubble: one floating button on every staff, parent and
 * applicant page. It lists what needs the person now, what they left
 * unfinished, what is in progress and reminders, each with one button, and
 * holds the "Ask" box and the quick tasks. Built as in paxhitestbed.
 *
 * The list of each portal comes from StaffActivity, ParentActivity and
 * ApplicantActivity. The page draws it once and the bubble asks again every
 * `poll` seconds (admin/activity, parent/activity, apply/activity).
 */
class Activity
{
    public const PORTALS = ['staff', 'parent', 'applicant'];

    /** Whose sign-in each portal goes by. */
    public const GUARDS = ['staff' => 'web', 'parent' => 'guardians', 'applicant' => 'applicant'];

    /** Seconds between two asks from the page. */
    public const POLL = ['staff' => 30, 'parent' => 30, 'applicant' => 60];

    /** One answer is reused this long, so several open tabs cost one count. */
    public const CACHE_SECONDS = 25;

    /**
     * One line of the list. `n` lets the bubble chime when a count grows;
     * `snooze` offers "Later"; `task` opens that quick task in the bubble
     * instead of going to `url`, which stays the way there without it.
     *
     * @return array<string, mixed>
     */
    public static function item(string $key, string $group, string $icon, string $color, string $title, string $sub,
        ?string $label, ?string $url, ?int $n = null, ?string $peek = null, bool $snooze = false, ?string $task = null): array
    {
        return compact('key', 'group', 'icon', 'color', 'title', 'sub', 'label', 'url', 'n', 'peek', 'snooze', 'task');
    }

    /** {items, needs, total, poll} for the signed-in person of a portal. */
    public static function build(string $portal, $person, bool $fresh = false): array
    {
        $key = static::cacheKey($portal, $person);
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, static::CACHE_SECONDS, function () use ($portal, $person) {
            $items = static::source($portal)->items($person);

            return [
                'items' => $items,
                'needs' => count(array_filter($items, fn ($i) => $i['group'] === 'now')),
                'total' => count($items),
                'poll' => static::POLL[$portal],
            ];
        });
    }

    /**
     * What a page draws the bubble with: the list if it is in the cache, else
     * an empty one marked `pending`, which the bubble fetches as soon as the
     * page is up. Working the list out can take a second; a page never waits.
     */
    public static function forPage(string $portal, $person): array
    {
        return Cache::get(static::cacheKey($portal, $person))
            ?? ['items' => [], 'needs' => 0, 'total' => 0, 'poll' => static::POLL[$portal], 'pending' => true];
    }

    /** Footer shortcuts for the person: [address, icon, words]. */
    public static function links(string $portal, $person): array
    {
        try {
            return static::source($portal)->links($person);
        } catch (\Throwable $e) {
            Log::warning('Activity: links failed', ['portal' => $portal, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /** May this portal use "Ask"? Switched on for it, and a key set. */
    public static function askOn(string $portal): bool
    {
        try {
            return (bool) config('services.gemini.api_key') && ActivitySetting::current()->askOn($portal);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function source(string $portal): StaffActivity|ParentActivity|ApplicantActivity
    {
        return match ($portal) {
            'staff' => app(StaffActivity::class),
            'parent' => app(ParentActivity::class),
            'applicant' => app(ApplicantActivity::class),
        };
    }

    /**
     * The sources one after the other. One that fails is left out and written
     * to the log, rather than losing the person's whole list.
     *
     * @param  list<string>  $sources  methods of $from
     */
    public static function gather(object $from, array $sources, \Closure $call): array
    {
        $items = [];
        foreach ($sources as $source) {
            try {
                $items = array_merge($items, $call($source));
            } catch (\Throwable $e) {
                Log::warning('Activity: a source failed', ['of' => class_basename($from), 'source' => $source, 'error' => $e->getMessage()]);
            }
        }

        return $items;
    }

    /**
     * The list is in one language and, for staff, of one branch and one level
     * of the school: switching any of them must not show the list before it.
     */
    private static function cacheKey(string $portal, $person): string
    {
        $where = $portal === 'staff'
            ? (BranchContext::isAllBranches() ? 'all' : BranchContext::current()).':'.LevelContext::current()
            : '';

        return implode(':', ['activity', $portal, $person->getKey(), app()->getLocale(), $where]);
    }
}
