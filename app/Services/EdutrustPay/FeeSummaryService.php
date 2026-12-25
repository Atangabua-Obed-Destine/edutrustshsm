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

    /** Fees as they stood at month end: billed, set against them, still owed. */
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
     * What has been set against those fees, cumulatively to the end of the month.
     *
     * Cumulative rather than in-month so that it is comparable with
     * expected_fees above; a single month's receipts against a whole year's
     * billing would look like a catastrophic collection failure every month.
     *
     * What was set against fees, not every receipt added up. Money paid over
     * what was owed is held as the pupil's credit and pays another fee later;
     * adding up receipts counted it on arrival and again when the credit was
     * used, and a school could show more collected than billed. Counted this
     * way it agrees with the fee position for the year.
     */
    public function collected(): Money
    {
        return $this->fees()->totals()['collected'];
    }

    /**
     * The proportion of the money received for fees that came as physical cash.
     *
     * Money that really came in: a receipt paid from a pupil's credit brings
     * nothing new, and one from before the switch was received in the old
     * system, by whatever means (Payment::NON_CASH_METHODS). Neither is cash,
     * and neither is anything else, so both are left out of the two sides.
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
            ->joinSub(FeeReceipts::moved(null, $this->end), 'm', 'm.id', '=', 'p.id')
            ->where('p.branch_id', $this->branchId)
            ->selectRaw("COALESCE(SUM(p.amount * m.sign), 0) as total, COALESCE(SUM(CASE WHEN p.payment_method = 'cash' THEN p.amount * m.sign ELSE 0 END), 0) as cash")
            ->first();

        if ((float) $received->total <= 0) {
            return null;
        }

        return number_format(max(0, min(1, (float) $received->cash / (float) $received->total)), 4, '.', '');
    }

    public function collectionRate(Money $expected, Money $collected): string
    {
        $expectedFloat = (float) $expected->value();

        if ($expectedFloat <= 0) {
            return '0';
        }

        return number_format(min(1, (float) $collected->value() / $expectedFloat), 4, '.', '');
    }

    public function endDate(): string
    {
        return $this->end;
    }
}
