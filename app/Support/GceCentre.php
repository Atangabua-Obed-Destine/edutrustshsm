<?php

namespace App\Support;

use App\Models\ChartOfAccount;
use App\Models\GceExternalCandidate;
use App\Models\Setting;

/**
 * Whether the school is an approved GCE centre, and the accounts GCE money is
 * kept on.
 *
 * Off (the default, also for every school that had the module before): the
 * school enters its own pupils only, through another centre. On: it takes
 * outside candidates too. Turning it off stops new outside entries; it never
 * hides or removes the records, receipts and certificates already kept.
 */
class GceCentre
{
    public const GROUP = 'gce';

    public static function enabled(): bool
    {
        return (bool) setting('gce.centre', false);
    }

    public static function number(): ?string
    {
        return setting('gce.centre_number') ?: null;
    }

    /** Whether any outside candidate is on file, so their records stay reachable with the switch off. */
    public static function hasExternals(): bool
    {
        return GceExternalCandidate::query()->exists();
    }

    /** Screens that read outside candidates' records: open while on, or while any are kept. */
    public static function readable(): bool
    {
        return self::enabled() || self::hasExternals();
    }

    /** The account the Board's money is held on until it is paid over (a third-party account, class 4). */
    public static function boardAccount(): ?ChartOfAccount
    {
        $account = ChartOfAccount::find((int) setting('gce.board_account_id'));

        return $account && $account->canPost() && (int) $account->class_number === 4 ? $account : null;
    }

    /** The income account the school's own service charge is credited to (class 7). */
    public static function serviceAccount(): ?ChartOfAccount
    {
        $account = ChartOfAccount::find((int) setting('gce.service_account_id'));

        return $account && $account->canPost() && (int) $account->class_number === 7 ? $account : null;
    }

    /** The account offered first, never saved on its own: the school confirms it. */
    public static function suggested(int $class): ?int
    {
        $codes = $class === 4 ? ['4718', '471', '4688', '467'] : ['7068', '706', '707'];
        foreach ($codes as $code) {
            $id = ChartOfAccount::postable()->where('account_code', $code)->value('id')
                ?? ChartOfAccount::postable()->where('account_code', 'like', $code.'%')->orderBy('account_code')->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        return null;
    }

    /** Save what is given; a key left out keeps its value. */
    public static function put(array $values): void
    {
        $keep = fn (string $key, string $setting) => array_key_exists($key, $values) ? $values[$key] : setting($setting);

        Setting::put('gce.centre', (bool) $keep('centre', 'gce.centre'), self::GROUP, 'bool');
        Setting::put('gce.centre_number', $keep('centre_number', 'gce.centre_number') ?: null, self::GROUP);
        foreach (['board_account_id', 'service_account_id'] as $key) {
            $id = $keep($key, 'gce.'.$key);
            Setting::put('gce.'.$key, $id ? (int) $id : null, self::GROUP, 'int');
        }
    }
}
