<?php

namespace App\Support;

use App\Exceptions\ClosedPeriodException;
use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use Illuminate\Support\Carbon;

/**
 * A month that was checked and closed keeps its records, not only its ledger
 * (round 4, M7). Deleting an expense of a closed month took it off the expense
 * list and out of that month's cash book while the ledger corrected itself
 * today, so the closed month no longer agreed with its own books.
 */
class ClosedMonth
{
    /** The closed month (or year) this date falls in, by name; null while it is open. */
    public static function of(mixed $date): ?string
    {
        if (! $date) {
            return null;
        }
        $date = Carbon::parse($date)->toDateString();
        $period = AccountingPeriod::forDate($date);
        if ($period?->is_closed) {
            return $period->label;
        }
        $year = FiscalYear::forDate($date);

        return $year?->is_closed ? $year->name : null;
    }

    /** Refuse to change or remove what is dated in a closed month. */
    public static function keep(mixed $date): void
    {
        if ($month = self::of($date)) {
            throw new ClosedPeriodException(__('Nothing was changed: :month is closed, so what is dated in it can no longer be changed or deleted. Record a correction dated today, or ask an administrator to reopen the month from Fiscal Years → Months, with a reason.', ['month' => $month]));
        }
    }

    /**
     * Refuse a movement a person dates in a closed month. A receipt or an
     * expense used to be taken: it changed that month's lists and cash book,
     * while the ledger filed it today, and it could then never be removed.
     */
    public static function refuseNew(mixed $date): void
    {
        if ($month = self::of($date)) {
            throw new ClosedPeriodException(self::of(now())
                ? __('Nothing was saved: :month is closed, so nothing can be added to its cash book. An administrator can reopen it from Fiscal Years → Months, with a reason.', ['month' => $month])
                : __('Nothing was saved: :month is closed, so nothing can be added to its cash book. Date it today and say in the note what it is for.', ['month' => $month]));
        }
    }
}
