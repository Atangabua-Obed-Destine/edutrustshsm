<?php

namespace App\Services\EdutrustPay;

use App\Support\FeeCalendar;
use Carbon\Carbon;
use EdutrustPay\Contract\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One branch's fees as they stood at the end of a month: what had been billed
 * by then, what had been set against it by then, what was left to pay, and all
 * the money received.
 *
 * Every fee figure sent to the console is taken from here, so billed,
 * collected, owed and the fee position for the year cannot disagree.
 *
 * BILLED BY THEN: the fee was typed, or a first receipt was set against it, by
 * month end, for a school year that had begun by then. A school often takes the
 * money first and types its bills later: the pupil owed the fee all the same.
 * Next year's fees, billed when a pupil is promoted in June, are no debt yet, as
 * every screen here has it. The amount is the fee's net amount: less its
 * discount and waiver, plus any fine.
 *
 * PAID BY THEN: what verified receipts dated by month end were set against the
 * fee. A receipt taken back after its month was closed counts until the day it
 * was taken back, as the ledger and the cash book have it (FeeReceipts), or
 * until the same payment typed again takes its place (ReceiptsTypedAgain). Money
 * held as a pupil's credit is not set against a fee until it is used, so no
 * franc is ever counted twice.
 *
 * RECEIVED BY THEN: every franc that came in for fees and was kept, set against
 * a fee or not. See received().
 *
 * The balance on the fee itself is today's, and was sent for months long past:
 * a debt paid in November had disappeared from September.
 *
 * Amounts are worked in cents. Queried by branch directly: the branch scope is
 * inactive when this runs from the scheduler.
 */
class FeesAtMonthEnd
{
    public function __construct(private int $branchId, private string $end)
    {
    }

    /** What had been set against each fee by month end, and since when: student_fee_id, paid, first_on. */
    public function paid(): Builder
    {
        return DB::table('payment_allocations as pa')
            ->joinSub(ReceiptsTypedAgain::moved($this->end, cashOnly: false), 'm', 'm.id', '=', 'pa.payment_id')
            ->groupBy('pa.student_fee_id')
            ->selectRaw('pa.student_fee_id, SUM(pa.amount * m.sign) as paid, MIN(m.moved_on) as first_on');
    }

    /** The fees billed by month end, joined to their enrolment (e) and to what was paid (paid). */
    public function billed(): Builder
    {
        return DB::table('student_fees as sf')
            ->join('student_enrollments as e', 'e.id', '=', 'sf.student_enrollment_id')
            ->leftJoin('academic_sessions as y', 'y.id', '=', 'e.academic_session_id')
            ->leftJoinSub($this->paid(), 'paid', 'paid.student_fee_id', '=', 'sf.id')
            ->where('sf.branch_id', $this->branchId)
            ->where(fn ($q) => $q->whereDate('sf.created_at', '<=', $this->end)->orWhereNotNull('paid.first_on'))
            ->where(fn ($q) => $q->whereNull('y.start_date')->orWhereDate('y.start_date', '<=', $this->end));
    }

    /**
     * What was billed, and how much of it was paid: what is not owed any more.
     * Money over what a fee asks for pays none of the others.
     *
     * @return array{fees: int, expected: Money, settled: Money}
     */
    public function totals(): array
    {
        $row = $this->billed()->selectRaw('COUNT(*) as fees, COALESCE(SUM(sf.net_amount), 0) as expected, '
            .'COALESCE(SUM(CASE WHEN COALESCE(paid.paid, 0) <= 0 THEN 0 WHEN paid.paid < sf.net_amount THEN paid.paid ELSE sf.net_amount END), 0) as settled')->first();

        return [
            'fees' => (int) $row->fees,
            'expected' => self::money(self::cents($row->expected)),
            'settled' => self::money(self::cents($row->settled)),
        ];
    }

    /**
     * All the money received for fees and kept, up to month end: money set
     * against fees, money held as credit or paid ahead, and money paid before
     * the school began to use this system. Using a credit is not receiving money
     * again. A refund takes the money off on the day of the refund.
     *
     * A receipt belongs to its own branch, or to its pupil's where it names
     * none, as a refund does.
     */
    public function received(): Money
    {
        $receipts = DB::table('payments as p')
            ->join('student_enrollments as e', 'e.id', '=', 'p.student_enrollment_id')
            ->joinSub(ReceiptsTypedAgain::moved($this->end, cashOnly: false), 'm', 'm.id', '=', 'p.id')
            ->where('p.payment_method', '!=', 'student_credit')
            ->whereRaw('COALESCE(p.branch_id, e.branch_id) = ?', [$this->branchId])
            ->selectRaw('COALESCE(SUM(p.amount * m.sign), 0) as total')
            ->value('total');

        $refunds = DB::table('student_credit_refunds as r')
            ->join('student_credits as c', 'c.id', '=', 'r.student_credit_id')
            ->join('student_enrollments as e', 'e.id', '=', 'c.student_enrollment_id')
            ->where('r.status', 'processed')
            ->whereDate('r.processed_at', '<=', $this->end)
            ->where('e.branch_id', $this->branchId)
            ->sum('r.amount');

        return self::money(max(0, self::cents($receipts) - self::cents($refunds)));
    }

    /**
     * What was still owed, by how long it was past its day.
     *
     * Each part of a fee is aged from its own day, as on the school's ageing
     * page. The one difference: a fee with no day at all is aged from the day it
     * was billed, or first paid on where it was typed later. The school's page
     * keeps it as not yet late, for want of a day; sent to the body, that made a
     * debt of two years look like a new one.
     *
     * @return array{total: Money, ageing: array{0_30: Money, 31_60: Money, 61_90: Money, 90_plus: Money}}
     */
    public function owed(): array
    {
        $fees = $this->billed()
            ->whereRaw('sf.net_amount > COALESCE(paid.paid, 0)')
            ->orderBy('sf.id')
            ->get(['sf.id', 'sf.net_amount', 'sf.fine_amount', 'sf.balance', 'sf.due_date', 'sf.instalments', 'sf.created_at', 'paid.paid', 'paid.first_on']);

        $plans = $this->plans();
        $buckets = ['0_30' => 0, '31_60' => 0, '61_90' => 0, '90_plus' => 0];

        foreach ($fees as $fee) {
            foreach ($this->parts($fee, $plans->get($fee->id)) as [$due, $cents]) {
                $buckets[self::bucket(self::daysLate((string) $due, $this->end))] += $cents;
            }
        }

        // The total is the sum of the ages, so the two can never disagree.
        return ['total' => self::money(array_sum($buckets)), 'ageing' => array_map(self::money(...), $buckets)];
    }

    /**
     * What was left to pay on a fee and by when, as StudentFee::unpaidParts()
     * has it today: a payment plan agreed with the family first, else the
     * class's days, else the fee's own.
     *
     * @return list<array{0: string, 1: int}> day, cents
     */
    private function parts(object $fee, ?Collection $plan): array
    {
        $net = self::cents($fee->net_amount);
        $paid = min($net, max(0, self::cents($fee->paid ?? 0)));
        $left = $net - $paid;
        $own = $fee->due_date ?: min(array_filter([substr((string) $fee->created_at, 0, 10), substr((string) $fee->first_on, 0, 10)]));
        $parts = [];

        if ($plan) {
            // A plan is paid from its first instalment on, so what was left was its last ones.
            foreach ($plan->reverse() as $instalment) {
                $part = min($left, self::cents($instalment->amount));
                $left -= $part;
                $parts[] = [$instalment->due_date, $part];
            }
        } elseif ($days = FeeCalendar::spread(json_decode((string) $fee->instalments, true) ?: null, max(0, (float) $fee->net_amount - (float) $fee->fine_amount))) {
            foreach ($days as $day) {
                $amount = self::cents($day['amount']);
                $part = min($left, $amount - min($paid, $amount));
                $paid -= min($paid, $amount);
                $left -= $part;
                $parts[] = [$day['due'], $part];
            }
            // A fine is due with the first part not yet paid.
            $own = collect($parts)->first(fn ($p) => $p[1] > 0)[0] ?? $own;
        }

        $parts[] = [$own, $left];

        return array_values(array_filter($parts, fn (array $part) => $part[1] > 0));
    }

    /**
     * The payment plans in force at month end, their instalments in order. A
     * plan made later did not rule then; one paid to the end since did, unless
     * the fee owes again and the plan no longer covers it.
     *
     * @return Collection<int, Collection<int, object>> fee id => instalments
     */
    private function plans(): Collection
    {
        return DB::table('payment_plans as p')
            ->join('student_fees as sf', 'sf.id', '=', 'p.student_fee_id')
            ->join('payment_plan_installments as i', 'i.payment_plan_id', '=', 'p.id')
            ->where('sf.branch_id', $this->branchId)
            ->whereDate('p.created_at', '<=', $this->end)
            ->where(fn ($q) => $q->where('p.status', 'active')
                ->orWhere(fn ($done) => $done->where('p.status', 'completed')->where('sf.balance', '<=', 0.005)))
            ->where('i.status', '!=', 'cancelled')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_plans as later')
                ->whereColumn('later.student_fee_id', 'p.student_fee_id')->whereColumn('later.id', '>', 'p.id')
                ->whereDate('later.created_at', '<=', $this->end))
            ->orderBy('i.due_date')->orderBy('i.id')
            ->get(['p.student_fee_id', 'i.due_date', 'i.amount'])
            ->groupBy('student_fee_id');
    }

    /**
     * How many days past its day something still owed was at a month's end. In
     * the month still running that is today: counted to its last day, a bill 21
     * days late on the 2nd was sent as more than 30 days late.
     */
    public static function daysLate(string $due, string $monthEnd): int
    {
        return max(0, (int) Carbon::parse(substr($due, 0, 10))->diffInDays(Carbon::parse($monthEnd)->min(Carbon::today()), false));
    }

    /** The contract's age for a number of days: 0 to 30, 31 to 60, 61 to 90, more. */
    public static function bucket(int $days): string
    {
        return match (true) {
            $days <= 30 => '0_30',
            $days <= 60 => '31_60',
            $days <= 90 => '61_90',
            default => '90_plus',
        };
    }

    public static function cents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function money(int $cents): Money
    {
        return Money::of(sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100));
    }
}
