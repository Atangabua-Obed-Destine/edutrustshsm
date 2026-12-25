<?php

namespace App\Support;

use App\Models\AcademicSession;
use App\Models\PaymentPlan;
use App\Models\Setting;
use App\Models\StudentCredit;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;

/**
 * Whether a family that owes fees sees the report cards on the parent portal.
 *
 * Each school decides (24 December 2026). Untouched, results are shown and
 * the fees are followed up apart, as before. A school that keeps them back
 * keeps them for what should already have been paid: a part whose day has not
 * come, or a payment plan kept up to date, holds nothing back. A fee with no
 * day is owed from the day it is billed. The family is judged on all its fees
 * together: money already paid on a part whose day has not come counts for
 * what is due, so paying the amount shown opens the cards whichever fee the
 * money was put on. The office sees and prints every
 * card either way; one child's card can still be withheld for its own reason
 * (ResultHold).
 */
class ResultsWhenOwing
{
    public const SETTING = 'results.when_owing';

    public const SHOW = 'show';

    public const HOLD = 'hold';

    public static function hold(): bool
    {
        return Setting::get(self::SETTING, self::SHOW) === self::HOLD;
    }

    /**
     * What keeps each pupil's cards back, by pupil; a pupil who is up to date
     * is not in it, and nobody is while the school shows results to all.
     *
     * @param  iterable<int>  $studentIds
     * @return array<int, float>
     */
    public static function keptFor(iterable $studentIds): array
    {
        $ids = collect($studentIds)->filter()->unique()->values();
        if ($ids->isEmpty() || ! self::hold()) {
            return [];
        }

        // Not the year to come: it can be paid early and is no debt yet.
        $upTo = AcademicSession::current()?->start_date ?? now();
        $today = now();

        // The family is judged on all its fees together. The cashier's order
        // fills one fee before the next, so money can sit on a part of
        // January while a small fee with no day waits: what is paid ahead
        // counts for what is due (review, 25 December 2026). Hence the fees
        // with nothing left to pay that hold such money are read too.
        $owing = StudentFee::where(fn ($q) => $q->where('balance', '>', 0)
            ->orWhere(fn ($q) => $q->where('paid_amount', '>', 0)->where(fn ($q) => $q
                ->whereDate('due_date', '>=', $today->toDateString())
                ->orWhereIn('student_fees.id', PaymentPlan::whereIn('status', ['active', 'completed'])
                    ->whereHas('installments', fn ($q) => $q->where('paid_amount', '>', 0)->whereDate('due_date', '>=', $today->toDateString()))
                    ->select('student_fee_id')))))
            ->whereHas('enrollment', fn ($q) => $q->whereIn('student_id', $ids)
                ->whereIn('academic_session_id', AcademicSession::whereDate('start_date', '<=', $upTo)->select('id')))
            ->with(['enrollment:id,student_id', 'paymentPlan.installments'])
            ->get()
            ->groupBy(fn (StudentFee $fee) => $fee->enrollment->student_id)
            ->map(fn ($fees) => round($fees->sum(fn (StudentFee $fee) => $fee->toPayBy($today)) - $fees->sum(fn (StudentFee $fee) => $fee->paidAhead($today)), 2))
            ->filter(fn (float $due) => $due > 0.005);
        if ($owing->isEmpty()) {
            return [];
        }

        // Money of the family the school already holds counts as paid: every
        // credit of the pupil, whichever year it was made in, read once for
        // the whole list.
        $held = StudentCredit::available()
            ->whereIn('student_enrollment_id', StudentEnrollment::whereIn('student_id', $owing->keys())->select('id'))
            ->with('enrollment:id,student_id')
            ->get()
            ->groupBy(fn (StudentCredit $credit) => $credit->enrollment->student_id)
            ->map(fn ($credits) => (float) $credits->sum('balance'));

        return $owing
            ->map(fn (float $due, int $studentId) => round($due - ($held[$studentId] ?? 0.0), 2))
            ->filter(fn (float $due) => $due > 0.005)
            ->all();
    }
}
