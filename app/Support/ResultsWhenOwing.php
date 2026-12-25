<?php

namespace App\Support;

use App\Models\AcademicSession;
use App\Models\Setting;
use App\Models\StudentCredit;
use App\Models\StudentFee;

/**
 * Whether a family that owes fees sees the report cards on the parent portal.
 *
 * Each school decides (24 December 2026). Untouched, results are shown and
 * the fees are followed up apart, as before. A school that keeps them back
 * keeps them for what should already have been paid: a part whose day has not
 * come, or a payment plan kept up to date, holds nothing back. A fee with no
 * day is owed from the day it is billed. The office sees and prints every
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

        return StudentFee::where('balance', '>', 0)
            ->whereHas('enrollment', fn ($q) => $q->whereIn('student_id', $ids)
                ->whereIn('academic_session_id', AcademicSession::whereDate('start_date', '<=', $upTo)->select('id')))
            ->with(['enrollment:id,student_id', 'paymentPlan.installments'])
            ->get()
            ->groupBy(fn (StudentFee $fee) => $fee->enrollment->student_id)
            ->map(function ($fees) {
                $due = $fees->sum(fn (StudentFee $fee) => $fee->toPayBy(now()));

                // Money of the family the school already holds counts as paid.
                return $due > 0 ? round($due - StudentCredit::availableFor($fees->first()->student_enrollment_id), 2) : 0.0;
            })
            ->filter(fn (float $due) => $due > 0.005)
            ->all();
    }
}
