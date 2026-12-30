<?php

namespace App\Services\EdutrustPay;

use App\Models\Payment;
use App\Services\DaybookService;
use App\Support\FeeReceipts;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fee receipts as FeeReceipts has them, with one payment never counted twice.
 *
 * A receipt taken back after its month was closed counts until the day it was
 * taken back. When it was wrong in its amount, its pupil or the way it was
 * paid, the cashier types the payment again with its real date, and until that
 * day both would count: 15,000 corrected to 12,000 was 27,000 at each month end
 * in between. It happens when a month is opened again for the correction, when
 * the next month was still open, and with a new file of what was paid before
 * this system.
 *
 *   - The new receipt counts from the day the books have it: its own, or the day
 *     it was typed where its month was closed. Without books, from its own.
 *   - The old one counts until the new one does, and no longer than until it
 *     was taken back. When both fall in one month, it is gone.
 *   - A new receipt takes the place of ONE old one, never of several: see pairs().
 *
 * The daybook is a book: where the accounts have a receipt, its lines stay on
 * the days of its entries, or the money that moved would no longer be the change
 * in cash of the report beside it.
 *
 * Only for what is sent to the console: the pages of the school go on with
 * FeeReceipts.
 */
final class ReceiptsTypedAgain
{
    /** What changed() found, while one job keeps it; false where nobody does. */
    private static Collection|false|null $kept = false;

    /**
     * From here to forget(), what was typed again is looked for once and not for
     * every figure: with thirty receipts a report took a second instead of a
     * tenth. For one job and one branch only, or one opening of the settings
     * page: one process runs several, and a receipt may be corrected between
     * two. What is corrected while a job runs goes the next night.
     */
    public static function keep(): void
    {
        self::$kept = null;
    }

    public static function forget(): void
    {
        self::$kept = false;
    }

    /**
     * One row per movement, as FeeReceipts::moved() gives them: id (the
     * payment), moved_on, sign (1 in, -1 back).
     */
    public static function moved(?string $to, bool $cashOnly = true): Builder
    {
        $rows = FeeReceipts::moved(null, $to, $cashOnly);
        $changed = self::changed();

        if ($changed->isEmpty()) {
            return $rows;
        }

        $all = DB::query()->fromSub($rows, 'r')->select('r.id', 'r.moved_on', 'r.sign')->whereNotIn('r.id', $changed->keys());

        foreach ($changed as $id => $receipt) {
            foreach ([[$receipt->from, 1], [$receipt->until, -1]] as [$day, $sign]) {
                if ($day !== null && ($to === null || $day <= $to)) {
                    $all->unionAll(DB::table('payments')->where('id', $id)
                        ->when($cashOnly, fn ($q) => $q->whereNotIn('payment_method', Payment::NON_CASH_METHODS))
                        ->selectRaw('id, ? as moved_on, '.$sign.' as sign', [$day]));
                }
            }
        }

        return $all;
    }

    /**
     * The rows of the daybook here between two days, with these receipts on the
     * days they are sent for.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function daybook(DaybookService $book, string $from, string $to): Collection
    {
        $rows = $book->rows($from, $to);
        $changed = self::changed();

        if ($changed->isEmpty()) {
            return $rows;
        }

        $rows = $rows->reject(fn (array $row) => $row['source'] === 'payment' && $changed->has($row['source_id']));

        // A month of the book is read once, however many of its receipts are moved.
        $months = [];
        $receiptsOf = function (string $month) use ($book, &$months): Collection {
            return $months[$month] ??= $book->rows($month.'-01', Carbon::parse($month.'-01')->endOfMonth()->toDateString())->where('source', 'payment')->groupBy('source_id');
        };

        foreach ($changed as $id => $receipt) {
            $days = $receipt->booked_on !== null ? [$receipt->booked_on, $receipt->back_on] : [$receipt->from, $receipt->until];

            // The row is read on the day the book here has it.
            foreach ([[$days[0], $receipt->paid_on, 1], [$days[1], $receipt->back_on, -1]] as [$day, $has, $sign]) {
                if ($day !== null && $day >= $from && $day <= $to) {
                    $rows = $rows->concat($receiptsOf(substr($has, 0, 7))->get($id, collect())
                        ->filter(fn (array $row) => $row['amount'] * $sign > 0)
                        ->map(fn (array $row) => ['date' => $day] + $row));
                }
            }
        }

        return $rows->values();
    }

    /**
     * The receipts typed again, and the ones they were typed for. Few, or none.
     *
     * @return Collection<int, object{paid_on: string, back_on: ?string, booked_on: ?string, from: ?string, until: ?string}> by payment
     */
    private static function changed(): Collection
    {
        if (self::$kept instanceof Collection) {
            return self::$kept;
        }

        $changed = collect();
        $day = fn ($date) => $date === null ? null : substr((string) $date, 0, 10);
        $keep = function (object $p) use ($changed, $day) {
            if (! $changed->has($p->id)) {
                $booked = $day(self::bookedOn((int) $p->id));
                $changed[(int) $p->id] = (object) ['paid_on' => $day($p->payment_date), 'back_on' => $day($p->taken_back_on), 'booked_on' => $booked,
                    'from' => $booked ?? $day($p->payment_date), 'until' => $day($p->taken_back_on)];
            }

            return $changed[$p->id];
        };
        $typed = [];

        // A credit used is no money received: nothing is typed in its place.
        [$used, $olds] = self::receipts()->whereNotNull('p.taken_back_on')->orderBy('p.id')->get()->partition(fn (object $p) => $p->payment_method === 'student_credit');

        foreach ($olds as $old) {
            foreach (self::typedAgain($old, $day($old->taken_back_on)) as $new) {
                $typed[$new->id] ??= [$new, []];
                $typed[$new->id][1][] = $old;
            }
        }

        foreach (self::pairs($typed) as [$new, $old]) {
            $from = $keep($new)->from;

            if ($old === null) {
                continue;
            }

            // What was paid from the credit it gave had to be taken back before it, and goes with it.
            $with = $used->where('student_id', $old->student_id)->filter(fn (object $p) => $day($p->taken_back_on) === $day($old->taken_back_on));

            if ($with->isNotEmpty() && DB::table('student_credits')->where('payment_id', $old->id)->doesntExist()) {
                $with = collect();
            }

            foreach ([$old, ...$with] as $gone) {
                $of = $keep($gone);
                $of->until = min($of->until, $from);
            }
        }

        // Counted and taken off within one month: a mistake put right, as in
        // a month that is open.
        $changed->each(function (object $r) {
            if ($r->until !== null && substr($r->until, 0, 7) <= substr($r->from, 0, 7)) {
                $r->from = $r->until = null;
            }
        });

        return self::$kept === false ? $changed : self::$kept = $changed;
    }

    /**
     * Which receipt taken back each new one stands for. One, never several, or
     * the last one typed again would take with it all that was ever taken back
     * of this pupil. What was typed after an earlier day of taking back is
     * settled first. Of the rest the surest go first, in whatever order they
     * were typed. It is looked for among those that have nothing in their place
     * yet:
     *
     *   3. the same pupil, amount and day;
     *   2. two of these three the same, within one month, and taken back last
     *      before it was typed: one thing was wrong, and was put right;
     *   1. or else one of those taken back last: of the same amount, or else of
     *      the same month. Where none is left, the same pupil and day.
     *
     * Where no more than the last is known, nobody can tell a payment corrected
     * from a late one of its own, as 5,000 after 60,000 that did not come. The
     * month it is typed for is then left as near as can be to what it was: it
     * stands for the receipt that does so, or for none. That also decides
     * between two, and leaves the others alone when one receipt is typed again
     * in two parts. Each month by itself, or 25,000 taken off October would
     * leave a receipt of November counted twice.
     *
     * @param  array<int, array{object, non-empty-list<object>}>  $typed  by payment: what was typed, and all it may stand for
     * @return list<array{object, ?object}>
     */
    private static function pairs(array $typed): array
    {
        $cents = fn (object $p) => FeesAtMonthEnd::cents($p->amount);
        $on = fn (object $p, int $to = 10) => substr((string) $p->payment_date, 0, $to);
        $back = fn (object $old) => substr((string) $old->taken_back_on, 0, 10);
        $same = fn (object $new, object $old) => ($new->student_id === $old->student_id) + ($cents($new) === $cents($old)) + ($on($new) === $on($old));
        $pairs = $replaced = [];
        ksort($typed);

        foreach (collect($typed)->groupBy(fn (array $t) => max(array_map($back, $t[1])), true)->sortKeys() as $last => $group) {
            $off = [];

            foreach ([3, 2, 1] as $sure) {
                foreach ($group->diffKeys($pairs) as $id => [$new, $olds]) {
                    // By how much his month is off, with what was typed for it since that day.
                    $of = $new->student_id.'|'.$on($new, 7);
                    $sum = ($off[$of] ?? 0) + $cents($new);

                    $free = array_filter($olds, fn (object $old) => ! isset($replaced[$old->id]) && match ($sure) {
                        3 => $same($new, $old) === 3,
                        2 => $same($new, $old) === 2 && $back($old) === $last && $on($new, 7) === $on($old, 7),
                        1 => $back($old) === $last || ($new->student_id === $old->student_id && $on($new) === $on($old)),
                    });
                    $rank = fn (object $old) => [$back($old), $same($new, $old), $on($new, 7) === $on($old, 7), -abs($sum - $cents($old)), -$old->id];
                    usort($free, fn (object $a, object $b) => $rank($b) <=> $rank($a));
                    $old = $free[0] ?? null;

                    if ($old === null && $sure > 1) {
                        continue;
                    }

                    if ($old !== null && $sure === 1 && abs($sum - $cents($old)) > abs($sum)) {
                        $old = null;
                    }

                    if ($old !== null) {
                        $replaced[$old->id] = true;
                        $sum -= $cents($old);
                    }

                    $off[$of] = $sum;
                    $pairs[$id] = [$new, $old];
                }
            }
        }

        return array_values($pairs);
    }

    /**
     * What may have been typed in place of a receipt taken back, and is dated in
     * a month before that day:
     *
     *   - from that day on, for the same pupil; money paid before this system
     *     only in place of such money, or a file of it would replace a receipt;
     *   - from that day on, for another pupil: the same amount, paid the same day;
     *   - or sooner, once the month of the old one was over: the same again.
     *     Two alike typed on one day are two payments.
     *
     * Always typed after the old one: of two alike both taken back, each would
     * else stand for the other, and the money would count for neither.
     */
    private static function typedAgain(object $old, string $backOn): Collection
    {
        $paidOn = substr((string) $old->payment_date, 0, 10);
        $before = $old->payment_method === 'prior_system' ? '=' : '!=';
        $sooner = max(Carbon::parse($paidOn)->startOfMonth()->addMonth(), Carbon::parse($old->created_at ?? $paidOn)->startOfDay()->addDay());
        $same = fn ($q) => $q->where('p.amount', $old->amount)->whereDate('p.payment_date', $paidOn);

        return self::receipts()
            ->where('p.id', '>', $old->id)
            ->where('p.payment_method', '!=', 'student_credit')
            ->where(fn ($q) => $q->where('p.verification_status', 'verified')->orWhereNotNull('p.taken_back_on'))
            ->whereDate('p.payment_date', '<', substr($backOn, 0, 7).'-01')
            ->whereRaw('COALESCE(p.branch_id, e.branch_id) = ?', [$old->branch])
            ->where(fn ($q) => $q
                ->where(fn ($then) => $then->where('p.created_at', '>=', $backOn.' 00:00:00')
                    ->where(fn ($is) => $is->where(fn ($his) => $his->where('e.student_id', $old->student_id)->where('p.payment_method', $before, 'prior_system'))
                        ->orWhere($same)))
                ->orWhere(fn ($again) => $again->where('e.student_id', $old->student_id)->where($same)
                    ->where('p.created_at', '>=', $sooner->toDateTimeString())))
            ->get();
    }

    private static function receipts(): Builder
    {
        return DB::table('payments as p')->join('student_enrollments as e', 'e.id', '=', 'p.student_enrollment_id')
            ->select('p.id', 'p.payment_date', 'p.taken_back_on', 'p.amount', 'p.payment_method', 'p.created_at', 'e.student_id')
            ->selectRaw('COALESCE(p.branch_id, e.branch_id) as branch');
    }

    /** The day a receipt has in the books, null where they do not have it. */
    private static function bookedOn(int $paymentId): ?string
    {
        return DB::table('journal_entries')
            ->where('is_posted', true)->whereNull('reversed_entry_id')->whereNull('deleted_at')
            ->where(fn ($q) => $q
                ->where(fn ($fee) => $fee->whereIn('reference_type', ['fee_payment', 'arrears_collected', 'credit_applied'])
                    ->whereIn('reference_id', DB::table('payment_allocations')->where('payment_id', $paymentId)->select('id')))
                ->orWhere(fn ($credit) => $credit->where('reference_type', 'student_credit')
                    ->whereIn('reference_id', DB::table('student_credits')->where('payment_id', $paymentId)->select('id'))))
            ->min('entry_date');
    }
}
