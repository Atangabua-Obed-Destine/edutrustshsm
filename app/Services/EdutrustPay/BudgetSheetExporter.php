<?php

namespace App\Services\EdutrustPay;

use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Services\BudgetActualsService;
use App\Services\DaybookService;
use Carbon\Carbon;
use EdutrustPay\Contract\BudgetSheet;
use EdutrustPay\Contract\Money;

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
 */
class BudgetSheetExporter
{
    public function __construct(private DaybookService $daybook, private BudgetActualsService $actuals)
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

        $summary = $this->daybook->monthlySummary($budget, $month);

        if ($summary['lines'] === []) {
            return null;
        }

        $lines = ReportingLanguage::use(fn () => $this->lines($summary['lines'], $this->onNoLine($budget, $month)));

        return BudgetSheet::build($settings['institution_ref'], $period, $sequence, gmdate('Y-m-d\TH:i:s\Z'), 'XAF', [
            'title' => (string) ($budget->title ?: $budget->budget_code ?: __('Budget')),
            'starts' => $budget->start_date->toDateString(),
            'ends' => $budget->end_date->toDateString(),
        ], $lines);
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
     * Received, the sheet then says the same as the daybook. Spent, it does not
     * have to: a supplier's bill counts here on the day of the bill and in the
     * daybook when it is paid, and a salary counts here at its full cost.
     *
     * @return array<string, array{month: float, to_date: float}>
     */
    private function onNoLine(Budget $budget, Carbon $month): array
    {
        $starts = $budget->start_date->copy()->startOfDay();
        $from = $month->copy()->startOfMonth()->max($starts)->toDateString();
        $to = $month->copy()->endOfMonth()->min($budget->end_date->copy()->endOfDay())->toDateString();

        $onSheet = BudgetLine::sheet()->where('is_header', false)->pluck('id')->flip();
        $sectionOf = BudgetLine::withoutGlobalScopes()->pluck('section', 'id');
        $found = [];

        foreach (['month' => $from, 'to_date' => $starts->toDateString()] as $column => $since) {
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
}
