<?php

namespace App\Services\EdutrustPay;

use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Payroll;
use App\Models\SupplierBill;
use App\Services\BudgetActualsService;
use App\Services\DaybookService;
use Carbon\Carbon;
use EdutrustPay\Contract\BudgetSheet;
use EdutrustPay\Contract\Money;
use Illuminate\Support\Facades\DB;

/**
 * One branch's budget sheet at the end of one month, as its bursar reads it.
 *
 * Built by DaybookService::monthlySummary(), the same code behind the budget sheet
 * screen here.
 *
 * THAT CODE READS EVERY BRANCH'S MONEY AT ONCE: the actuals behind it query the
 * tables directly, where the branch scope does not reach. With one branch that is
 * exactly right. With more, every campus's spending would land on each campus's
 * sheet, so the export refuses rather than send a sheet that is wrong.
 *
 * AND WHAT THE SHEET LEAVES OUT, so that it adds up to the daybook sent beside
 * it. A bill counts here on its own day and a salary at its full cost, and both
 * leave the cash on another day or for another amount; a loan is on no sheet at
 * all. Without a word on it the console sees a difference and asks the bursar.
 *
 *   - money on no budget line is a line of its own at the end of its section;
 *   - a last section, "other", holds what is no income and no spending; what was
 *     paid in cash for salaries, taxes and bills, less the cost the sheet counts
 *     for them; and whatever is still left. It is money going out: money in has
 *     a minus. The same rows, by the same names, as paxhitestbed sends.
 *
 * Income less expenditure, less capital, less other, is then the daybook's money
 * in less its money out, for the month and since the budget began.
 */
class BudgetSheetExporter
{
    private const OTHER_SECTION = 'other';

    private const NEITHER = 'Loans, capital, transfers and refunds (money in has a minus)';

    private const PAID_LESS_COST = 'Salaries, taxes and supplier bills: paid in cash, less the cost counted above';

    /** True in a school without accounts too: a receipt typed again is moved in its daybook, not on this sheet. */
    private const RECORDED_OTHERWISE = 'Counted in another month, or for another amount, in the daybook';

    /** @var array<string, array<string, int>> what moved, by branch, first and last day */
    private array $moved = [];

    public function __construct(private DaybookService $daybook, private BudgetActualsService $actuals, private DaybookExporter $book)
    {
    }

    /**
     * @return array<string, mixed>|null  null when no budget covers the month
     */
    public function document(int $branchId, string $period, int $sequence = 1): ?array
    {
        $settings = app(SettingsResolver::class)->forBranch($branchId);

        if ($settings === null) {
            throw new \RuntimeException("Branch $branchId has no EdutrustPay credentials.");
        }

        if (Branch::query()->where('is_active', true)->count() > 1) {
            throw new CannotSend('several_branches',
                'This system has more than one branch, and its budget sheet adds up every branch\'s money. '
                .'It is not sent, so that no campus\'s sheet carries another campus\'s spending.'
            );
        }

        $month = Carbon::createFromFormat('!Y-m', $period);

        $budget = Budget::withoutGlobalScopes()
            ->where('branch_id', $branchId)
            ->where('is_institutional', true)
            ->whereDate('start_date', '<=', $month->copy()->endOfMonth())
            ->whereDate('end_date', '>=', $month)
            ->orderByDesc('id')
            ->first();

        if (! $budget) {
            return null;
        }

        $lines = ReportingLanguage::use(fn () => $this->sheet($budget, $month, $branchId));

        if ($lines === []) {
            return null;
        }

        return BudgetSheet::build($settings['institution_ref'], $period, $sequence, gmdate('Y-m-d\TH:i:s\Z'), 'XAF', [
            'title' => (string) ($budget->title ?: $budget->budget_code ?: __('Budget')),
            'starts' => $budget->start_date->toDateString(),
            'ends' => $budget->end_date->toDateString(),
        ], $lines);
    }

    /** @return list<array<string, mixed>> */
    private function sheet(Budget $budget, Carbon $month, int $branchId, bool $again = false): array
    {
        $summary = $this->daybook->monthlySummary($budget, $month);

        if ($summary['lines'] === []) {
            return [];
        }

        $lines = $this->lines($summary['lines'], $this->onNoLine($budget, $month));
        $rest = $this->rest($lines, $budget, $month, $branchId);

        // What was recorded while this was being read is on one side only: read once more.
        if (isset($rest[self::RECORDED_OTHERWISE]) && ! $again) {
            $this->moved = [];

            return $this->sheet($budget, $month, $branchId, again: true);
        }

        return array_merge($lines, array_values($rest));
    }

    /**
     * The sheet as it stands here, and at the end of each section what was
     * received or spent and is on no line of it, so that the sheet adds up to
     * the money that moved.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array{month: float, to_date: float}>  $onNoLine
     * @return list<array<string, mixed>>
     */
    private function lines(array $rows, array $onNoLine): array
    {
        $money = fn ($value) => Money::of(number_format((float) $value, 2, '.', ''));
        $lines = [];

        foreach (BudgetLine::SECTIONS as $section) {
            foreach ($rows as $row) {
                if ($row['line']->section === $section) {
                    $lines[] = [
                        'code' => $row['line']->code,
                        'name' => (string) $row['line']->name,
                        'section' => $section,
                        'heading' => (bool) $row['line']->is_header,
                        'budget' => $money($row['budget']),
                        'month' => $money($row['monthly']),
                        'to_date' => $money($row['cumulative']),
                    ];
                }
            }

            $rest = $onNoLine[$section] ?? ['month' => 0.0, 'to_date' => 0.0];

            if (abs($rest['month']) >= 0.005 || abs($rest['to_date']) >= 0.005) {
                $lines[] = [
                    'code' => null, 'name' => __('Not on a budget line'), 'section' => $section, 'heading' => false,
                    'budget' => Money::zero(), 'month' => $money($rest['month']), 'to_date' => $money($rest['to_date']),
                ];
            }
        }

        return $lines;
    }

    /**
     * What moved and is on no line: money whose category has no line, or a line
     * since taken off the sheet, and bank charges and differences found at a
     * count, which never have one.
     *
     * @return array<string, array{month: float, to_date: float}>
     */
    private function onNoLine(Budget $budget, Carbon $month): array
    {
        $onSheet = BudgetLine::sheet()->where('is_header', false)->pluck('id')->flip();
        $sectionOf = BudgetLine::withoutGlobalScopes()->pluck('section', 'id');
        $found = [];

        foreach ($this->days($budget, $month) as $column => [$since, $to]) {
            $actuals = $this->actuals->forPeriod($since, $to);
            $byHand = AccountMoney::earnedAndSpent($since, $to);
            $add = function (string $section, float $amount) use (&$found, $column) {
                $found[$section] ??= ['month' => 0.0, 'to_date' => 0.0];
                $found[$section][$column] += $amount;
            };

            $add(BudgetLine::SECTION_INCOME, $byHand['income']);
            $add(BudgetLine::SECTION_EXPENDITURE, $byHand['expenditure']);

            foreach ($actuals['unallocated'] as $source => $amount) {
                $add(in_array($source, ['fees', 'incomes'], true) ? BudgetLine::SECTION_INCOME : BudgetLine::SECTION_EXPENDITURE, (float) $amount);
            }

            foreach ($actuals['lines'] as $id => $amount) {
                if (! $onSheet->has($id)) {
                    $add((string) ($sectionOf[$id] ?? BudgetLine::SECTION_EXPENDITURE), (float) $amount);
                }
            }
        }

        return $found;
    }

    /**
     * The first and last day each column of the sheet counts, as monthlySummary() does.
     *
     * @return array{month: array{string, string}, to_date: array{string, string}}
     */
    private function days(Budget $budget, Carbon $month): array
    {
        $starts = $budget->start_date->copy()->startOfDay();
        $to = $month->copy()->endOfMonth()->min($budget->end_date->copy()->endOfDay())->toDateString();

        return ['month' => [$month->copy()->startOfMonth()->max($starts)->toDateString(), $to], 'to_date' => [$starts->toDateString(), $to]];
    }

    /**
     * The rows that lead from the sheet's own lines to the money that moved.
     *
     * @param  list<array<string, mixed>>  $lines  the sheet, with what is on no line of it
     * @return array<string, array<string, mixed>>
     */
    private function rest(array $lines, Budget $budget, Carbon $month, int $branchId): array
    {
        $rest = [];

        foreach ($this->days($budget, $month) as $column => [$from, $to]) {
            $total = fn (string $section) => array_sum(array_map(
                fn (array $l) => $l['section'] === $section && ! $l['heading'] ? FeesAtMonthEnd::cents($l[$column]->value()) : 0, $lines));
            $moved = $this->moved($branchId, $from, $to);

            $neither = -$moved['neither'];
            $paidLessCost = -$moved['later'] - $this->costCountedElsewhen($from, $to);

            // Nothing should be left, both sides being read from the same
            // records. If something ever is, it is said and not hidden.
            $left = $total(BudgetLine::SECTION_INCOME) - $total(BudgetLine::SECTION_EXPENDITURE) - $total(BudgetLine::SECTION_CAPITAL)
                - $neither - $paidLessCost - array_sum($moved);

            foreach ([self::NEITHER => $neither, self::PAID_LESS_COST => $paidLessCost, self::RECORDED_OTHERWISE => $left] as $name => $cents) {
                $rest[$name][$column] = $cents;
            }
        }

        $rows = [];
        foreach (array_filter($rest, fn (array $l) => $l['month'] !== 0 || $l['to_date'] !== 0) as $name => $l) {
            $rows[$name] = ['code' => null, 'name' => __($name), 'section' => self::OTHER_SECTION, 'heading' => false, 'budget' => Money::zero(),
                'month' => FeesAtMonthEnd::money($l['month']), 'to_date' => FeesAtMonthEnd::money($l['to_date'])];
        }

        return $rows;
    }

    /**
     * What the sheet counts for salaries and suppliers' bills, by the rules of
     * BudgetActualsService: a salary at its full cost on the day it was paid, an
     * approved bill on the day of the bill.
     */
    private function costCountedElsewhen(string $from, string $to): int
    {
        $salaries = DB::table('payrolls')->where('status', Payroll::STATUS_PAID)
            ->whereDate('pay_date', '>=', $from)->whereDate('pay_date', '<=', $to)
            ->selectRaw('SUM(CASE WHEN total_cost > 0 THEN total_cost ELSE gross_salary END) as cost')->value('cost');

        $bills = DB::table('supplier_bill_lines as l')->join('supplier_bills as b', 'b.id', '=', 'l.supplier_bill_id')
            ->where('b.status', SupplierBill::APPROVED)->where('b.kind', 'bill')->whereNotNull('l.expense_category_id')
            ->whereDate('b.bill_date', '>=', $from)->whereDate('b.bill_date', '<=', $to)
            ->sum('l.amount');

        return FeesAtMonthEnd::cents($salaries) + FeesAtMonthEnd::cents($bills);
    }

    /**
     * What moved in the daybook over some days, month by month: each month is
     * read once however many sheets need it.
     *
     * @return array{as_counted: int, later: int, neither: int}
     */
    private function moved(int $branchId, string $from, string $to): array
    {
        $sums = ['as_counted' => 0, 'later' => 0, 'neither' => 0];

        for ($start = Carbon::parse($from); $start->toDateString() <= $to; $start = $start->copy()->addMonthNoOverflow()->startOfMonth()) {
            $days = [$start->toDateString(), min($to, $start->copy()->endOfMonth()->toDateString())];

            foreach ($this->moved[$branchId.'|'.implode('|', $days)] ??= $this->book->moved($branchId, ...$days) as $what => $cents) {
                $sums[$what] += $cents;
            }
        }

        return $sums;
    }
}
