<?php

namespace App\Services\EdutrustPay;

use App\Support\FeeReceipts;
use Carbon\Carbon;
use EdutrustPay\Contract\Money;
use Illuminate\Support\Facades\DB;

/**
 * Summarises one calendar month of enrolment and fee collection for a branch.
 *
 * WHY THE FIGURES HERE MATTER MORE THAN THEY LOOK
 *
 * expected_fees against collected is the arithmetic that reaches the two kinds
 * of loss a ledger cannot see: cash received and never entered, and students
 * attending who were never billed. And cash_share — the proportion taken as
 * physical cash — is the exposure measure for interception. This school records
 * payment_method on every payment, so that share is a real observation rather
 * than an estimate.
 *
 * Everything is branch-scoped explicitly. These run from the console where
 * BranchContext is inactive and the global scope is a no-op, so relying on it
 * would silently report every campus as one school.
 */
class FeeSummaryService
{
    private string $start;

    private string $end;

    public function __construct(private int $branchId, string $period)
    {
        $month = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfMonth();

        $this->start = $month->toDateString();
        $this->end = $month->copy()->endOfMonth()->toDateString();
    }

    /**
     * Students on the roll at the end of the month, each counted once.
     *
     * The same count as the students-per-class part, so the two always agree.
     * It used to count enrolment rows, which are per term and carry today's
     * status: that counted last year's promoted students again in every month
     * of the new session. See PeopleSummaryService for how a student counts.
     */
    public function enrolment(): int
    {
        return (new PeopleSummaryService($this->branchId, substr($this->start, 0, 7)))->studentCount();
    }

    /** Fees as they stood at month end: billed, set against them, still owed, received. */
    public function fees(): FeesAtMonthEnd
    {
        return new FeesAtMonthEnd($this->branchId, $this->end);
    }

    /**
     * What the school has billed, as at the end of the month.
     *
     * net_amount, so discounts, waivers and fines are all reflected — the figure
     * is what is actually owed, not the list price.
     */
    public function expectedFees(): Money
    {
        return $this->fees()->totals()['expected'];
    }

    /**
     * All money received for fees and kept, up to the end of the month.
     *
     * Cumulative rather than in-month so that it is comparable with
     * expected_fees above; a single month's receipts against a whole year's
     * billing would look like a catastrophic collection failure every month.
     *
     * Money held as a pupil's credit is in it from the day it came, and not
     * again when the credit pays a fee. So it can be more than what was paid of
     * the fees billed: the console takes the one from the other, and shows what
     * was received and is set against no fee. See FeesAtMonthEnd::received().
     */
    public function collected(): Money
    {
        return $this->fees()->received();
    }

    /**
     * The proportion of the money received for fees that came as physical cash.
     *
     * Money that really came in: a receipt paid from a pupil's credit brings
     * nothing new, and one from before the switch was received in the old
     * system, by whatever means (Payment::NON_CASH_METHODS). Neither is cash,
     * and neither is anything else, so both are left out of the two sides.
     *
     * What was refunded is not taken off here: it was received, and this is about
     * how it came in.
     *
     * Measured over the SAME WINDOW as collected() — cumulative to the end of
     * the month. A month with no receipts has no cash share of its own, and the
     * contract's enrolment block has a single required slot for it: the only
     * thing that could be sent is "0", which reads as "none of it was cash"
     * rather than "there was nothing to take".
     *
     * Returns null only when no money has ever been received.
     */
    public function cashShare(): ?string
    {
        $received = DB::table('payments as p')
            ->join('student_enrollments as e', 'e.id', '=', 'p.student_enrollment_id')
            ->joinSub(FeeReceipts::moved(null, $this->end), 'm', 'm.id', '=', 'p.id')
            ->whereRaw('COALESCE(p.branch_id, e.branch_id) = ?', [$this->branchId])
            ->selectRaw("COALESCE(SUM(p.amount * m.sign), 0) as total, COALESCE(SUM(CASE WHEN p.payment_method = 'cash' THEN p.amount * m.sign ELSE 0 END), 0) as cash")
            ->first();

        if ((float) $received->total <= 0) {
            return null;
        }

        return number_format(max(0, min(1, (float) $received->cash / (float) $received->total)), 4, '.', '');
    }

    /**
     * The part of what was billed that has been paid: what was billed less what
     * is owed, over what was billed. Money paid ahead does not raise it.
     *
     * Returns null when nothing was billed: there is no part of nothing.
     */
    public function collectionRate(): ?string
    {
        $fees = $this->fees()->totals();
        $expected = (float) $fees['expected']->value();

        return $expected > 0 ? number_format((float) $fees['settled']->value() / $expected, 4, '.', '') : null;
    }

    public function endDate(): string
    {
        return $this->end;
    }
}
