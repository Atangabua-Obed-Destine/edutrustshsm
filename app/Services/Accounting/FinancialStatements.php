<?php

namespace App\Services\Accounting;

use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Trial balance, balance sheet and income statement, all read from POSTED
 * journal lines in one pass (never chart_of_accounts.current_balance).
 *
 * Every account that carries money is reported, in exactly one place, by the
 * side its balance is actually on. That makes the balance sheet balance by
 * construction: the sum of all posted lines is zero, so
 * assets = equity + liabilities + result. Rules, checked against
 * paxhitestbed's FinancialStatements (its gotchas 1-3):
 *
 * - Contra accounts (28, 29, 39, 49, 59) are shown NEGATIVE under the assets
 *   they reduce. Accumulated depreciation is never added to assets.
 * - Classes 4 and 5 go by the side of their balance: an overdrawn bank is a
 *   liability (treasury - liabilities), an overpaid supplier a receivable.
 * - 16-19 are financial debts, not equity.
 * - The result is -(classes 6 + 7 + 8): HAO (class 8) counts.
 * - A heading or inactive account that carries money is still reported, and
 *   flagged: posting rules refuse headings now, but older entries may not.
 */
class FinancialStatements
{
    /** Contra accounts reported negative inside the asset section they reduce. */
    private const CONTRA_ASSET_PREFIXES = ['28', '29', '39', '49', '59'];

    /**
     * Posted debit and credit per account between two dates (either open).
     * $withClosing = false leaves out year-end closing entries (the income
     * statement); balances keep them, since the closing moved the result into
     * equity.
     *
     * @return Collection<int, object{debit: string, credit: string}> keyed by account id
     */
    public function totals(?string $from, ?string $to, bool $withClosing = true): Collection
    {
        return JournalEntryLine::query()
            ->whereHas('journalEntry', function ($q) use ($from, $to, $withClosing) {
                $q->where('is_posted', true);
                if (! $withClosing) {
                    $q->where('journal_type', '!=', 'closing');
                }
                if ($from) {
                    $q->whereDate('entry_date', '>=', $from);
                }
                if ($to) {
                    $q->whereDate('entry_date', '<=', $to);
                }
            })
            ->groupBy('account_id')
            ->selectRaw('account_id, COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->account_id => (object) [
                'debit' => number_format((float) $r->debit, 2, '.', ''),
                'credit' => number_format((float) $r->credit, 2, '.', ''),
            ]]);
    }

    /**
     * Accounts to report: active detail accounts, plus any other account
     * (heading, inactive, deleted) that carries posted money.
     *
     * @param  array<int, int>  $withMoney  account ids that carry posted lines
     */
    public function reportableAccounts(array $withMoney = []): Collection
    {
        return ChartOfAccount::withTrashed()
            ->where(function ($q) use ($withMoney) {
                $q->where(fn ($p) => $p->where('account_category', 'detail')->where('is_active', true)->whereNull('deleted_at'));
                if ($withMoney) {
                    $q->orWhereIn('id', $withMoney);
                }
            })
            ->orderBy('account_code')
            ->get();
    }

    /**
     * Opening balance at $from, the period's movements, and the closing
     * balance at $to; each balance in the column of the side it is on, so
     * opening + period = closing can be read across a row.
     *
     * @return array{rows: Collection, totals: array<string, float>, classes: array<int, array<string, float>>}
     */
    public function trialBalance(?string $from, ?string $to): array
    {
        $period = $this->totals($from, $to);
        $closing = $this->totals(null, $to);
        $opening = $from ? $this->totals(null, Carbon::parse($from)->subDay()->toDateString()) : collect();
        $accounts = $this->reportableAccounts($closing->keys()->merge($period->keys())->unique()->all());

        // Debit minus credit: positive sits in the debit column, negative in
        // the credit column, whatever the account's normal side.
        $net = fn ($t) => $t ? (float) bcsub($t->debit, $t->credit, 2) : 0.0;

        $rows = $accounts->map(function (ChartOfAccount $a) use ($period, $closing, $opening, $net) {
            $p = $period->get($a->id);
            $o = $net($opening->get($a->id));
            $c = $net($closing->get($a->id));

            return (object) [
                'account' => $a,
                'class' => $this->classOf($a),
                'opening_debit' => $o > 0 ? $o : 0.0,
                'opening_credit' => $o < 0 ? -$o : 0.0,
                'period_debit' => $p ? (float) $p->debit : 0.0,
                'period_credit' => $p ? (float) $p->credit : 0.0,
                'closing_debit' => $c > 0 ? $c : 0.0,
                'closing_credit' => $c < 0 ? -$c : 0.0,
                'flag' => $this->flag($a),
            ];
        })->filter(fn ($r) => $r->period_debit != 0 || $r->period_credit != 0 || $r->closing_debit != 0 || $r->closing_credit != 0 || $r->opening_debit != 0 || $r->opening_credit != 0)
            ->values();

        $sum = fn (Collection $rows) => collect(['opening_debit', 'opening_credit', 'period_debit', 'period_credit', 'closing_debit', 'closing_credit'])
            ->mapWithKeys(fn ($k) => [$k => round($rows->sum($k), 2)])->all();
        $all = $sum($rows);

        return [
            'rows' => $rows,
            'totals' => [
                'opening_debit' => $all['opening_debit'],
                'opening_credit' => $all['opening_credit'],
                'debit' => $all['period_debit'],
                'credit' => $all['period_credit'],
                'closing_debit' => $all['closing_debit'],
                'closing_credit' => $all['closing_credit'],
            ],
            'classes' => $rows->groupBy('class')->map($sum)->all(),
        ];
    }

    /** What an OHADA class holds, for headings: "1 Capital accounts". */
    public static function className(int $class): string
    {
        return $class.' '.match ($class) {
            1 => __('Capital accounts'),
            2 => __('Fixed assets'),
            3 => __('Stocks'),
            4 => __('Third parties'),
            5 => __('Treasury'),
            6 => __('Expenses'),
            7 => __('Revenue'),
            8 => __('Other income and expenses (HAO)'),
            9 => __('Commitments and analytical accounts'),
            default => __('Other'),
        };
    }

    /**
     * The balance sheet at $to.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(string $to): array
    {
        $closing = $this->totals(null, $to);
        $accounts = $this->reportableAccounts($closing->keys()->all())->keyBy('id');

        $sections = [
            'fixed_assets' => collect(), 'stocks' => collect(), 'receivables' => collect(), 'cash' => collect(),
            'equity' => collect(), 'financial_debts' => collect(), 'payables' => collect(), 'bank_overdrafts' => collect(),
            // Class 9 (commitments, analytical) and anything outside 1-9: a
            // separate double entry, shown apart and kept out of the totals.
            'unclassified' => collect(),
        ];
        $resultBalance = '0';

        foreach ($closing as $accountId => $t) {
            $account = $accounts->get($accountId);
            if (! $account) {
                continue;
            }
            $net = bcsub($t->debit, $t->credit, 2); // debit-positive
            if (bccomp($net, '0', 2) === 0) {
                continue;
            }

            $class = $this->classOf($account);
            $code = (string) $account->account_code;

            if (in_array($class, [6, 7, 8], true)) {
                $resultBalance = bcadd($resultBalance, $net, 2);
                continue;
            }

            $contra = $this->isContraAsset($code);
            [$section, $value] = match (true) {
                $class === 2 => ['fixed_assets', $net],
                $class === 3 => ['stocks', $net],
                $class === 4 && $contra => ['receivables', $net],
                $class === 4 => bccomp($net, '0', 2) > 0 ? ['receivables', $net] : ['payables', bcmul($net, '-1', 2)],
                $class === 5 && $contra => ['cash', $net],
                $class === 5 => bccomp($net, '0', 2) > 0 ? ['cash', $net] : ['bank_overdrafts', bcmul($net, '-1', 2)],
                $class === 1 && $this->isFinancialDebt($code) => ['financial_debts', bcmul($net, '-1', 2)],
                $class === 1 => ['equity', bcmul($net, '-1', 2)],
                default => ['unclassified', $net],
            };

            $sections[$section]->push((object) [
                'account' => $account,
                'balance' => (float) $value,
                'contra' => $contra,
                'flag' => $this->flag($account),
            ]);
        }

        // Result = -(6 + 7 + 8), credit-positive. Split this exercice's result
        // from earlier results not yet closed into retained earnings.
        $netResult = (float) bcmul($resultBalance, '-1', 2);
        $yearStart = FiscalYear::forDate($to)?->start_date?->toDateString();
        $earlierResult = 0.0;
        if ($yearStart) {
            $before = Carbon::parse($yearStart)->subDay()->toDateString();
            $earlierResult = $this->resultBetween(null, $before);
        }
        $currentResult = round($netResult - $earlierResult, 2);

        $sum = fn (string ...$keys) => round(collect($keys)->sum(fn ($k) => $sections[$k]->sum('balance')), 2);
        $totalAssets = $sum('fixed_assets', 'stocks', 'receivables', 'cash');
        $totalEquity = round($sum('equity') + $netResult, 2);
        $totalLiab = $sum('financial_debts', 'payables', 'bank_overdrafts');

        return [
            'sections' => $sections,
            'netResult' => $netResult,
            'currentResult' => $currentResult,
            'earlierResult' => round($earlierResult, 2),
            'yearStart' => $yearStart,
            'totalAssets' => $totalAssets,
            'totalEquity' => $totalEquity,
            'totalLiab' => $totalLiab,
            'balanced' => abs($totalAssets - ($totalEquity + $totalLiab)) < 0.01,
            'flagged' => collect($sections)->flatten(1)->filter(fn ($r) => $r->flag)->values(),
            'unclassified' => $sections['unclassified'],
        ];
    }

    /**
     * Income statement for a period: revenue (7), expenses (6) and
     * out-of-ordinary items (HAO, class 8).
     *
     * @return array<string, mixed>
     */
    public function incomeStatement(?string $from, ?string $to): array
    {
        // Without the year-end closing entry: it brings 6, 7 and 8 back to
        // zero, so a closed year's statement would otherwise show nothing.
        $totals = $this->totals($from, $to, withClosing: false);
        $accounts = $this->reportableAccounts($totals->keys()->all());

        $revenue = collect();
        $expense = collect();
        $hao = collect();

        foreach ($accounts as $a) {
            $t = $totals->get($a->id);
            if (! $t) {
                continue;
            }
            $net = (float) bcsub($t->debit, $t->credit, 2);
            if (abs($net) < 0.01) {
                continue;
            }
            $class = $this->classOf($a);
            $row = fn (float $balance) => (object) ['account' => $a, 'balance' => $balance, 'flag' => $this->flag($a)];

            match ($class) {
                7 => $revenue->push($row(-$net)),
                6 => $expense->push($row($net)),
                // Gains positive, charges negative.
                8 => $hao->push($row(-$net)),
                default => null,
            };
        }

        $totalRevenue = round($revenue->sum('balance'), 2);
        $totalExpense = round($expense->sum('balance'), 2);
        $totalHao = round($hao->sum('balance'), 2);

        return [
            'revenue' => $revenue,
            'expense' => $expense,
            'hao' => $hao,
            'totalRevenue' => $totalRevenue,
            'totalExpense' => $totalExpense,
            'totalHao' => $totalHao,
            'operatingResult' => round($totalRevenue - $totalExpense, 2),
            'netResult' => round($totalRevenue - $totalExpense + $totalHao, 2),
        ];
    }

    /** Result (credit-positive) of everything posted to classes 6-8 between two dates. */
    public function resultBetween(?string $from, ?string $to): float
    {
        $totals = $this->totals($from, $to);
        if ($totals->isEmpty()) {
            return 0.0;
        }

        $accounts = ChartOfAccount::withTrashed()->whereIn('id', $totals->keys())->get();
        $sum = '0';
        foreach ($accounts as $a) {
            if (in_array($this->classOf($a), [6, 7, 8], true)) {
                $t = $totals->get($a->id);
                $sum = bcadd($sum, bcsub($t->credit, $t->debit, 2), 2);
            }
        }

        return (float) $sum;
    }

    public function classOf(ChartOfAccount $account): int
    {
        $digit = substr((string) $account->account_code, 0, 1);

        return ctype_digit($digit) && $digit !== '0' ? (int) $digit : (int) $account->class_number;
    }

    private function isContraAsset(string $code): bool
    {
        foreach (self::CONTRA_ASSET_PREFIXES as $prefix) {
            if (str_starts_with($code, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isFinancialDebt(string $code): bool
    {
        return (bool) preg_match('/^1[6-9]/', $code);
    }

    /** Why an account carrying money would not normally be on a report, or null. */
    private function flag(ChartOfAccount $account): ?string
    {
        return match (true) {
            $account->trashed() => 'deleted',
            $account->account_category !== 'detail' => 'heading',
            ! $account->is_active => 'inactive',
            default => null,
        };
    }
}
