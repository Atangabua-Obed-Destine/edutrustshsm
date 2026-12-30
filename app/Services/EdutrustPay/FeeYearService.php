<?php

namespace App\Services\EdutrustPay;

use Carbon\Carbon;
use EdutrustPay\Contract\Money;

/**
 * One branch's fee position for the school year a month falls in, as at the
 * end of that month: what is expected, collected, still owed and overpaid,
 * form by form and fee by fee, and how many pupils have paid. No pupil is named.
 *
 * WHICH FEES
 *
 * Fees billed on an enrolment in the session the month falls in (the latest
 * one started by month end, the same choice the students and fees charged
 * parts make), billed by month end. Arrears from earlier years stay with the
 * year they were billed in, as every screen here shows them.
 *
 * EXPECTED, COLLECTED, OWED
 *
 * Expected is the fee's net amount: original, less discount and waiver, plus
 * any fine (StudentFee::recalculate()). A fee waived in full expects nothing.
 * Collected is what VERIFIED payments dated by month end allocated to the fee:
 * this system records which payment paid which fee and when, so the month-end
 * position is exact, and a payment still awaiting verification is a claim,
 * not money. Both come from FeesAtMonthEnd, which the amounts owed and the
 * rate of collection are read from too, so the parts of a report agree: they
 * differ from this one only by the fees of earlier years. The amount collected
 * so far is more than this by the money set against no fee. Owed and overpaid
 * are worked out fee by fee, so one pupil paying too much never hides
 * another's debt.
 *
 * Amounts are worked in cents (integers) and only turned into Money at the
 * end, so no sum drifts.
 */
class FeeYearService
{
    private string $end;

    public function __construct(private int $branchId, private string $period)
    {
        $this->end = Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth()->toDateString();
    }

    /**
     * @return array{
     *     session: string,
     *     rows: list<array{level: string, category: string, expected: Money, collected: Money, owed: Money, overpaid: Money}>,
     *     students: array{paid: int, part_paid: int, not_paid: int, not_charged: int}
     * }|null  null before any session has started
     */
    public function position(): ?array
    {
        $people = new PeopleSummaryService($this->branchId, $this->period);
        $session = $people->session();

        if (! $session) {
            return null;
        }

        $fees = (new FeesAtMonthEnd($this->branchId, $this->end))->billed()
            ->leftJoin('class_sections as cs', 'cs.id', '=', 'e.class_section_id')
            ->leftJoin('forms as f', 'f.id', '=', 'cs.form_id')
            ->leftJoin('fee_categories as c', 'c.id', '=', 'sf.fee_category_id')
            ->where('e.academic_session_id', $session->id)
            ->orderBy('sf.id')
            ->get(['sf.id', 'e.student_id', 'f.name as level', 'c.name as category', 'sf.net_amount as expected', 'paid.paid as collected']);

        $rows = [];
        $students = [];

        foreach ($fees as $fee) {
            $expected = max(0, FeesAtMonthEnd::cents($fee->expected));
            $collected = max(0, FeesAtMonthEnd::cents($fee->collected ?? 0));
            $owed = max(0, $expected - $collected);
            $overpaid = max(0, $collected - $expected);

            $level = trim((string) $fee->level) !== '' ? (string) $fee->level : 'No class';
            $category = trim((string) $fee->category) !== '' ? (string) $fee->category : 'Uncategorised';
            $key = $level."\x1F".$category;

            $rows[$key] ??= ['level' => $level, 'category' => $category, 'expected' => 0, 'collected' => 0, 'owed' => 0, 'overpaid' => 0];
            $rows[$key]['expected'] += $expected;
            $rows[$key]['collected'] += $collected;
            $rows[$key]['owed'] += $owed;
            $rows[$key]['overpaid'] += $overpaid;

            $students[$fee->student_id] ??= ['collected' => 0, 'owed' => 0];
            $students[$fee->student_id]['collected'] += $collected;
            $students[$fee->student_id]['owed'] += $owed;
        }

        $counts = ['paid' => 0, 'part_paid' => 0, 'not_paid' => 0, 'not_charged' => 0];

        foreach ($students as $money) {
            $counts[$money['owed'] === 0 ? 'paid' : ($money['collected'] > 0 ? 'part_paid' : 'not_paid')]++;
        }

        // On the roll for the session, but no fee at all.
        $counts['not_charged'] = count(array_diff_key($people->studentForms(), $students));

        return [
            'session' => (string) $session->name,
            'rows' => array_values(array_map(fn (array $row) => [
                'level' => $row['level'],
                'category' => $row['category'],
                'expected' => FeesAtMonthEnd::money($row['expected']),
                'collected' => FeesAtMonthEnd::money($row['collected']),
                'owed' => FeesAtMonthEnd::money($row['owed']),
                'overpaid' => FeesAtMonthEnd::money($row['overpaid']),
            ], $rows)),
            'students' => $counts,
        ];
    }
}
