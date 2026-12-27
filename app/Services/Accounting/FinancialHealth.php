<?php

namespace App\Services\Accounting;

use App\Models\AcademicSession;
use App\Models\Budget;
use App\Models\BudgetAllocation;
use App\Models\BudgetLine;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Services\BudgetActualsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financial health: the handful of figures a bursar and a board look at
 * first, each with a plain verdict (green, amber, red) and the reason for it.
 *
 * Every figure but one is read from the POSTED ledger through
 * FinancialStatements, so it agrees with the balance sheet and the income
 * statement by construction: the same sign rules (contra accounts, class 5
 * by the side of its balance, result = -(6 + 7 + 8)) and the same exclusion
 * of the year-end closing entry from income figures. The exception is fees
 * collected, which is a fact about pupils' fees, not about the books, and is
 * read from student_fees and payment_allocations (labelled as such).
 *
 * Adapted from paxhitestbed's FinancialHealth. Differences, on purpose:
 *   - no chart_of_accounts.opening_balance is added: this app carries
 *     opening balances as posted opening entries, as FinancialStatements does;
 *   - cash is split by side, as on the balance sheet: overdrawn bank accounts
 *     are overdrafts, and months of cover use cash net of them;
 *   - months of cover can look back three or six complete months.
 *
 * Nothing is stored: every call reads the books as they stand.
 */
class FinancialHealth
{
    public const GREEN = 'green';

    public const AMBER = 'amber';

    public const RED = 'red';

    public const NONE = 'slate';

    /** Months of cash cover: under this is urgent. */
    public const COVER_RED_BELOW = 1.0;

    /** Months of cash cover a school should aim for. */
    public const COVER_TARGET = 3.0;

    /** Look-back windows allowed for the average monthly spend. */
    public const COVER_WINDOWS = [3, 6];

    /** Surplus as % of income: below this builds no reserve (below 0 is red). */
    public const MARGIN_TARGET = 5.0;

    /** Payroll as % of income. */
    public const PAYROLL_AMBER_ABOVE = 65.0;

    public const PAYROLL_RED_ABOVE = 80.0;

    /** Fees collected, % of what is due (paxhitestbed's thresholds). */
    public const FEES_RED_BELOW = 60.0;

    public const FEES_AMBER_BELOW = 80.0;

    /** Budget: points of spending ahead of the share of the period gone. */
    public const BUDGET_AHEAD_AMBER = 5.0;

    public const BUDGET_AHEAD_RED = 15.0;

    /** Budget: spending under this share of the time gone looks unfiled (once this much of the period is gone). */
    public const BUDGET_BEHIND_RATIO = 1 / 3;

    public const BUDGET_BEHIND_AFTER = 15.0;

    /** Class 6 accounts that spend no cash, left out of the monthly spend: depreciation and provisions. */
    public const NON_CASH_EXPENSE_PREFIXES = ['68', '69'];

    /** Accounts carrying payroll cost. */
    public const PAYROLL_PREFIX = '66';

    /** Student credit held (advances from pupils). */
    public const STUDENT_CREDIT_PREFIX = '419';

    /** @var Collection<int, ChartOfAccount>|null every account, deleted included, by id */
    private ?Collection $accounts = null;

    public function __construct(
        private FinancialStatements $statements,
        private BudgetActualsService $actuals,
    ) {}

    /**
     * The whole page.
     *
     * @return array<string, mixed>
     */
    public function summary(?FiscalYear $year = null, ?string $asOf = null, int $coverMonths = 3): array
    {
        $year ??= FiscalYear::active() ?? FiscalYear::forDate(now()->toDateString());
        $asOf = $this->clampAsOf($year, $asOf);
        $from = $year?->start_date?->toDateString() ?? Carbon::parse($asOf)->startOfYear()->toDateString();
        $coverMonths = in_array($coverMonths, self::COVER_WINDOWS, true) ? $coverMonths : self::COVER_WINDOWS[0];

        $figures = $this->figures($from, $asOf);
        $cover = $this->cover($asOf, $figures['net_cash'], $coverMonths);
        $fees = $this->feesCollected($asOf);
        $payables = $this->supplierBillsOverdue($asOf);
        $budget = $this->budgetExecution($asOf);

        $signals = $this->signals($figures, $cover, $fees, $payables, $budget, $asOf);

        return [
            'year' => $year,
            'from' => $from,
            'as_of' => $asOf,
            'cover_months' => $coverMonths,
            'figures' => $figures,
            'cover' => $cover,
            'fees' => $fees,
            'payables' => $payables,
            'budget' => $budget,
            'signals' => $signals,
            'attention' => array_values(array_filter($signals, fn ($s) => in_array($s['tone'], [self::RED, self::AMBER], true))),
            'trend' => $this->trend($asOf),
            'comparison' => $this->comparison($year, $from, $asOf, $figures),
        ];
    }

    /**
     * The ledger figures between two dates (balances at $to).
     *
     * @return array<string, float|null>
     */
    public function figures(string $from, string $to): array
    {
        $statement = $this->statements->incomeStatement($from, $to);
        $payroll = round($statement['expense']
            ->filter(fn ($r) => str_starts_with((string) $r->account->account_code, self::PAYROLL_PREFIX))
            ->sum('balance'), 2);
        $cash = $this->cashAt($to);
        $income = $statement['totalRevenue'];

        return [
            'cash' => $cash['cash'],
            'overdrafts' => $cash['overdrafts'],
            'net_cash' => round($cash['cash'] - $cash['overdrafts'], 2),
            'income' => $income,
            'expenses' => $statement['totalExpense'],
            'hao' => $statement['totalHao'],
            'result' => $statement['netResult'],
            'margin' => $income > 0 ? round($statement['netResult'] / $income * 100, 1) : null,
            'payroll' => $payroll,
            'payroll_pct' => $income > 0 ? round($payroll / $income * 100, 1) : null,
            'credit_held' => $this->creditHeldAt($to),
        ];
    }

    /**
     * Class 5 at the end of $date, by side, as the balance sheet reports it:
     * accounts in debit are cash, accounts in credit are overdrafts. The
     * contra accounts (59, depreciation of treasury) are left out.
     *
     * @return array{cash: float, overdrafts: float}
     */
    public function cashAt(string $date): array
    {
        $cash = '0';
        $overdrafts = '0';

        foreach ($this->statements->totals(null, $date) as $accountId => $t) {
            $account = $this->account($accountId);
            if (! $account || $this->statements->classOf($account) !== 5 || str_starts_with((string) $account->account_code, '59')) {
                continue;
            }
            $net = bcsub($t->debit, $t->credit, 2);
            if (bccomp($net, '0', 2) > 0) {
                $cash = bcadd($cash, $net, 2);
            } elseif (bccomp($net, '0', 2) < 0) {
                $overdrafts = bcsub($overdrafts, $net, 2);
            }
        }

        return ['cash' => (float) $cash, 'overdrafts' => (float) $overdrafts];
    }

    /** Student credit held on 419 at the end of $date, credit-positive (owed to pupils). */
    public function creditHeldAt(string $date): float
    {
        $sum = '0';
        foreach ($this->statements->totals(null, $date) as $accountId => $t) {
            $account = $this->account($accountId);
            if ($account && str_starts_with((string) $account->account_code, self::STUDENT_CREDIT_PREFIX)) {
                $sum = bcadd($sum, bcsub($t->credit, $t->debit, 2), 2);
            }
        }

        return (float) $sum;
    }

    /**
     * Months of cover: net cash over the average monthly cash spending (class
     * 6 without depreciation and provisions) of the last complete months
     * before the as-of month. The as-of month counts when as-of is its last
     * day. Months before the first posting in the books are not counted, so
     * a school that started mid-year is not credited with empty months.
     *
     * @return array{months: ?float, monthly_spend: ?float, window: int, counted: int, from: ?string, to: ?string}
     */
    public function cover(string $asOf, float $netCash, int $window): array
    {
        $date = Carbon::parse($asOf);
        $end = $date->isLastOfMonth() ? $date->copy() : $date->copy()->startOfMonth()->subDay();
        $start = $end->copy()->startOfMonth()->subMonthsNoOverflow($window - 1);

        $first = DB::table('journal_entries')->where('is_posted', true)->whereNull('deleted_at')
            ->whereDate('entry_date', '<=', $end->toDateString())->min('entry_date');
        if (! $first) {
            return ['months' => null, 'monthly_spend' => null, 'window' => $window, 'counted' => 0, 'from' => null, 'to' => null];
        }
        $first = Carbon::parse($first)->startOfMonth();
        if ($first->greaterThan($start)) {
            $start = $first;
        }
        $counted = (int) ($start->diffInMonths($end->copy()->addDay()) ?: 1);
        $counted = max(1, min($window, (int) round($counted)));

        $spend = $this->statements->incomeStatement($start->toDateString(), $end->toDateString())['expense']
            ->reject(fn ($r) => $this->startsWithAny((string) $r->account->account_code, self::NON_CASH_EXPENSE_PREFIXES))
            ->sum('balance');
        $monthly = round($spend / $counted, 2);

        return [
            'months' => $monthly > 0 ? round($netCash / $monthly, 1) : null,
            'monthly_spend' => $monthly,
            'window' => $window,
            'counted' => $counted,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
        ];
    }

    /**
     * Fees collected: not from the ledger, from the pupils' fees (paxhitestbed's
     * definition). Fees of the school year covering $asOf, not waived, due by
     * $asOf: a fee with no due date of its own is due from the start of its
     * school year. Billed is the fee's net amount (original - discount - waiver
     * + fine, StudentFee::recalculate). Collected is what settled each fee:
     * its verified allocations dated by $asOf, student credit used included,
     * capped at that fee's billed amount so an overpayment cannot raise the rate.
     *
     * @return array{billed: float, collected: float, outstanding: float, rate: ?float, session: ?string, fees: int}
     */
    public function feesCollected(string $asOf): array
    {
        $session = AcademicSession::whereDate('start_date', '<=', $asOf)->whereDate('end_date', '>=', $asOf)
            ->orderByDesc('start_date')->first() ?? AcademicSession::current();

        if (! $session) {
            return ['billed' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0, 'rate' => null, 'session' => null, 'fees' => 0];
        }

        $settled = DB::table('payment_allocations as pa')
            ->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->where('p.verification_status', 'verified')
            ->whereDate('p.payment_date', '<=', $asOf)
            ->groupBy('pa.student_fee_id')
            ->selectRaw('pa.student_fee_id, SUM(pa.amount) as settled');

        $row = DB::table('student_fees as sf')
            ->join('student_enrollments as se', 'se.id', '=', 'sf.student_enrollment_id')
            ->join('academic_sessions as s', 's.id', '=', 'se.academic_session_id')
            ->leftJoinSub($settled, 'x', 'x.student_fee_id', '=', 'sf.id')
            ->where('se.academic_session_id', $session->id)
            ->where('sf.status', '!=', 'waived')
            ->where('sf.net_amount', '>', 0);

        // A fee paid in parts counts for the parts whose day has come: what was
        // asked for by then, and what was received of it.
        $inParts = (clone $row)->whereNotNull('sf.instalments')
            ->get(['sf.net_amount', 'sf.instalments', DB::raw('COALESCE(x.settled, 0) as settled')])
            ->map(function ($fee) use ($asOf) {
                $asked = (float) collect(\App\Support\FeeCalendar::spread(json_decode($fee->instalments, true), (float) $fee->net_amount))
                    ->filter(fn ($part) => $part['due'] <= $asOf)->sum('amount');

                return ['asked' => $asked, 'settled' => max(0, min((float) $fee->settled, $asked))];
            })->filter(fn ($fee) => $fee['asked'] > 0);

        $row = $row->whereNull('sf.instalments')
            ->whereRaw('COALESCE(sf.due_date, s.start_date) <= ?', [$asOf])
            ->selectRaw('COUNT(*) as fees, COALESCE(SUM(sf.net_amount), 0) as billed,
                COALESCE(SUM(CASE WHEN COALESCE(x.settled, 0) <= 0 THEN 0
                    WHEN x.settled > sf.net_amount THEN sf.net_amount ELSE x.settled END), 0) as collected')
            ->first();

        $billed = round((float) $row->billed + $inParts->sum('asked'), 2);
        $collected = round((float) $row->collected + $inParts->sum('settled'), 2);

        return [
            'billed' => $billed,
            'collected' => $collected,
            'outstanding' => round($billed - $collected, 2),
            'rate' => $billed > 0 ? round($collected / $billed * 100, 1) : null,
            'session' => $session->name,
            'fees' => (int) $row->fees + $inParts->count(),
        ];
    }

    /**
     * Supplier bills past their due date and not yet paid, read straight from
     * the supplier tables: approved and not void, due before $asOf, owing
     * their total less what non-void supplier payments dated by $asOf settled.
     *
     * @return array{available: bool, count: int, overdue: float, owed: float}
     */
    public function supplierBillsOverdue(string $asOf): array
    {
        if (! Schema::hasTable('supplier_bills') || ! Schema::hasTable('supplier_payment_allocations')) {
            return ['available' => false, 'count' => 0, 'overdue' => 0.0, 'owed' => 0.0];
        }

        $paid = DB::table('supplier_payment_allocations as a')
            ->join('supplier_payments as sp', 'sp.id', '=', 'a.supplier_payment_id')
            ->whereNull('sp.voided_at')
            ->whereDate('sp.payment_date', '<=', $asOf)
            ->groupBy('a.supplier_bill_id')
            ->selectRaw('a.supplier_bill_id, SUM(a.amount) as paid');

        $bills = DB::table('supplier_bills as b')
            ->leftJoinSub($paid, 'x', 'x.supplier_bill_id', '=', 'b.id')
            ->where('b.status', 'approved')
            ->whereNull('b.voided_at')
            ->whereDate('b.bill_date', '<=', $asOf)
            ->select('b.id', 'b.due_date', 'b.total', DB::raw('COALESCE(x.paid, 0) as paid'))
            ->get();

        $count = 0;
        $overdue = 0.0;
        $owed = 0.0;
        foreach ($bills as $bill) {
            $left = round((float) $bill->total - (float) $bill->paid, 2);
            if ($left <= 0.005) {
                continue;
            }
            $owed += $left;
            if (Carbon::parse($bill->due_date)->toDateString() < $asOf) {
                $count++;
                $overdue += $left;
            }
        }

        return ['available' => true, 'count' => $count, 'overdue' => round($overdue, 2), 'owed' => round($owed, 2)];
    }

    /**
     * The institutional budget sheet covering $asOf: share of the expenditure
     * budget spent against share of the period gone. Spent comes from
     * BudgetActualsService and is totalled the way the sheet totals it.
     *
     * @return array<string, mixed>|null
     */
    public function budgetExecution(string $asOf): ?array
    {
        $budget = Budget::where('is_institutional', true)
            ->whereDate('start_date', '<=', $asOf)->whereDate('end_date', '>=', $asOf)
            ->where('status', '!=', 'cancelled')
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->first();

        if (! $budget) {
            return null;
        }

        $lines = BudgetLine::sheet();
        $actual = $this->actuals->forPeriod($budget->start_date->toDateString(), $asOf)['lines'];
        $spent = BudgetLine::sectionTotal($lines, $actual, BudgetLine::SECTION_EXPENDITURE);
        $allocations = BudgetAllocation::where('budget_id', $budget->id)->whereNotNull('budget_line_id')
            ->pluck('allocated_amount', 'budget_line_id')->map(fn ($v) => (float) $v)->all();
        $budgeted = BudgetLine::sectionTotal($lines, $allocations, BudgetLine::SECTION_EXPENDITURE);

        $days = (int) $budget->start_date->diffInDays($budget->end_date) + 1;
        $gone = min($days, (int) $budget->start_date->diffInDays(Carbon::parse($asOf)) + 1);

        return [
            'id' => $budget->id,
            'title' => $budget->title ?: '#'.$budget->id,
            'start' => $budget->start_date->toDateString(),
            'end' => $budget->end_date->toDateString(),
            'spent' => round($spent, 2),
            'budgeted' => round($budgeted, 2),
            'spent_pct' => $budgeted > 0 ? round($spent / $budgeted * 100, 1) : null,
            'time_pct' => round($gone / max(1, $days) * 100, 1),
        ];
    }

    /**
     * Twelve months to the as-of month: income (7), expenses (6), result
     * (-(6+7+8), HAO included) and cash at each month end, net of overdrafts.
     * The last month stops at $asOf.
     *
     * @return array{months: array<int, array<string, mixed>>, totals: array<string, float>}
     */
    public function trend(string $asOf, int $months = 12): array
    {
        $end = Carbon::parse($asOf);
        $cursor = $end->copy()->startOfMonth()->subMonthsNoOverflow($months - 1);
        // Months before the first entry are not noughts: the school was not
        // on the books yet (review C7). Start at the first posted entry.
        $first = \App\Models\JournalEntry::where('is_posted', true)->where('entry_date', '<=', $asOf)->min('entry_date');
        $firstMonth = Carbon::parse($first ?: $asOf)->startOfMonth();
        if ($firstMonth->greaterThan($cursor)) {
            $cursor = $firstMonth;
        }
        $rows = [];

        while ($cursor->lessThanOrEqualTo($end)) {
            $mFrom = $cursor->toDateString();
            $mTo = min($cursor->copy()->endOfMonth()->toDateString(), $asOf);
            $statement = $this->statements->incomeStatement($mFrom, $mTo);
            $cash = $this->cashAt($mTo);

            $rows[] = [
                'month' => $cursor->format('Y-m'),
                'label' => $cursor->translatedFormat('M Y'),
                'from' => $mFrom,
                'to' => $mTo,
                'income' => $statement['totalRevenue'],
                'expenses' => $statement['totalExpense'],
                'hao' => $statement['totalHao'],
                'result' => $statement['netResult'],
                'cash' => round($cash['cash'] - $cash['overdrafts'], 2),
            ];
            $cursor->addMonthNoOverflow();
        }

        return [
            'months' => $rows,
            'totals' => [
                'income' => round(array_sum(array_column($rows, 'income')), 2),
                'expenses' => round(array_sum(array_column($rows, 'expenses')), 2),
                'hao' => round(array_sum(array_column($rows, 'hao')), 2),
                'result' => round(array_sum(array_column($rows, 'result')), 2),
            ],
        ];
    }

    /**
     * This year to date against the same stretch of last year: the previous
     * fiscal year's start to the same day a year earlier.
     *
     * @param  array<string, float|null>  $now
     * @return array{from: string, to: string, year: ?string, rows: array<int, array<string, mixed>>}
     */
    public function comparison(?FiscalYear $year, string $from, string $asOf, array $now): array
    {
        $previous = FiscalYear::forDate(Carbon::parse($from)->subDay()->toDateString());
        $lyFrom = $previous?->start_date?->toDateString() ?? Carbon::parse($from)->subYear()->toDateString();
        $lyTo = Carbon::parse($asOf)->subYear()->toDateString();
        if ($previous && $lyTo > $previous->end_date->toDateString()) {
            $lyTo = $previous->end_date->toDateString();
        }
        $last = $this->figures($lyFrom, $lyTo);

        $rows = [];
        foreach ([
            'income' => [__('Income (class 7)'), 'money'],
            'expenses' => [__('Expenses (class 6)'), 'money'],
            'hao' => [__('Out-of-ordinary items (class 8)'), 'money'],
            'result' => [__('Surplus or deficit'), 'money'],
            'margin' => [__('Surplus as a share of income'), 'percent'],
            'payroll' => [__('Payroll (66)'), 'money'],
            'payroll_pct' => [__('Payroll as a share of income'), 'percent'],
            'net_cash' => [__('Cash and bank, net of overdrafts'), 'money'],
            'credit_held' => [__('Student credit held (419)'), 'money'],
        ] as $key => [$label, $unit]) {
            $a = $now[$key];
            $b = $last[$key];
            $change = ($a === null || $b === null) ? null : round($a - $b, 2);
            $rows[] = [
                'key' => $key,
                'label' => $label,
                'unit' => $unit,
                'this' => $a,
                'last' => $b,
                'change' => $change,
                'change_pct' => ($unit === 'money' && $change !== null && abs((float) $b) >= 0.01) ? round($change / abs($b) * 100, 1) : null,
            ];
        }

        return ['from' => $lyFrom, 'to' => $lyTo, 'year' => $previous?->name, 'rows' => $rows];
    }

    /**
     * One signal per figure: value, tone and a short plain reason.
     *
     * @return array<int, array{key: string, label: string, value: mixed, unit: string, tone: string, reason: string, source: string}>
     */
    private function signals(array $f, array $cover, array $fees, array $payables, ?array $budget, string $asOf): array
    {
        $money = fn ($n) => format_amount($n);
        $pct = fn ($n) => number_format((float) $n, 1);
        $signals = [];

        // 1. Cash and bank.
        [$tone, $reason] = match (true) {
            $f['net_cash'] < 0 => [self::RED, __('Bank overdrafts of :amount exceed the cash held.', ['amount' => $money($f['overdrafts'])])],
            $f['overdrafts'] > 0 => [self::AMBER, __('Includes :amount overdrawn on bank accounts, counted apart.', ['amount' => $money($f['overdrafts'])])],
            default => [self::GREEN, __('Cash boxes, bank and mobile money (class 5, excluding 59) at :date.', ['date' => format_date($asOf)])],
        };
        $signals[] = $this->signal('cash', __('Cash and bank'), $f['cash'], 'money', $tone, $reason);

        // 2. Months of cover.
        if ($cover['months'] === null) {
            $signals[] = $this->signal('cover', __('Months of cover'), null, 'months', self::NONE,
                __('No spending in the last :n complete months to measure against.', ['n' => $cover['window']]));
        } else {
            $tone = $cover['months'] < self::COVER_RED_BELOW ? self::RED : ($cover['months'] < self::COVER_TARGET ? self::AMBER : self::GREEN);
            $signals[] = $this->signal('cover', __('Months of cover'), $cover['months'], 'months', $tone,
                __('Cash covers :months months of spending; aim for :target.', ['months' => $pct($cover['months']), 'target' => (int) self::COVER_TARGET]));
        }

        // 3. Surplus and margin.
        if ($f['margin'] === null) {
            $signals[] = $this->signal('margin', __('Surplus and margin'), $f['result'], 'money', self::NONE, __('No income posted yet this year.'));
        } else {
            [$tone, $reason] = match (true) {
                $f['result'] < 0 => [self::RED, __('Spending exceeds income by :amount so far this year (:pct% of income).', ['amount' => $money(-$f['result']), 'pct' => $pct($f['margin'])])],
                $f['margin'] < self::MARGIN_TARGET => [self::AMBER, __('A surplus of :pct% of income; aim for at least :target%.', ['pct' => $pct($f['margin']), 'target' => (int) self::MARGIN_TARGET])],
                default => [self::GREEN, __('A surplus of :pct% of income builds reserves.', ['pct' => $pct($f['margin'])])],
            };
            $signals[] = $this->signal('margin', __('Surplus and margin'), $f['result'], 'money', $tone, $reason);
        }

        // 4. Payroll as a share of income.
        if ($f['payroll_pct'] === null) {
            $signals[] = $this->signal('payroll', __('Payroll as % of income'), null, 'percent', self::NONE, __('No income posted yet this year.'));
        } else {
            [$tone, $reason] = match (true) {
                $f['payroll_pct'] > self::PAYROLL_RED_ABOVE => [self::RED, __('Payroll takes :pct% of income; above :limit% leaves too little for everything else.', ['pct' => $pct($f['payroll_pct']), 'limit' => (int) self::PAYROLL_RED_ABOVE])],
                $f['payroll_pct'] > self::PAYROLL_AMBER_ABOVE => [self::AMBER, __('Payroll takes :pct% of income; keep it under :limit%.', ['pct' => $pct($f['payroll_pct']), 'limit' => (int) self::PAYROLL_AMBER_ABOVE])],
                default => [self::GREEN, __('Payroll takes :pct% of income.', ['pct' => $pct($f['payroll_pct'])])],
            };
            $signals[] = $this->signal('payroll', __('Payroll as % of income'), $f['payroll_pct'], 'percent', $tone, $reason);
        }

        // 5. Fees collected (from the fee records, not the ledger).
        if ($fees['rate'] === null) {
            $signals[] = $this->signal('fees', __('Fees collected'), null, 'percent', self::NONE,
                $fees['session'] ? __('No fees are due yet for :session.', ['session' => $fees['session']]) : __('No school year covers this date.'), 'fees');
        } else {
            $tone = $fees['rate'] < self::FEES_RED_BELOW ? self::RED : ($fees['rate'] < self::FEES_AMBER_BELOW ? self::AMBER : self::GREEN);
            $signals[] = $this->signal('fees', __('Fees collected'), $fees['rate'], 'percent', $tone,
                __(':collected collected of :billed due by :date; :outstanding outstanding.', [
                    'collected' => $money($fees['collected']), 'billed' => $money($fees['billed']),
                    'date' => format_date($asOf), 'outstanding' => $money($fees['outstanding']),
                ]), 'fees');
        }

        // 6. Supplier bills overdue.
        [$tone, $reason] = match (true) {
            ! $payables['available'] || $payables['count'] === 0 => [self::GREEN, __('No supplier bill is past its due date.')],
            $payables['overdue'] > max(0, $f['net_cash']) => [self::RED, trans_choice('{1} One bill past due, :amount: more than the cash held.|[2,*] :count bills past due, :amount in all: more than the cash held.', $payables['count'], ['count' => $payables['count'], 'amount' => $money($payables['overdue'])])],
            default => [self::AMBER, trans_choice('{1} One bill past due, :amount.|[2,*] :count bills past due, :amount in all.', $payables['count'], ['count' => $payables['count'], 'amount' => $money($payables['overdue'])])],
        };
        $signals[] = $this->signal('payables', __('Supplier bills overdue'), $payables['overdue'], 'money', $tone, $reason);

        // 7. Student credit held on 419.
        [$tone, $reason] = match (true) {
            abs($f['credit_held']) < 0.01 => [self::GREEN, __('No student credit is held.')],
            $f['credit_held'] > max(0, $f['net_cash']) => [self::RED, __('The cash held does not cover the money owed to students.')],
            default => [self::GREEN, __('Owed to students until used on a fee or refunded; not income. The cash held covers it.')],
        };
        $signals[] = $this->signal('credit', __('Student credit held (419)'), $f['credit_held'], 'money', $tone, $reason);

        // 8. Budget spent against time gone.
        if (! $budget || $budget['spent_pct'] === null) {
            $signals[] = $this->signal('budget', __('Budget spent'), null, 'percent', self::NONE,
                $budget ? __('The budget sheet :title has no expenditure budgeted.', ['title' => $budget['title']]) : __('No budget sheet covers this date.'));
        } else {
            $ahead = $budget['spent_pct'] - $budget['time_pct'];
            $words = ['spent' => $pct($budget['spent_pct']), 'time' => $pct($budget['time_pct'])];
            [$tone, $reason] = match (true) {
                $ahead > self::BUDGET_AHEAD_RED => [self::RED, __(':spent% of the expense budget spent with :time% of the period gone: well ahead of the year.', $words)],
                $ahead > self::BUDGET_AHEAD_AMBER => [self::AMBER, __(':spent% of the expense budget spent with :time% of the period gone: ahead of the year.', $words)],
                $budget['time_pct'] > self::BUDGET_BEHIND_AFTER && $budget['spent_pct'] < $budget['time_pct'] * self::BUDGET_BEHIND_RATIO => [self::AMBER, __(':spent% of the expense budget spent with :time% of the period gone: far behind, so spending may not be filed against the sheet.', $words)],
                default => [self::GREEN, __(':spent% of the expense budget spent with :time% of the period gone.', $words)],
            };
            $signals[] = $this->signal('budget', __('Budget spent'), $budget['spent_pct'], 'percent', $tone, $reason);
        }

        return $signals;
    }

    private function signal(string $key, string $label, mixed $value, string $unit, string $tone, string $reason, string $source = 'ledger'): array
    {
        return compact('key', 'label', 'value', 'unit', 'tone', 'reason', 'source');
    }

    /** As-of inside the fiscal year: today if the year is running, else its last day (or first, if it has not started). */
    private function clampAsOf(?FiscalYear $year, ?string $asOf): string
    {
        $asOf = Carbon::parse($asOf ?: now())->toDateString();
        if (! $year) {
            return $asOf;
        }
        $start = $year->start_date->toDateString();
        $end = $year->end_date->toDateString();

        return $asOf < $start ? $start : ($asOf > $end ? $end : $asOf);
    }

    private function account(int $id): ?ChartOfAccount
    {
        $this->accounts ??= ChartOfAccount::withTrashed()->get()->keyBy('id');

        return $this->accounts->get($id);
    }

    private function startsWithAny(string $code, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($code, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
