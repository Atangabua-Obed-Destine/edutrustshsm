<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Budget;
use App\Models\BudgetAllocation;
use App\Models\BudgetLine;
use App\Models\PaymentAccountTransaction;
use App\Models\Payroll;
use App\Models\StaffLoan;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use App\Support\FeeReceipts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The cash book.
 *
 * A bursar keeps a livre de caisse: every franc that came in or went out, one
 * row each, in date order, with a running balance and a monthly total under
 * each heading. Nothing in it is typed twice. Every row already exists
 * somewhere in the system — a fee receipt, an income, an expense, a salary
 * paid, a supplier's payment, an advance to staff, an asset sold — and this
 * presents them in the shape the bursar already keeps on paper. What a cash
 * box or bank was given or lost with no record of its own, a deposit or a
 * withdrawal typed on the account, is in the book too. A transfer between two
 * of the school's accounts is not: nothing came in and nothing went out.
 *
 * Only money that moved is in the book. A receipt settled from a pupil's
 * credit brought no cash, a payment still waiting for the accountant's
 * approval is not cash yet, and a reversed receipt is kept as a record but no
 * longer counts (see Support\FeeReceipts for one reversed after its month was
 * closed). Salaries enter on the day they were paid, at the net amount
 * that actually left the cash, not at the gross cost the ledger carries.
 *
 * The analysis headings are the system's own categories — fee categories and
 * income categories on the way in, expense categories and salaries on the way
 * out — so there is no mapping to maintain and no row that cannot be placed.
 *
 * What an account held on the day it was opened here is in the book, so that
 * the book agrees with the box, but it is a balance and not money received:
 * the year's figures start from it and never add it to the income.
 */
class DaybookService
{
    public const IN = 'in';
    public const OUT = 'out';

    /** What an account already held when it was opened: a balance, not income. */
    public const OPENING = 'opening';

    /** Records that move a cash box or bank only when they name one. */
    private const MAY_NAME_NO_ACCOUNT = ['payment', 'income', 'expense', 'payroll', 'refund', 'remittance', 'loan'];

    /**
     * Every cash movement between two dates, in date order.
     *
     * @return Collection<int, array{
     *   date: string, ref: string, description: string, party: ?string,
     *   method: ?string, direction: string, amount: float,
     *   heading: string, source: string, source_id: int, account_id: ?int,
     *   split: array<string, float>
     * }>
     */
    public function rows(string $from, string $to): Collection
    {
        return collect()
            ->merge($this->feeRows($from, $to))
            ->merge($this->incomeRows($from, $to))
            ->merge($this->expenseRows($from, $to))
            ->merge($this->payrollRows($from, $to))
            ->merge($this->refundRows($from, $to))
            ->merge($this->remittanceRows($from, $to))
            ->merge($this->supplierRows($from, $to))
            ->merge($this->loanRows($from, $to))
            ->merge($this->assetSaleRows($from, $to))
            ->merge($this->gceRows($from, $to))
            ->merge($this->accountRows($from, $to))
            ->sortBy([['date', 'asc'], ['source', 'asc'], ['source_id', 'asc']])
            ->values();
    }

    /* ------------------------------------------------------------ the sheet */

    /**
     * One month of the book summarised the way the bursar's workbook does it:
     * Budget · Monthly · B/F · Cumulative · Balance, line by line of the
     * Income & Expenditure sheet.
     *
     * B/F is the cumulative to the end of the previous month within the same
     * sheet, so the first month of a sheet opens at zero rather than
     * inheriting last year's total. Balance is what is left of the budget:
     * headroom on expenditure, the shortfall still to collect on income.
     *
     * Figures come from BudgetActualsService — the one place that decides
     * where money lands on a line — so this agrees with the sheet by
     * construction.
     *
     * @return array{
     *   lines: array<int, array{line: BudgetLine, budget: float, monthly: float, brought: float, cumulative: float, balance: float}>,
     *   totals: array<string, array<string, float>>, group_ends: array<int, BudgetLine>,
     *   profit_centres: array<string, array{income: float, expenditure: float, margin: float}>, unallocated: float
     * }
     */
    public function monthlySummary(Budget $budget, Carbon $month): array
    {
        $actuals = app(BudgetActualsService::class);
        $sheetStart = $budget->start_date->copy()->startOfDay();
        $sheetEnd = $budget->end_date->copy()->endOfDay();

        $from = $month->copy()->startOfMonth()->max($sheetStart);
        $to = $month->copy()->endOfMonth()->min($sheetEnd);

        $monthResult = $actuals->forPeriod($from->toDateString(), $to->toDateString());
        $monthly = $monthResult['lines'];

        $priorEnd = $from->copy()->subDay();
        $brought = $priorEnd->gte($sheetStart)
            ? $actuals->forPeriod($sheetStart->toDateString(), $priorEnd->toDateString())['lines']
            : [];

        $budgeted = BudgetAllocation::where('budget_id', $budget->id)->whereNotNull('budget_line_id')
            ->pluck('allocated_amount', 'budget_line_id')->map(fn ($v) => (float) $v)->all();

        $sheetLines = BudgetLine::sheet();
        $monthly = BudgetLine::rollUp($sheetLines, $monthly);
        $brought = BudgetLine::rollUp($sheetLines, $brought);
        $budgeted = BudgetLine::rollUp($sheetLines, $budgeted);

        $lines = [];
        $totals = [];
        foreach (BudgetLine::SECTIONS as $section) {
            $totals[$section] = ['budget' => 0.0, 'monthly' => 0.0, 'brought' => 0.0, 'cumulative' => 0.0];
        }

        foreach ($sheetLines as $line) {
            $m = (float) ($monthly[$line->id] ?? 0);
            $b = (float) ($brought[$line->id] ?? 0);
            $plan = (float) ($budgeted[$line->id] ?? 0);

            $lines[$line->id] = [
                'line' => $line,
                'budget' => $plan,
                'monthly' => $m,
                'brought' => $b,
                'cumulative' => $m + $b,
                'balance' => $plan - ($m + $b),
            ];

            // A heading already contains its lines; adding it to the section
            // total would count that money twice.
            if (! $line->is_header) {
                $totals[$line->section]['budget'] += $plan;
                $totals[$line->section]['monthly'] += $m;
                $totals[$line->section]['brought'] += $b;
                $totals[$line->section]['cumulative'] += $m + $b;
            }
        }

        return [
            'lines' => $lines,
            'totals' => $totals,
            'group_ends' => BudgetLine::groupEnds($sheetLines),
            'profit_centres' => $this->profitCentres($lines),
            'unallocated' => array_sum($monthResult['unallocated']),
        ];
    }

    /**
     * Trading activities, paired: lines sharing a profit-centre name, income
     * against expenditure, so the margin per activity is visible. Nothing
     * here is added to any total.
     *
     * @param  array<int, array>  $summaryLines
     * @return array<string, array{income: float, expenditure: float, margin: float}>
     */
    public function profitCentres(array $summaryLines): array
    {
        $centres = [];
        foreach ($summaryLines as $row) {
            $line = $row['line'];
            $name = trim((string) $line->profit_centre);
            if ($line->is_header || $name === '') {
                continue;
            }
            $centres[$name] ??= ['income' => 0.0, 'expenditure' => 0.0, 'margin' => 0.0];
            $side = $line->section === BudgetLine::SECTION_INCOME ? 'income' : 'expenditure';
            $centres[$name][$side] += $row['cumulative'];
        }
        foreach ($centres as $name => $c) {
            $centres[$name]['margin'] = $c['income'] - $c['expenditure'];
        }
        ksort($centres);

        return $centres;
    }

    /**
     * The months a sheet spans, in order.
     *
     * @return array<int, Carbon>
     */
    public function monthsFor(Budget $budget): array
    {
        $months = [];
        foreach (CarbonPeriod::create($budget->start_date->copy()->startOfMonth(), '1 month', $budget->end_date) as $start) {
            $months[] = $start->copy();
        }

        return $months;
    }

    /**
     * Which line each row of the book belongs to — the analysis column.
     *
     * The same rules as BudgetActualsService: a line named on the row wins,
     * then the category's mapping; tuition goes by the pupil's level; paid
     * salaries go to the payroll line. A row with no line is money the sheet
     * cannot report, and is marked rather than dropped.
     *
     * @param  Collection<int, array>  $rows
     * @return Collection<int, array>  the same rows with 'lines' (line id|'' => amount) and 'line' (?BudgetLine, or null when mixed/none)
     */
    public function analyse(Collection $rows): Collection
    {
        $lines = BudgetLine::query()->get()->keyBy('id');
        $mappings = DB::table('default_account_mappings')->whereNotNull('budget_line_id')
            ->get(['mapping_type', 'category_id', 'budget_line_id'])
            ->keyBy(fn ($m) => $m->mapping_type.':'.$m->category_id);
        $levelLines = $lines->where('status', true)->where('is_header', false)->whereNotNull('school_level')->pluck('id', 'school_level');
        $payrollLine = $lines->where('status', true)->where('is_header', false)->where('is_payroll', true)->first()?->id;

        $ids = fn (string $source) => $rows->where('source', $source)->pluck('source_id')->all();

        $own = [
            'income' => DB::table('incomes')->whereIn('id', $ids('income'))->pluck('budget_line_id', 'id'),
            'expense' => DB::table('expenses')->whereIn('id', $ids('expense'))->pluck('budget_line_id', 'id'),
        ];
        $categoryOf = [
            'income' => DB::table('incomes')->whereIn('id', $ids('income'))->pluck('category_id', 'id'),
            'expense' => DB::table('expenses')->whereIn('id', $ids('expense'))->pluck('category_id', 'id'),
        ];

        $feeSplits = DB::table('payment_allocations as a')
            ->join('student_fees as f', 'f.id', '=', 'a.student_fee_id')
            ->join('fee_categories as c', 'c.id', '=', 'f.fee_category_id')
            ->leftJoin('student_enrollments as se', 'se.id', '=', 'f.student_enrollment_id')
            ->leftJoin('class_sections as cs', 'cs.id', '=', 'se.class_section_id')
            ->leftJoin('forms as fm', 'fm.id', '=', 'cs.form_id')
            ->whereIn('a.payment_id', $ids('payment'))
            ->selectRaw('a.payment_id, c.id as category_id, c.is_tuition, fm.level, SUM(a.amount) as amount')
            ->groupBy('a.payment_id', 'c.id', 'c.is_tuition', 'fm.level')
            ->get()
            ->groupBy('payment_id');

        // A deposit or withdrawal whose reason is a cost or an income of the
        // school (bank charges, a shortage, a surplus) went to class 6 or 7 of
        // the ledger and is on no line of the sheet. A loan or the owner's
        // money is neither, and stays outside the analysis.
        $offSheet = DB::table('payment_account_transactions as t')
            ->join('chart_of_accounts as c', 'c.id', '=', 't.chart_of_account_id')
            ->whereIn('t.id', $ids('account'))
            ->where(fn ($q) => $q->where('c.account_code', 'like', '6%')->orWhere('c.account_code', 'like', '7%'))
            ->pluck('t.id')->flip();

        return $rows->map(function (array $row) use ($lines, $mappings, $levelLines, $payrollLine, $own, $categoryOf, $feeSplits, $offSheet) {
            $byLine = [];
            $add = function (?int $lineId, float $amount) use (&$byLine) {
                $key = $lineId ?: '';
                $byLine[$key] = ($byLine[$key] ?? 0) + $amount;
            };

            switch ($row['source']) {
                case 'income':
                case 'expense':
                    $lineId = $own[$row['source']][$row['source_id']] ?? null;
                    if (! $lineId) {
                        $category = $categoryOf[$row['source']][$row['source_id']] ?? null;
                        $lineId = $mappings[$row['source'].':'.$category]->budget_line_id ?? null;
                    }
                    $add($lineId ? (int) $lineId : null, $row['amount']);
                    break;
                case 'payroll':
                    $add($payrollLine ? (int) $payrollLine : null, $row['amount']);
                    break;
                case 'payment':
                    $placed = 0.0;
                    $sign = $row['amount'] < 0 ? -1 : 1;   // reversed after its month was closed
                    foreach ($feeSplits->get($row['source_id'], collect()) as $split) {
                        $lineId = null;
                        if ($split->is_tuition && $split->level && isset($levelLines[$split->level])) {
                            $lineId = (int) $levelLines[$split->level];
                        } elseif (isset($mappings['fee_payment:'.$split->category_id])) {
                            $lineId = (int) $mappings['fee_payment:'.$split->category_id]->budget_line_id;
                        }
                        $add($lineId, $sign * (float) $split->amount);
                        $placed += (float) $split->amount;
                    }
                    if ($placed + 0.009 < abs($row['amount'])) {
                        $add(null, $sign * (abs($row['amount']) - $placed));
                    }
                    break;
                case 'account':
                    if ($offSheet->has($row['source_id'])) {
                        $add(null, $row['amount']);
                    }
                    break;
            }

            $keys = array_keys($byLine);
            $row['lines'] = $byLine;
            $row['line'] = count($keys) === 1 && $keys[0] !== '' ? $lines->get((int) $keys[0]) : null;
            $row['analysis'] = collect($byLine)->map(fn ($amount, $key) => ($key === '' ? __('none') : ($lines->get((int) $key)?->code ?? $key)))->join(' + ');
            $row['unanalysed'] = (float) ($byLine[''] ?? 0);

            return $row;
        });
    }

    /**
     * The book for one month: rows with a running balance, and the totals.
     *
     * The balance brought forward is every movement before the month, from the
     * opening of the chosen year. A bursar's cash book restarts each financial
     * year, so the year's opening is the natural zero.
     *
     * @return array{
     *   rows: Collection, brought_forward: float, total_in: float, total_out: float,
     *   closing: float, headings: array{in: array<string, float>, out: array<string, float>},
     *   unlinked: array{count: int, amount: float}
     * }
     */
    public function book(Carbon $month, Carbon $yearStart): array
    {
        $from = $month->copy()->startOfMonth();
        $to = $month->copy()->endOfMonth();

        $broughtForward = $from->gt($yearStart)
            ? $this->net($yearStart->toDateString(), $from->copy()->subDay()->toDateString())
            : 0.0;

        $rows = $this->analyse($this->rows($from->toDateString(), $to->toDateString()));

        $balance = $broughtForward;
        $in = 0.0;
        $out = 0.0;
        $headings = [self::IN => [], self::OUT => []];

        $rows = $rows->map(function (array $row) use (&$balance, &$in, &$out, &$headings) {
            if ($row['direction'] === self::IN) {
                $in += $row['amount'];
                $balance += $row['amount'];
            } else {
                $out += $row['amount'];
                $balance -= $row['amount'];
            }

            foreach ($row['split'] as $heading => $amount) {
                $headings[$row['direction']][$heading] = ($headings[$row['direction']][$heading] ?? 0) + $amount;
            }

            $row['balance'] = $balance;

            return $row;
        });

        arsort($headings[self::IN]);
        arsort($headings[self::OUT]);

        return [
            'rows' => $rows,
            // Money the book has and no cash box or bank balance moved with.
            'unlinked' => $this->unlinkedSummary($rows),
            'brought_forward' => $broughtForward,
            'total_in' => $in,
            'total_out' => $out,
            'closing' => $balance,
            'headings' => $headings,
            'unanalysed' => ['count' => $rows->where('unanalysed', '!=', 0)->count(), 'amount' => $rows->sum('unanalysed')],
        ];
    }

    /**
     * The year month by month: in, out, net, and the balance at each month end.
     *
     * One fetch, bucketed, rather than twelve fetches.
     *
     * @return array{
     *   months: array<int, array{label: string, start: string, end: string, in: float, out: float, net: float, balance: float}>,
     *   total_in: float, total_out: float, net: float,
     *   top_in: array<int, array{heading: string, amount: float, share: float}>,
     *   top_out: array<int, array{heading: string, amount: float, share: float}>,
     *   largest: Collection, has_data: bool
     * }
     */
    public function year(Carbon $yearStart, Carbon $yearEnd): array
    {
        [$openings, $rows] = $this->rows($yearStart->toDateString(), $yearEnd->toDateString())
            ->partition(fn (array $row) => $row['source'] === self::OPENING);

        $months = [];
        foreach (CarbonPeriod::create($yearStart->copy()->startOfMonth(), '1 month', $yearEnd) as $start) {
            $months[] = [
                'label' => $start->translatedFormat('M Y'),
                'month' => $start->format('Y-m'),
                'start' => $start->toDateString(),
                'end' => $start->copy()->endOfMonth()->toDateString(),
                'in' => 0.0, 'out' => 0.0, 'net' => 0.0, 'balance' => 0.0,
            ];
        }

        $byHeading = [self::IN => [], self::OUT => []];
        $totalIn = 0.0;
        $totalOut = 0.0;

        foreach ($rows as $row) {
            foreach ($months as $i => $m) {
                if ($row['date'] >= $m['start'] && $row['date'] <= $m['end']) {
                    $months[$i][$row['direction']] += $row['amount'];
                    break;
                }
            }

            $row['direction'] === self::IN ? $totalIn += $row['amount'] : $totalOut += $row['amount'];

            foreach ($row['split'] as $heading => $amount) {
                $byHeading[$row['direction']][$heading] = ($byHeading[$row['direction']][$heading] ?? 0) + $amount;
            }
        }

        $balance = (float) $openings->sum('amount');
        foreach ($months as $i => $m) {
            $months[$i]['net'] = $m['in'] - $m['out'];
            $balance += $months[$i]['net'];
            $months[$i]['balance'] = $balance;
        }

        return [
            'months' => $months,
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            'net' => $totalIn - $totalOut,
            'top_in' => $this->ranked($byHeading[self::IN], $totalIn),
            'top_out' => $this->ranked($byHeading[self::OUT], $totalOut),
            'largest' => $rows->sortByDesc('amount')->take(10)->values(),
            'has_data' => $rows->isNotEmpty(),
        ];
    }

    /**
     * The year read for a meeting: where the cash stood each month, whether
     * spending is running ahead of the year, what the money rests on, what
     * changed, and what the sheet cannot place.
     *
     * Follows the reference system's Trends & Analysis. One fetch, bucketed:
     * every figure below comes from the same rows, so none can disagree with
     * the book.
     *
     * @return array<string, mixed>
     */
    public function analysis(Carbon $yearStart, Carbon $yearEnd, ?Budget $sheet = null): array
    {
        [$openings, $rows] = $this->rows($yearStart->toDateString(), $yearEnd->toDateString())
            ->partition(fn (array $row) => $row['source'] === self::OPENING);
        $rows = $this->analyse($rows->values());

        // The cash the year started with, as the sheet has it; without a
        // sheet, what the accounts held when they were opened here. The two
        // are the same money, so never both.
        $opening = (float) ($sheet?->opening_balance ?? 0) ?: (float) $openings->sum('amount');

        $months = [];
        foreach (CarbonPeriod::create($yearStart->copy()->startOfMonth(), '1 month', $yearEnd) as $start) {
            $months[] = [
                'label' => $start->translatedFormat('M Y'),
                'short' => $start->translatedFormat('M'),
                'month' => $start->format('Y-m'),
                'start' => $start->toDateString(),
                'end' => $start->copy()->endOfMonth()->toDateString(),
                'in' => 0.0, 'out' => 0.0, 'fees' => 0.0, 'net' => 0.0, 'balance' => 0.0,
                'headings' => [self::IN => [], self::OUT => []],
            ];
        }

        $byHeading = [self::IN => [], self::OUT => []];
        $totals = [self::IN => 0.0, self::OUT => 0.0];

        foreach ($rows as $row) {
            $dir = $row['direction'];
            $totals[$dir] += $row['amount'];

            foreach ($months as $i => $m) {
                if ($row['date'] >= $m['start'] && $row['date'] <= $m['end']) {
                    $months[$i][$dir] += $row['amount'];
                    if ($row['source'] === 'payment') {
                        $months[$i]['fees'] += $row['amount'];
                    }
                    foreach ($row['split'] as $heading => $amount) {
                        $months[$i]['headings'][$dir][$heading] = ($months[$i]['headings'][$dir][$heading] ?? 0) + $amount;
                    }
                    break;
                }
            }

            foreach ($row['split'] as $heading => $amount) {
                $byHeading[$dir][$heading] = ($byHeading[$dir][$heading] ?? 0) + $amount;
            }
        }

        // The balance starts from the sheet's opening cash, so the curve is a
        // balance and not merely a running difference.
        $balance = $opening;
        $cumIn = 0.0;
        $cumOut = 0.0;
        foreach ($months as $i => $m) {
            $cumIn += $m['in'];
            $cumOut += $m['out'];
            $months[$i]['net'] = $m['in'] - $m['out'];
            $balance += $months[$i]['net'];
            $months[$i]['balance'] = $balance;
            $months[$i]['cum_in'] = $cumIn;
            $months[$i]['cum_out'] = $cumOut;
        }

        $lowest = collect($months)->sortBy('balance')->first();

        return [
            'months' => collect($months)->map(fn ($m) => collect($m)->except('headings')->all())->all(),
            'opening' => $opening,
            'total_in' => $totals[self::IN],
            'total_out' => $totals[self::OUT],
            'net' => $totals[self::IN] - $totals[self::OUT],
            'closing' => $balance,
            'lowest' => $lowest ? ['label' => $lowest['label'], 'balance' => $lowest['balance']] : null,
            'top_in' => $this->ranked($byHeading[self::IN], $totals[self::IN]),
            'top_out' => $this->ranked($byHeading[self::OUT], $totals[self::OUT]),
            'concentration' => [
                self::IN => $this->concentration($byHeading[self::IN], $totals[self::IN]),
                self::OUT => $this->concentration($byHeading[self::OUT], $totals[self::OUT]),
            ],
            'movers' => $this->movers($months),
            'largest' => $rows->sortByDesc('amount')->take(10)->values(),
            'unanalysed' => $this->unanalysedSummary($rows),
            'unlinked' => $this->unlinkedSummary($rows),
            'pacing' => $sheet ? $this->pacing($sheet, $rows) : null,
            'has_data' => $rows->isNotEmpty(),
        ];
    }

    /**
     * Is spending running ahead of the year?
     *
     * Two percentages, how much of the year has gone and how much of the
     * budget has, and the gap between them. A sheet nobody finished is told
     * apart from a real overspend by coverage: how many of the lines that
     * spent were given a figure at all.
     *
     * @return array<string, mixed>
     */
    private function pacing(Budget $sheet, Collection $rows): array
    {
        $start = $sheet->start_date->copy()->startOfDay();
        $end = $sheet->end_date->copy()->endOfDay();
        $span = max(1, $end->getTimestamp() - $start->getTimestamp());
        $elapsed = max(0.0, min(1.0, (now()->getTimestamp() - $start->getTimestamp()) / $span)) * 100;

        $allocated = DB::table('budget_allocations as a')
            ->join('budget_lines as l', 'l.id', '=', 'a.budget_line_id')
            ->where('a.budget_id', $sheet->id)
            ->where('l.is_header', false)
            ->get(['a.budget_line_id', 'a.allocated_amount', 'l.section']);

        $budgetOut = (float) $allocated->whereIn('section', [BudgetLine::SECTION_EXPENDITURE, BudgetLine::SECTION_CAPITAL])->sum('allocated_amount');
        $budgetIn = (float) $allocated->where('section', BudgetLine::SECTION_INCOME)->sum('allocated_amount');

        $inWindow = $rows->filter(fn ($r) => $r['date'] >= $start->toDateString() && $r['date'] <= $end->toDateString());
        $spent = (float) $inWindow->where('direction', self::OUT)->sum('amount');
        $received = (float) $inWindow->where('direction', self::IN)->sum('amount');

        $spendingLines = $inWindow->where('direction', self::OUT)
            ->flatMap(fn ($r) => array_keys(array_filter($r['lines'], fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH)))
            ->unique();
        $withFigure = $allocated->where('allocated_amount', '>', 0)->pluck('budget_line_id')->flip();
        $covered = $spendingLines->filter(fn ($id) => $withFigure->has($id))->count();
        $coverage = $spendingLines->isEmpty() ? 100.0 : (float) ($covered / $spendingLines->count() * 100);

        $consumed = $budgetOut > 0 ? $spent / $budgetOut * 100 : 0.0;
        $gap = $consumed - $elapsed;

        $status = match (true) {
            $budgetOut <= 0 => 'none',
            $consumed > 150 || $coverage < 60 => 'incomplete',
            $gap > 15 => 'critical',
            $gap > 5 => 'warning',
            default => 'good',
        };

        return [
            'sheet' => $sheet,
            'elapsed' => $elapsed,
            'consumed' => $consumed,
            'gap' => $gap,
            'status' => $status,
            'spent' => $spent,
            'budgeted' => $budgetOut,
            'projected' => $elapsed > 0 ? $spent / ($elapsed / 100) : 0.0,
            'received' => $received,
            'budgeted_in' => $budgetIn,
            'received_share' => $budgetIn > 0 ? $received / $budgetIn * 100 : 0.0,
            'coverage' => $coverage,
            'lines_spending' => $spendingLines->count(),
            'lines_budgeted' => $covered,
        ];
    }

    /**
     * How much one side rests on its three biggest headings: the exposure if
     * one of them moves, as a single number rather than a pie.
     *
     * @param  array<string, float>  $totals
     * @return array{top: float, total: float, share: float, count: int}
     */
    private function concentration(array $totals, float $sideTotal, int $top = 3): array
    {
        arsort($totals);
        $sum = array_sum(array_slice($totals, 0, $top));

        return [
            'top' => (float) $sum,
            'total' => $sideTotal,
            'share' => $sideTotal > 0 ? $sum / $sideTotal * 100 : 0.0,
            'count' => min($top, count($totals)),
        ];
    }

    /**
     * What changed between the last two months that had any movement. Not the
     * previous calendar month: after a quiet holiday month, measuring against
     * zero makes every heading look as if it exploded.
     *
     * @param  array<int, array>  $months
     * @return array{from: string, to: string, rows: array<int, array>}|null
     */
    private function movers(array $months, int $limit = 8): ?array
    {
        $active = array_values(array_filter($months, fn ($m) => $m['in'] != 0 || $m['out'] != 0));
        if (count($active) < 2) {
            return null;
        }

        [$previous, $current] = array_slice($active, -2);

        $changes = [];
        foreach ([self::IN, self::OUT] as $dir) {
            $headings = array_unique(array_merge(array_keys($current['headings'][$dir]), array_keys($previous['headings'][$dir])));
            foreach ($headings as $heading) {
                $then = (float) ($previous['headings'][$dir][$heading] ?? 0);
                $now = (float) ($current['headings'][$dir][$heading] ?? 0);
                $changes[] = ['heading' => $heading, 'direction' => $dir, 'previous' => $then, 'current' => $now, 'change' => $now - $then];
            }
        }

        usort($changes, fn ($a, $b) => abs($b['change']) <=> abs($a['change']));

        return [
            'from' => $previous['label'],
            'to' => $current['label'],
            'rows' => array_slice(array_values(array_filter($changes, fn ($c) => abs($c['change']) > 0.009)), 0, $limit),
        ];
    }

    /**
     * The money the Income & Expenditure sheet cannot place, itemised enough
     * to fix: the fix is pointing a category at a line, not a hunt.
     *
     * @return array{amount: float, count: int, share: float, rows: Collection}
     */
    private function unanalysedSummary(Collection $rows): array
    {
        $unplaced = $rows->where('unanalysed', '!=', 0);
        $total = (float) $rows->sum('amount');
        $amount = (float) $unplaced->sum('unanalysed');

        return [
            'amount' => $amount,
            'count' => $unplaced->count(),
            'share' => $total > 0 ? $amount / $total * 100 : 0.0,
            'rows' => $unplaced->sortByDesc('unanalysed')->take(15)->values(),
        ];
    }

    /** @return array{count: int, amount: float} */
    private function unlinkedSummary(Collection $rows): array
    {
        $unlinked = $rows->filter(fn (array $row) => ! $row['account_id'] && in_array($row['source'], self::MAY_NAME_NO_ACCOUNT, true));

        return ['count' => $unlinked->count(), 'amount' => (float) $unlinked->sum(fn (array $row) => abs($row['amount']))];
    }

    /**
     * The financial year the book is kept in.
     *
     * A school's money year is its academic year — fees arrive in September,
     * not January — so the current session's dates are the default, and a
     * school with no session yet gets the calendar year.
     *
     * @return array{start: Carbon, end: Carbon, label: string}
     */
    public function yearFor(?Carbon $date = null): array
    {
        $date ??= now();

        // The year that holds the date, else the one that holds any of its
        // month: the book is asked for by month, on the 1st, and a year that
        // opens on 7 September must still own September's book.
        $session = AcademicSession::query()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->orderByDesc('start_date')
            ->first()
            ?? AcademicSession::query()
                ->whereDate('start_date', '<=', $date->copy()->endOfMonth())
                ->whereDate('end_date', '>=', $date->copy()->startOfMonth())
                ->orderByDesc('start_date')
                ->first()
            ?? AcademicSession::current();

        if ($session && $session->start_date && $session->end_date) {
            return [
                'start' => Carbon::parse($session->start_date)->startOfDay(),
                'end' => Carbon::parse($session->end_date)->endOfDay(),
                'label' => $session->name,
            ];
        }

        return [
            'start' => $date->copy()->startOfYear(),
            'end' => $date->copy()->endOfYear(),
            'label' => $date->format('Y'),
        ];
    }

    /** Net cash movement between two dates. */
    private function net(string $from, string $to): float
    {
        return $this->rows($from, $to)->sum(fn ($r) => $r['direction'] === self::IN ? $r['amount'] : -$r['amount']);
    }

    /**
     * @param  array<string, float>  $totals
     * @return array<int, array{heading: string, amount: float, share: float}>
     */
    private function ranked(array $totals, float $sideTotal, int $limit = 8): array
    {
        arsort($totals);

        return collect($totals)->take($limit)->map(fn ($amount, $heading) => [
            'heading' => $heading,
            'amount' => (float) $amount,
            'share' => $sideTotal > 0 ? ($amount / $sideTotal) * 100 : 0.0,
        ])->values()->all();
    }

    /* ------------------------------------------------------------ sources */

    /**
     * Fee receipts. One row per receipt — that is the cash movement — with the
     * amount split across the fee categories it settled, so the monthly
     * headings can say how much was tuition and how much was PTA levy.
     */
    private function feeRows(string $from, string $to): array
    {
        $payments = DB::table('payments as p')
            ->join('student_enrollments as e', 'e.id', '=', 'p.student_enrollment_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->joinSub(FeeReceipts::moved($from, $to), 'm', 'm.id', '=', 'p.id')
            ->select('p.id', 'p.receipt_number', 'm.moved_on', 'm.sign', 'p.amount', 'p.payment_method', 'p.payer_name', 'p.payment_account_id',
                's.first_name', 's.last_name', 's.student_id as matricule')
            ->get();

        if ($payments->isEmpty()) {
            return [];
        }

        $splits = DB::table('payment_allocations as a')
            ->join('student_fees as f', 'f.id', '=', 'a.student_fee_id')
            ->join('fee_categories as c', 'c.id', '=', 'f.fee_category_id')
            ->whereIn('a.payment_id', $payments->pluck('id'))
            ->selectRaw('a.payment_id, c.name as heading, SUM(a.amount) as amount')
            ->groupBy('a.payment_id', 'c.name')
            ->get()
            ->groupBy('payment_id');

        return $payments->map(function ($p) use ($splits) {
            $split = $splits->get($p->id, collect())->pluck('amount', 'heading')->map(fn ($v) => (float) $v)->all();

            // A receipt not yet allocated to any fee still arrived as cash.
            $placed = array_sum($split);
            if ($placed + 0.009 < (float) $p->amount) {
                $split[__('School fees')] = ($split[__('School fees')] ?? 0) + ((float) $p->amount - $placed);
            }

            $back = (int) $p->sign < 0;
            $split = array_map(fn ($v) => $v * (int) $p->sign, $split);

            return [
                'date' => substr((string) $p->moved_on, 0, 10),
                'ref' => $p->receipt_number,
                'description' => __($back ? 'Fee receipt of a closed month reversed — :student' : 'Fees — :student', ['student' => trim($p->first_name.' '.$p->last_name)]),
                'party' => $p->payer_name ?: $p->matricule,
                'method' => $p->payment_method,
                'direction' => self::IN,
                'amount' => (float) $p->amount * (int) $p->sign,
                'heading' => count($split) === 1 ? array_key_first($split) : __('School fees'),
                'account_id' => $p->payment_account_id,
                'source' => 'payment',
                'source_id' => (int) $p->id,
                'split' => $split,
            ];
        })->all();
    }

    private function incomeRows(string $from, string $to): array
    {
        return DB::table('incomes as i')
            ->join('income_categories as c', 'c.id', '=', 'i.category_id')
            ->where('i.status', true)
            ->whereDate('i.date', '>=', $from)->whereDate('i.date', '<=', $to)
            ->select('i.id', 'i.title', 'i.date', 'i.amount', 'i.reference', 'i.payment_method', 'i.payment_account_id', 'c.title as heading')
            ->get()
            ->map(fn ($i) => [
                'date' => substr((string) $i->date, 0, 10),
                'ref' => $i->reference ?: __('INC-:id', ['id' => $i->id]),
                'description' => $i->title,
                'party' => null,
                'method' => $i->payment_method,
                'direction' => self::IN,
                'amount' => (float) $i->amount,
                'heading' => $i->heading,
                'account_id' => $i->payment_account_id,
                'source' => 'income',
                'source_id' => (int) $i->id,
                'split' => [$i->heading => (float) $i->amount],
            ])->all();
    }

    private function expenseRows(string $from, string $to): array
    {
        return DB::table('expenses as e')
            ->join('expense_categories as c', 'c.id', '=', 'e.category_id')
            ->where('e.status', true)
            ->where('e.approval_status', '!=', 'rejected')
            ->whereDate('e.date', '>=', $from)->whereDate('e.date', '<=', $to)
            ->select('e.id', 'e.title', 'e.date', 'e.amount', 'e.reference', 'e.payment_method', 'e.payment_account_id', 'c.title as heading')
            ->get()
            ->map(fn ($e) => [
                'date' => substr((string) $e->date, 0, 10),
                'ref' => $e->reference ?: __('EXP-:id', ['id' => $e->id]),
                'description' => $e->title,
                'party' => null,
                'method' => $e->payment_method,
                'direction' => self::OUT,
                'amount' => (float) $e->amount,
                'heading' => $e->heading,
                'account_id' => $e->payment_account_id,
                'source' => 'expense',
                'source_id' => (int) $e->id,
                'split' => [$e->heading => (float) $e->amount],
            ])->all();
    }

    /** Salaries, on the day they were paid, at what left the cash. */
    private function payrollRows(string $from, string $to): array
    {
        return DB::table('payrolls as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.status', Payroll::STATUS_PAID)
            ->whereNotNull('p.pay_date')
            ->whereDate('p.pay_date', '>=', $from)->whereDate('p.pay_date', '<=', $to)
            ->select('p.id', 'p.pay_date', 'p.net_salary', 'p.salary_month', 'p.payment_method', 'p.payment_account_id', 'u.first_name', 'u.last_name')
            ->get()
            ->map(fn ($p) => [
                'date' => substr((string) $p->pay_date, 0, 10),
                'ref' => __('PAY-:id', ['id' => $p->id]),
                'description' => __('Salary :month — :staff', ['month' => $p->salary_month, 'staff' => trim($p->first_name.' '.$p->last_name)]),
                'party' => null,
                'method' => $p->payment_method,
                'direction' => self::OUT,
                'amount' => (float) $p->net_salary,
                'heading' => __('Salaries'),
                'account_id' => $p->payment_account_id,
                'source' => 'payroll',
                'source_id' => (int) $p->id,
                'split' => [__('Salaries') => (float) $p->net_salary],
            ])->all();
    }

    /**
     * Credit refunds paid back to families. Cash left the school, so it is in
     * the book; without it the running balance stood above the cash actually
     * held by every refund ever made.
     */
    private function refundRows(string $from, string $to): array
    {
        return DB::table('student_credit_refunds as r')
            ->where('r.status', 'processed')
            ->whereNotNull('r.processed_at')
            ->whereDate('r.processed_at', '>=', $from)->whereDate('r.processed_at', '<=', $to)
            ->select('r.id', 'r.amount', 'r.processed_at', 'r.method', 'r.reference', 'r.payment_account_id')
            ->get()
            ->map(fn ($r) => [
                'date' => substr((string) $r->processed_at, 0, 10),
                'ref' => $r->reference ?: __('REF-:id', ['id' => $r->id]),
                'description' => __('Credit refunded to a family'),
                'party' => null,
                'method' => $r->method,
                'direction' => self::OUT,
                'amount' => (float) $r->amount,
                'heading' => __('Refunds'),
                'account_id' => $r->payment_account_id,
                'source' => 'refund',
                'source_id' => (int) $r->id,
                'split' => [__('Refunds') => (float) $r->amount],
            ])->all();
    }

    /** Payroll taxes and contributions paid over to the tax office and CNPS. */
    private function remittanceRows(string $from, string $to): array
    {
        return DB::table('tax_remittances as t')
            ->whereNull('t.voided_at')
            ->whereDate('t.payment_date', '>=', $from)->whereDate('t.payment_date', '<=', $to)
            ->select('t.id', 't.amount', 't.payment_date', 't.salary_month', 't.reference', 't.payment_account_id')
            ->get()
            ->map(fn ($t) => [
                'date' => substr((string) $t->payment_date, 0, 10),
                'ref' => $t->reference ?: __('TAX-:id', ['id' => $t->id]),
                'description' => __('Taxes and contributions remitted — :month', ['month' => $t->salary_month]),
                'party' => null,
                'method' => null,
                'direction' => self::OUT,
                'amount' => (float) $t->amount,
                'heading' => __('Taxes and contributions'),
                'account_id' => $t->payment_account_id,
                'source' => 'remittance',
                'source_id' => (int) $t->id,
                'split' => [__('Taxes and contributions') => (float) $t->amount],
            ])->all();
    }

    /** Suppliers' bills paid. The bill itself moved no cash; paying it does. */
    private function supplierRows(string $from, string $to): array
    {
        return DB::table('supplier_payments as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->whereNull('p.voided_at')
            ->whereDate('p.payment_date', '>=', $from)->whereDate('p.payment_date', '<=', $to)
            ->select('p.id', 'p.number', 'p.payment_date', 'p.amount', 'p.payment_method', 'p.reference', 'p.payment_account_id', 's.name as supplier')
            ->get()
            ->map(fn ($p) => $this->line(
                'supplier', (int) $p->id, $p->payment_date, self::OUT, (float) $p->amount, __('Suppliers'), $p->number,
                __('Supplier paid — :supplier', ['supplier' => $p->supplier]), $p->reference, $p->payment_method, $p->payment_account_id,
            ))->all();
    }

    /** Loans and advances given to staff; their repayment is in the net salary. */
    private function loanRows(string $from, string $to): array
    {
        return DB::table('staff_loans as l')
            ->join('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.status', '!=', StaffLoan::STATUS_CANCELLED)
            ->whereDate('l.given_on', '>=', $from)->whereDate('l.given_on', '<=', $to)
            ->select('l.id', 'l.kind', 'l.given_on', 'l.amount', 'l.payment_account_id', 'u.first_name', 'u.last_name')
            ->get()
            ->map(fn ($l) => $this->line(
                'loan', (int) $l->id, $l->given_on, self::OUT, (float) $l->amount, __('Loans and advances to staff'), __('LOAN-:id', ['id' => $l->id]),
                __(':kind to :name', ['kind' => __(StaffLoan::KINDS[$l->kind] ?? 'Loan'), 'name' => trim($l->first_name.' '.$l->last_name)]),
                account: $l->payment_account_id,
            ))->all();
    }

    /**
     * GCE money: entry fees taken and given back, and the Board's money paid
     * over. Amounts carried over from before were never posted and are not in
     * the book.
     */
    private function gceRows(string $from, string $to): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('gce_payments')) {
            return [];
        }
        $taken = DB::table('gce_payments as p')
            ->join('gce_candidates as c', 'c.id', '=', 'p.gce_candidate_id')
            ->whereNull('p.reversed_at')->where('p.carried_over', false)
            ->where('p.amount', '>', 0)   // a move to the service charge: no cash
            ->whereDate('p.payment_date', '>=', $from)->whereDate('p.payment_date', '<=', $to)
            ->select('p.id', 'p.kind', 'p.receipt_number', 'p.payment_date', 'p.amount', 'p.board_part', 'p.service_part', 'p.payment_method', 'p.payment_account_id', 'c.candidate_number')
            ->get()
            ->map(function ($p) {
                $in = $p->kind === 'payment';
                $line = $this->line(
                    'gce', (int) $p->id, $p->payment_date, $in ? self::IN : self::OUT, (float) $p->amount,
                    $in ? __('GCE entry fees') : __('GCE refunds'), $p->receipt_number,
                    __('GCE entry :number', ['number' => $p->candidate_number]), null, $p->payment_method, $p->payment_account_id,
                );
                $line['split'] = array_filter([
                    __('GCE Board money') => (float) $p->board_part,
                    __('GCE service charge') => (float) $p->service_part,
                ], fn ($v) => abs($v) > 0.005);   // a part may be below zero: Board money no longer owed, moved to the service charge

                return $line;
            });
        $paidOver = DB::table('gce_board_payments as b')
            ->whereNull('b.reversed_at')
            ->whereDate('b.payment_date', '>=', $from)->whereDate('b.payment_date', '<=', $to)
            ->select('b.id', 'b.number', 'b.payment_date', 'b.amount', 'b.payee', 'b.payment_method', 'b.payment_account_id')
            ->get()
            ->map(fn ($b) => $this->line(
                'gce-board', (int) $b->id, $b->payment_date, self::OUT, (float) $b->amount, __('GCE money paid to the Board'), $b->number,
                __('GCE money paid to :payee', ['payee' => $b->payee]), $b->payee, $b->payment_method, $b->payment_account_id,
            ));

        return $taken->merge($paidOver)->all();
    }

    /** What was received for furniture or equipment sold. */
    private function assetSaleRows(string $from, string $to): array
    {
        return DB::table('fixed_assets as a')
            ->where('a.status', 'disposed')->where('a.disposal_amount', '>', 0)
            ->whereDate('a.disposal_date', '>=', $from)->whereDate('a.disposal_date', '<=', $to)
            ->select('a.id', 'a.code', 'a.name', 'a.disposal_date', 'a.disposal_amount')
            ->get()
            ->map(fn ($a) => $this->line(
                'asset', (int) $a->id, $a->disposal_date, self::IN, (float) $a->disposal_amount, __('Assets sold'),
                $a->code ?: __('ASSET-:id', ['id' => $a->id]), __('Sale of :asset', ['asset' => $a->name]),
            ))->all();
    }

    /**
     * What was typed on a cash box or bank itself, a deposit or a withdrawal,
     * with no other record behind it. Whatever has its own record is in the
     * book through that record, so nothing is counted twice.
     */
    private function accountRows(string $from, string $to): array
    {
        return DB::table('payment_account_transactions as t')
            ->join('payment_accounts as a', 'a.id', '=', 't.payment_account_id')
            ->where(fn ($q) => $q->whereNull('t.reference_type')->orWhereNotIn('t.reference_type', PaymentAccountTransaction::LINKED_REFS))
            ->whereDate('t.transaction_date', '>=', $from)->whereDate('t.transaction_date', '<=', $to)
            ->select('t.id', 't.transaction_type', 't.transaction_date', 't.amount', 't.title', 't.reference_type', 't.payment_method', 't.payment_reference', 't.payment_account_id', 'a.title as account')
            ->get()
            ->map(function ($t) {
                $in = $t->transaction_type === 'credit';
                $opening = $in && $t->reference_type === PaymentAccountTransaction::REF_DEPOSIT && $t->title === PaymentAccountTransaction::OPENING_TITLE;

                return $this->line(
                    $opening ? self::OPENING : 'account', (int) $t->id, $t->transaction_date, $in ? self::IN : self::OUT, (float) $t->amount,
                    $opening ? __('Balances when the accounts were opened') : ($in ? __('Deposits') : __('Withdrawals')),
                    $t->payment_reference ?: __('ACC-:id', ['id' => $t->id]),
                    __($t->title ?: ($in ? 'Deposit' : 'Withdrawal')), $t->account, $t->payment_method, $t->payment_account_id,
                );
            })->all();
    }

    /** One line of the book under a single heading. */
    private function line(string $source, int $id, $date, string $direction, float $amount, string $heading, string $ref, string $description, ?string $party = null, ?string $method = null, $account = null): array
    {
        return [
            'date' => substr((string) $date, 0, 10),
            'ref' => $ref,
            'description' => $description,
            'party' => $party,
            'method' => $method,
            'direction' => $direction,
            'amount' => $amount,
            'heading' => $heading,
            'account_id' => $account,
            'source' => $source,
            'source_id' => $id,
            'split' => [$heading => $amount],
        ];
    }
}
