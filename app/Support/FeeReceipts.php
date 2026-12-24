<?php

namespace App\Support;

use App\Models\Payment;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Fee receipts as money that came in, day by day: what the day book, the
 * budget sheet and the monthly figures all count.
 *
 * A receipt reversed while its month was open was a mistake: it is gone from
 * its day. One reversed after its month was closed stays in that month, which
 * was checked and signed with it, and comes off on the day it was reversed
 * (taken_back_on), exactly as the ledger and the cash book have it.
 */
class FeeReceipts
{
    /**
     * One row per movement: id (the payment), moved_on, sign (1 in, -1 back).
     */
    public static function moved(?string $from = null, ?string $to = null, bool $cashOnly = true): Builder
    {
        $rows = fn (string $date, int $sign) => DB::table('payments')
            ->selectRaw("id, {$date} as moved_on, {$sign} as sign")
            ->when($cashOnly, fn ($q) => $q->whereNotIn('payment_method', Payment::NON_CASH_METHODS))
            ->when($from, fn ($q) => $q->whereDate($date, '>=', $from))
            ->when($to, fn ($q) => $q->whereDate($date, '<=', $to));

        return $rows('payment_date', 1)
            ->where(fn ($q) => $q->where('verification_status', 'verified')->orWhereNotNull('taken_back_on'))
            ->unionAll($rows('taken_back_on', -1)->whereNotNull('taken_back_on'));
    }
}
