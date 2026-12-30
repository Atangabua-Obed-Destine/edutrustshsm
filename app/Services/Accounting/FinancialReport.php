<?php

namespace App\Services\Accounting;

use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Payroll;
use App\Models\StudentFee;
use App\Services\CashFlowStatementService;
use App\Services\DepreciationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The full financial report: income statement, balance sheet, cash flow and
 * trial balance with the detail behind them, in one document a bank, a board
 * or an auditor can be handed (paxhitestbed FinancialReport parity).
 *
 * Every figure comes from the same services as the screens, read from the
 * posted ledger, so each table adds up to the statement it explains. What the
 * books do not hold (fees still owed while fees count on payment, salaries
 * prepared and not paid, balances from before the system) is said in the
 * notes rather than left out.
 */
class FinancialReport
{
    public function __construct(
        protected FinancialStatements $statements,
        protected CashFlowStatementService $cashFlow,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(FiscalYear $year, ?string $to = null): array
    {
        $from = $year->start_date->toDateString();
        $yearEnd = $year->end_date->toDateString();
        // Never past the year, never past today: a date to come has nothing
        // in the books and would read as a finished year.
        $to = $to ? Carbon::parse($to)->toDateString() : $yearEnd;
        $to = max(min($to, $yearEnd, now()->toDateString()), $from);

        $previous = FiscalYear::whereDate('end_date', '<', $from)->orderByDesc('end_date')->first();
        $prevFrom = $previous?->start_date->toDateString();
        $prevTo = $previous?->end_date->toDateString();

        $income = $this->statements->incomeStatement($from, $to);
        $incomeBefore = $previous ? $this->statements->incomeStatement($prevFrom, $prevTo) : null;
        $sheet = $this->statements->balanceSheet($to);
        $sheetBefore = $previous ? $this->statements->balanceSheet($prevTo) : null;
        $assets = $this->assets($to);

        return [
            'year' => $year,
            'from' => $from,
            'to' => $to,
            'interim' => $to < $yearEnd,
            'previous' => $previous,
            'prevFrom' => $prevFrom,
            'prevTo' => $prevTo,
            'income' => $income,
            'incomeBefore' => $incomeBefore,
            'incomeLines' => $this->incomeSideBySide($income, $incomeBefore),
            'sheet' => $sheet,
            'sheetBefore' => $sheetBefore,
            'sheetLines' => $this->sheetSideBySide($sheet, $sheetBefore),
            'cash' => $this->cashFlow->statement($from, $to),
            'cashBefore' => $previous ? $this->cashFlow->statement($prevFrom, $prevTo) : null,
            'months' => $this->months($from, $to),
            'sources' => $this->sources($from, $to),
            'assets' => $assets,
            'trial' => $this->statements->trialBalance($from, $to),
            'notes' => $this->notes($to, $yearEnd, $sheet, $prevTo, $assets),
        ];
    }

    /** Each account once, this period and the year before beside it. */
    protected function incomeSideBySide(array $now, ?array $before): array
    {
        $out = [];
        foreach (['revenue', 'expense', 'hao'] as $part) {
            $out[$part] = $this->join($now[$part], $before[$part] ?? collect());
        }

        return $out;
    }

    /** The same for each section of the balance sheet. */
    protected function sheetSideBySide(array $now, ?array $before): array
    {
        $out = [];
        foreach (array_keys($now['sections']) as $part) {
            $out[$part] = $this->join($now['sections'][$part], $before['sections'][$part] ?? collect());
        }

        return $out;
    }

    /** Rows of {account, balance} on two dates, joined by account: one gone to nothing still shows. */
    protected function join(Collection $now, Collection $before): Collection
    {
        $a = $now->keyBy(fn ($r) => $r->account->id);
        $b = $before->keyBy(fn ($r) => $r->account->id);

        return $a->keys()->merge($b->keys())->unique()
            ->map(fn ($id) => (object) [
                'account' => ($a[$id] ?? $b[$id])->account,
                'now' => isset($a[$id]) ? (float) $a[$id]->balance : 0.0,
                'before' => isset($b[$id]) ? (float) $b[$id]->balance : 0.0,
            ])
            ->sortBy(fn ($r) => (string) $r->account->account_code, SORT_STRING)
            ->values();
    }

    /** Posted lines of a period, the year-end closing left out: it empties 6, 7 and 8. */
    protected function lines(?string $from, string $to)
    {
        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereNull('e.deleted_at')
            ->where('e.is_posted', true)
            ->where('e.journal_type', '!=', 'closing')
            ->when($from, fn ($q) => $q->whereDate('e.entry_date', '>=', $from))
            ->whereDate('e.entry_date', '<=', $to);
    }

    /** Income and expenses month by month, the empty months included. */
    protected function months(string $from, string $to): array
    {
        $rows = $this->lines($from, $to)
            ->whereIn(DB::raw('SUBSTR(a.account_code, 1, 1)'), ['6', '7'])
            ->selectRaw("SUBSTR(e.entry_date, 1, 7) AS m,
                SUM(CASE WHEN SUBSTR(a.account_code, 1, 1) = '7' THEN l.credit - l.debit ELSE 0 END) AS income,
                SUM(CASE WHEN SUBSTR(a.account_code, 1, 1) = '6' THEN l.debit - l.credit ELSE 0 END) AS expenses")
            ->groupBy(DB::raw('SUBSTR(e.entry_date, 1, 7)'))->get()->keyBy('m');

        $out = [];
        for ($c = Carbon::parse($from)->startOfMonth(); $c->toDateString() <= $to; $c->addMonth()) {
            $r = $rows[$c->format('Y-m')] ?? null;
            $out[] = (object) [
                'label' => $c->translatedFormat('F Y'),
                'income' => round((float) ($r->income ?? 0), 2),
                'expenses' => round((float) ($r->expenses ?? 0), 2),
            ];
        }

        return $out;
    }

    /**
     * What each income and expense account is made of, in the words the
     * money was recorded under: the income and expense categories, and for
     * the rest what made the entry (fees, payroll, depreciation).
     */
    protected function sources(string $from, string $to): Collection
    {
        return $this->lines($from, $to)
            ->whereIn(DB::raw('SUBSTR(a.account_code, 1, 1)'), ['6', '7'])
            ->leftJoin('expenses as x', fn ($j) => $j->on('x.id', '=', 'e.reference_id')->where('e.reference_type', '=', 'expense'))
            ->leftJoin('expense_categories as xc', 'xc.id', '=', 'x.category_id')
            ->leftJoin('incomes as i', fn ($j) => $j->on('i.id', '=', 'e.reference_id')->where('e.reference_type', '=', 'income'))
            ->leftJoin('income_categories as ic', 'ic.id', '=', 'i.category_id')
            ->selectRaw('a.account_code AS code, a.account_name AS name, a.account_name_fr AS name_fr, e.reference_type AS kind,
                COALESCE(xc.title, ic.title) AS category, SUM(l.credit - l.debit) AS net')
            ->groupBy('a.account_code', 'a.account_name', 'a.account_name_fr', 'e.reference_type', 'xc.title', 'ic.title')
            ->get()
            ->map(function ($r) {
                $kind = (string) $r->kind;
                // The French name on a French page, when the chart has it.
                if (app()->getLocale() === 'fr' && trim((string) $r->name_fr) !== '') {
                    $r->name = $r->name_fr;
                }
                $r->label = $r->category ?: match (true) {
                    in_array($kind, ['fee_payment', 'student_credit', 'arrears_collected', 'credit_refund', FeeAccrual::REFERENCE_TYPE], true) => __('Student fees'),
                    str_starts_with($kind, 'payroll') => __('Payroll'),
                    str_starts_with($kind, 'supplier_') => __('Supplier bills'),
                    in_array($kind, [DepreciationService::REF_DEPRECIATION, DepreciationService::REF_DISPOSAL], true) => __('Depreciation and disposals'),
                    default => __('Other entries'),
                };

                return $r;
            })
            ->groupBy(fn ($r) => $r->code.'|'.$r->label)
            ->map(fn ($g) => (object) [
                'code' => (string) $g[0]->code, 'name' => $g[0]->name, 'label' => $g[0]->label,
                'amount' => round($g->sum('net') * (((string) $g[0]->code)[0] === '7' ? 1 : -1), 2),
            ])
            ->filter(fn ($r) => abs($r->amount) > 0.004)
            ->sort(fn ($a, $b) => strcmp($a->code, $b->code) ?: $b->amount <=> $a->amount)
            ->values();
    }

    /**
     * The asset register on the date: what the school holds, its cost, the
     * depreciation charged so far and what is left. Assets disposed of by
     * then are left out.
     */
    protected function assets(string $to): Collection
    {
        $entered = JournalEntry::where('reference_type', DepreciationService::REF_ASSET_ENTRY)
            ->where('is_reversed', false)->where('is_posted', true)->whereDate('entry_date', '<=', $to)->pluck('reference_id')->flip();

        return FixedAsset::with('category:id,name')
            ->whereDate('acquisition_date', '<=', $to)
            ->where(fn ($q) => $q->whereNotIn('status', ['disposed', 'written_off'])
                ->orWhereNull('disposal_date')->orWhereDate('disposal_date', '>', $to))
            ->orderBy('acquisition_date')->get()
            ->map(function (FixedAsset $asset) use ($to, $entered) {
                $charged = (float) $asset->schedules()
                    ->where(fn ($q) => $q->where('before_books', true)
                        ->orWhere(fn ($p) => $p->where('is_posted', true)->whereDate('period_date', '<=', $to)))
                    ->sum('amount');

                return (object) [
                    'date' => $asset->acquisition_date->toDateString(),
                    'name' => $asset->name,
                    'category' => $asset->category?->name,
                    'cost' => round((float) $asset->cost, 2),
                    'charged' => round($charged, 2),
                    'left' => round((float) $asset->cost - $charged, 2),
                    'entered' => isset($entered[$asset->id]),
                ];
            });
    }

    /**
     * What a reader has to know to read the figures rightly.
     *
     * @return array<int, array{title: string, text: string}>
     */
    protected function notes(string $to, string $yearEnd, array $sheet, ?string $prevTo, Collection $assets): array
    {
        $d = fn ($date) => Carbon::parse($date)->format('d/m/Y');
        $money = fn ($v) => format_amount((float) $v, true);
        $today = now()->format('d/m/Y');
        $notes = [];

        $notes[] = ['title' => __('Basis'), 'text' => __('These statements are drawn from the entries posted in the school\'s accounting system. They have not been audited.')];

        if ($to < $yearEnd) {
            $notes[] = ['title' => __('Interim figures'), 'text' => __('The year runs to :end. These figures stop at :to and are not those of a full year.', ['end' => $d($yearEnd), 'to' => $d($to)])];
        }

        $owed = (float) StudentFee::where('status', '!=', 'waived')->where('balance', '>', 0)->sum('balance');
        $notes[] = FeeAccrual::enabled()
            ? ['title' => __('Student fees'), 'text' => __('Fees are counted as income when they are billed, not when they are paid. On :today pupils still owed :total.', ['today' => $today, 'total' => $money($owed)])]
            : ['title' => __('Student fees'), 'text' => __('Fees are counted as income when they are paid. On :today pupils still owed :total. That money is not in these statements.', ['today' => $today, 'total' => $money($owed)])];

        $unpaid = Payroll::where('status', Payroll::STATUS_UNPAID)->selectRaw('COUNT(*) AS n, COALESCE(SUM(gross_salary), 0) AS gross')->first();
        if ($unpaid && $unpaid->n > 0) {
            $notes[] = ['title' => __('Salaries not yet paid'), 'text' => __(':n salaries are prepared in the system and not marked paid, :gross before deductions. They are not in these statements.', ['n' => $unpaid->n, 'gross' => $money($unpaid->gross)])];
        }

        $fixed = $sheet['sections']['fixed_assets'];
        $cost = (float) $fixed->filter(fn ($r) => ! $r->contra)->sum('balance');
        if ($cost > 0.004 && ! $fixed->contains(fn ($r) => $r->contra)) {
            $notes[] = ['title' => __('Fixed assets'), 'text' => __('Equipment and other assets are shown at what they cost. No depreciation has been charged.')];
        }
        $registered = (float) $assets->sum('cost');
        if (abs($registered - $cost) > 0.5) {
            $notes[] = ['title' => __('Asset register'), 'text' => __('The asset register holds :register at cost; the ledger\'s asset accounts hold :ledger. Assets registered but never entered, or bought through an expense and never registered, make the difference.', ['register' => $money($registered), 'ledger' => $money($cost)])];
        }

        $hasOpening = JournalEntry::where('journal_type', 'opening')->where('is_posted', true)->whereDate('entry_date', '<=', $to)->exists();
        $owns = fn (string $code) => $fixed->contains(fn ($r) => str_starts_with((string) $r->account->account_code, $code));
        $missing = array_keys(array_filter([
            __('capital') => $sheet['sections']['equity']->isEmpty(),
            __('land') => ! $owns('22'),
            __('buildings') => ! $owns('23'),
            __('vehicles') => ! $owns('245'),
            __('loans') => $sheet['sections']['financial_debts']->isEmpty(),
        ]));
        // One opening entry (a bank balance, say) does not mean all were
        // made, so what is missing is still named.
        if ($missing) {
            $notes[] = ['title' => __('Not in these statements'), 'text' => $hasOpening
                ? __('The balance sheet has no figure for: :list. If the school has any of these, they are not shown here.', ['list' => implode(', ', $missing)])
                : __('No balances from before the system was started have been entered. The balance sheet has no figure for: :list. If the school has any of these, they are not shown here.', ['list' => implode(', ', $missing)])];
        }

        // An income category may post to an amount owed: money collected for
        // someone else. That cash is not the school's to spend.
        $forOthers = DB::table('default_account_mappings')->where('mapping_type', 'income')->where('status', 'active')->pluck('credit_account_id');
        $held = $sheet['sections']['payables']->filter(fn ($r) => $forOthers->contains($r->account->id) && $r->balance > 0.004);
        if ($held->isNotEmpty()) {
            $notes[] = ['title' => __('Money held for others'), 'text' => __('Cash includes :amount collected for others and not yet sent on (:accounts). It is shown as an amount owed, not as income of the school.', ['amount' => $money($held->sum('balance')), 'accounts' => $held->map(fn ($r) => $r->account->account_code.' '.$r->account->account_name)->implode(', ')])];
        }

        $banks = $sheet['sections']['cash']->concat($sheet['sections']['bank_overdrafts']);
        if ($banks->count() === 1) {
            $a = $banks->first()->account;
            $notes[] = ['title' => __('Cash and banks'), 'text' => __('All money received and paid is recorded in one account, :account. It covers cash in hand, the bank and mobile money together.', ['account' => $a->account_code.' '.$a->account_name])];
        }

        // Cash cannot go below zero: money was spent whose origin is not in
        // the books. Better said here than found by the reader.
        $tills = ChartOfAccount::where('account_code', 'like', '57%')->get();
        foreach (array_filter([$prevTo, $to]) as $date) {
            $below = $tills->sum(fn ($a) => min((float) $a->postedBalance(null, $date), 0));
            if ($below < -0.004) {
                $notes[] = ['title' => __('Cash below zero'), 'text' => __('On :date the books show :amount more paid out of cash than was recorded coming in. The money that paid for it has not been entered.', ['date' => $d($date), 'amount' => $money(-$below)])];
            }
        }

        if ($sheet['unclassified']->isNotEmpty()) {
            $notes[] = ['title' => __('Accounts outside classes 1 to 8'), 'text' => __('Some accounts carry money outside classes 1 to 8 (:accounts). They are not in the balance sheet totals.', ['accounts' => $sheet['unclassified']->map(fn ($r) => $r->account->account_code)->implode(', ')])];
        }

        return $notes;
    }
}
