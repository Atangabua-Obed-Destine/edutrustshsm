<?php

namespace App\Services\EdutrustPay;

use App\Support\BranchContext;
use Carbon\Carbon;
use EdutrustPay\Contract\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One branch's books for one calendar month, from its own posted journal
 * entries: income and spending by OHADA group, cash at the start and the end,
 * control totals, staff pay, what is owed to suppliers, and the checks the
 * console makes on the books themselves.
 *
 * THE CALENDAR MONTH IS THE UNIT, NOT THE ACCOUNTING PERIOD. An entry may have
 * no period, and the body adds up schools whose years begin in different
 * months. Months are the only thing that adds up across all of them.
 *
 * EVERY FIGURE COMES FROM THE LINES, as on the school's own statements (see
 * FinancialStatements and CashFlowStatementService, whose rules these are), and
 * never from the balance kept on the account, which is only a convenience.
 *
 *   income      class 7, and what is out of the ordinary and earned (82, 84, 86, 88)
 *   spending    class 6, and what is out of the ordinary and spent (81, 83, 85, 87, 89)
 *   cash        class 5, except 59 (provisions)
 *
 * THE YEAR-END CLOSING ENTRY IS LEFT OUT of every figure. It empties classes 6,
 * 7 and 8 into the result, so with it the last month of a year would show the
 * year taken away; and it is written long after that month was sent, which would
 * make a closed month look rewritten each time a school closed its year.
 *
 * Branch by hand: the branch scope is inactive when this runs from the scheduler.
 */
class LedgerSummaryService
{
    private string $start;

    private string $end;

    public function __construct(private int $branchId, string $period)
    {
        $month = Carbon::createFromFormat('!Y-m', $period);

        $this->start = $month->toDateString();
        $this->end = $month->copy()->endOfMonth()->toDateString();
    }

    /* ------------------------------------------------- is there a ledger? */

    /** Posted entries dated in the month. */
    public function entryCount(): int
    {
        return $this->entries()->whereDate('e.entry_date', '>=', $this->start)->count();
    }

    /** Posted entries dated by the end of the month. */
    public function entriesSoFar(): int
    {
        return $this->entries()->count();
    }

    /** Entries typed for the month and not posted: they are in no figure. */
    public function drafts(): int
    {
        return $this->ofBranch(DB::table('journal_entries as e'))
            ->where('e.is_posted', false)
            // One taken back is history, not a draft (JournalEntry::scopeDraft).
            ->where('e.is_reversed', false)
            ->whereDate('e.entry_date', '>=', $this->start)
            ->whereDate('e.entry_date', '<=', $this->end)
            ->count();
    }

    /**
     * Posted entries that name no branch, in a system with more than one: their
     * numbers. Whose they are cannot be told, so no branch's books can be
     * summarised. A year-end closing is in no figure here, so it stops nothing.
     *
     * @return list<string>
     */
    public function entriesOfNoBranch(): array
    {
        if (BranchContext::onlyBranch() === $this->branchId) {
            return [];
        }

        return DB::table('journal_entries')->whereNull('branch_id')->whereNull('deleted_at')
            ->where('is_posted', true)->where('journal_type', '!=', 'closing')
            ->whereDate('entry_date', '<=', $this->end)->orderBy('entry_date')->orderBy('id')
            ->pluck('entry_number')->map(fn ($number) => (string) $number)->all();
    }

    /* --------------------------------------------------- income, spending */

    /**
     * @return array{income: array<string, Money>, expenditure: array<string, Money>, surplus: Money}
     */
    public function result(): array
    {
        $income = $expenditure = [];
        $total = Money::zero();

        foreach ($this->monthByAccount() as $row) {
            [$side, $group] = self::placeOf((string) $row->code, (int) $row->class_number);

            if ($side === null) {
                continue;
            }

            // Each in its own direction: fees given back lower the income, they
            // are not a cost.
            $net = Money::fromNumeric(bcsub((string) $row->credit, (string) $row->debit, 2));
            $total = $total->add($net);

            if ($side === 'income') {
                $income[$group] = ($income[$group] ?? Money::zero())->add($net);
            } else {
                $expenditure[$group] = ($expenditure[$group] ?? Money::zero())->subtract($net);
            }
        }

        $used = fn (array $groups) => array_filter($groups, fn (Money $m) => ! $m->isZero());

        return ['income' => $used($income), 'expenditure' => $used($expenditure), 'surplus' => $total];
    }

    /**
     * Which side of the result an account belongs to, and its two-digit group.
     *
     * The class is the first digit of the code, as on the school's statements.
     * In class 8 the odd groups are charges and the even ones are income.
     *
     * @return array{0: 'income'|'expenditure'|null, 1: string}
     */
    public static function placeOf(string $code, int $classNumber): array
    {
        $digits = preg_match('/^[1-9]\d?/', $code, $m) ? $m[0] : (string) $classNumber;
        $group = str_pad($digits, 2, '0');

        return [match ($group[0]) {
            '7' => 'income',
            '6' => 'expenditure',
            '8' => (int) $group[1] % 2 === 0 ? 'income' : 'expenditure',
            default => null,
        }, $group];
    }

    /**
     * The school's own names for its income and spending groups, from the
     * two-digit headings of its chart of accounts.
     *
     * @return array<string, string>
     */
    public function groupNames(): array
    {
        $french = app()->getLocale() === 'fr';

        return DB::table('chart_of_accounts')
            ->whereNull('deleted_at')
            ->whereIn('class_number', [6, 7, 8])
            ->orderBy('account_code')
            ->get(['account_code', 'account_name', 'account_name_fr'])
            ->filter(fn ($a) => preg_match('/^[678]\d$/', (string) $a->account_code) === 1)
            ->mapWithKeys(fn ($a) => [(string) $a->account_code => mb_substr(trim((string) (($french ? $a->account_name_fr : null) ?: $a->account_name)), 0, 120)])
            ->filter(fn (string $name) => $name !== '')
            ->all();
    }

    /* ---------------------------------------------------------------- cash */

    /**
     * Cash and bank at the start of the month, what moved, and at its end.
     *
     * The opening is everything posted before the month, which is exactly what
     * the month before closes on. The closing is worked out from the two, so the
     * three always agree.
     *
     * @return array{opening: Money, movement: Money, closing: Money}
     */
    public function cash(): array
    {
        $row = $this->lines()
            ->where('a.account_code', 'like', '5%')->where('a.account_code', 'not like', '59%')
            ->selectRaw('COALESCE(SUM(CASE WHEN e.entry_date < ? THEN l.debit - l.credit ELSE 0 END), 0) as opening', [$this->start])
            ->selectRaw('COALESCE(SUM(CASE WHEN e.entry_date >= ? THEN l.debit - l.credit ELSE 0 END), 0) as movement', [$this->start])
            ->first();

        $opening = Money::fromNumeric((string) $row->opening);
        $movement = Money::fromNumeric((string) $row->movement);

        return ['opening' => $opening, 'movement' => $movement, 'closing' => $opening->add($movement)];
    }

    /* ------------------------------------------------ checks on the books */

    /**
     * @return array{total_debits: Money, total_credits: Money, journal_entry_count: int, unposted_count: int}
     */
    public function control(): array
    {
        $rows = $this->monthByAccount();

        return [
            'total_debits' => Money::sum($rows->map(fn ($r) => Money::fromNumeric((string) $r->debit))->all()),
            'total_credits' => Money::sum($rows->map(fn ($r) => Money::fromNumeric((string) $r->credit))->all()),
            'journal_entry_count' => $this->entryCount(),
            'unposted_count' => $this->drafts(),
        ];
    }

    /**
     * A fingerprint of the month's posted lines: it changes when a line does,
     * even when no total does, as when an amount is moved between two accounts.
     *
     * By account number in the database, not by code: giving an account another
     * code moves nothing by itself, and the groups are compared on their own.
     */
    public function hash(): string
    {
        $hash = hash_init('sha256');

        $lines = $this->lines()
            ->whereDate('e.entry_date', '>=', $this->start)
            ->orderBy('e.id')->orderBy('l.line_number')->orderBy('l.id')
            ->select('e.entry_number', 'e.entry_date', 'l.account_id', 'l.debit', 'l.credit');

        foreach ($lines->cursor() as $l) {
            hash_update($hash, implode('|', [
                $l->entry_number, substr((string) $l->entry_date, 0, 10), $l->account_id,
                number_format((float) $l->debit, 2, '.', ''), number_format((float) $l->credit, 2, '.', ''),
            ])."\n");
        }

        return 'sha256:'.hash_final($hash);
    }

    /** Entries of the month that take back another one. */
    public function reversals(): int
    {
        return $this->entries()->whereDate('e.entry_date', '>=', $this->start)->whereNotNull('e.reversed_entry_id')->count();
    }

    /**
     * Entries dated in the month and written after it had ended.
     *
     * Not "typed later than its date", which is true of most entries of an
     * office. A correction and what it corrects are left out: together they come
     * to nothing, and the reversals are counted apart.
     */
    public function lateEntries(): int
    {
        return $this->entries()
            ->whereDate('e.entry_date', '>=', $this->start)
            ->where('e.created_at', '>', $this->end.' 23:59:59')
            ->whereNull('e.reversed_entry_id')
            ->where('e.is_reversed', false)
            ->count();
    }

    /** What the school's own audit trail recorded in the month. */
    public function auditEvents(): int
    {
        return $this->ofBranch(DB::table('audit_logs as e'), trashable: false)
            ->whereBetween('e.created_at', [$this->start.' 00:00:00', $this->end.' 23:59:59'])
            ->count();
    }

    /* ----------------------------------------------------------- staff pay */

    /**
     * What staff cost in the month, and what is still owed to the tax office
     * and the social insurance at its end. Null before the first salary is paid
     * through payroll; afterwards a month with none is a real zero, and the tax
     * withheld in earlier months stays owed until it is paid over.
     *
     * The cost is what paying the salaries put on class 6: gross pay and the
     * employer's contributions, before a loan or an advance is recovered from
     * the net (recovering one is not cheaper staff). In the month they were
     * paid, as in the books and in the daybook.
     *
     * What is owed is the balance of the tax and social insurance accounts
     * (43, 44) that payroll uses, so a payment made over takes it down.
     *
     * @return array{cost: Money, owed: Money}|null
     */
    public function payroll(): ?array
    {
        $posted = fn () => $this->lines()->where('e.reference_type', 'payroll');
        $unposted = $this->payslipsOutsideTheBooks();

        if (! $posted()->exists() && $unposted->isEmpty()) {
            return null;
        }

        $cost = Money::fromNumeric((string) $posted()
            ->whereDate('e.entry_date', '>=', $this->start)
            ->where('a.account_code', 'like', '6%')
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as cost')
            ->value('cost'));

        foreach ($unposted as $slip) {
            if (substr((string) $slip->pay_date, 0, 10) >= $this->start) {
                $cost = $cost->add(FeesAtMonthEnd::money(FeesAtMonthEnd::cents($slip->cost)));
            }
        }

        return ['cost' => $cost, 'owed' => $this->taxOwed($unposted)];
    }

    /**
     * Account by account: paying one office too much does not settle another.
     *
     * The tax of a payslip the books do not have is added to the account it is
     * owed on before anything is cut off at nothing, so that paying it over,
     * which the books do have, takes it down. A payslip from before each tax had
     * its own account says only how much: what was paid over beyond what the
     * books owe settles that first.
     */
    private function taxOwed(\Illuminate\Support\Collection $unposted): Money
    {
        $ofNoAccount = (int) $unposted->sum(fn ($slip) => FeesAtMonthEnd::cents($slip->tax));

        $onAccounts = DB::table('payroll_tax_lines')->whereIn('payroll_id', $unposted->pluck('id'))->whereNotNull('liability_account_id')
            ->groupBy('liability_account_id')
            ->selectRaw('liability_account_id as account_id, SUM(employee_amount + employer_amount) as tax')
            ->pluck('tax', 'account_id');

        $accounts = $this->lines()->whereIn('e.reference_type', ['payroll', 'tax_remittance'])
            ->where(fn ($q) => $q->where('a.account_code', 'like', '43%')->orWhere('a.account_code', 'like', '44%'))
            ->distinct()->pluck('l.account_id');

        $owed = $this->lines()->whereIn('l.account_id', $accounts->merge($onAccounts->keys())->unique())
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id, SUM(l.credit - l.debit) as owed')
            ->pluck('owed', 'account_id')
            ->map(fn ($v) => FeesAtMonthEnd::cents($v))
            ->all();

        foreach ($onAccounts as $account => $amount) {
            $part = min($ofNoAccount, FeesAtMonthEnd::cents($amount));
            $owed[$account] = ($owed[$account] ?? 0) + $part;
            $ofNoAccount -= $part;
        }

        $tooMuch = array_sum(array_map(fn (int $cents) => max(0, -$cents), $owed));

        return FeesAtMonthEnd::money(array_sum(array_map(fn (int $cents) => max(0, $cents), $owed)) + max(0, $ofNoAccount - $tooMuch));
    }

    /**
     * Salaries paid before the school kept books, which no entry holds: at the
     * same cost the entry would have had (PayrollAccountingService).
     */
    private function payslipsOutsideTheBooks(): \Illuminate\Support\Collection
    {
        return $this->ofBranch(DB::table('payrolls as e'), trashable: false)
            ->where('e.status', \App\Models\Payroll::STATUS_PAID)
            ->whereNotNull('e.pay_date')
            ->whereDate('e.pay_date', '<=', $this->end)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as j')
                ->where('j.reference_type', 'payroll')->whereColumn('j.reference_id', 'e.id'))
            ->selectRaw('e.id, e.pay_date, e.tax + e.employer_tax as tax, e.gross_salary + e.employer_tax + COALESCE((
                SELECT SUM(d.amount) FROM payroll_details d
                WHERE d.payroll_id = e.id AND d.status = 0 AND (d.staff_loan_id IS NOT NULL OR d.liability_account_id IS NOT NULL)
            ), 0) as cost')
            ->get();
    }

    /* ----------------------------------------------------------- suppliers */

    /**
     * What the school owed its suppliers at month end, by how long it was past
     * the day it was due. One source: the suppliers' bills when the school keeps
     * them here (the bills agree with account 401), else the suppliers' accounts
     * (40) of the books. Null when it has neither.
     *
     * @return array{total: Money, ageing: array{0_30: Money, 31_60: Money, 61_90: Money, 90_plus: Money}}|null
     */
    public function payables(): ?array
    {
        $bills = $this->ofBranch(app(\App\Services\Accounting\SupplierPayables::class)->owedQuery($this->end), 'bj', trashable: false)->get();

        // Bills taken back since, or not yet approved then, still say that bills are how this school does it.
        if ($bills->isNotEmpty() || $this->ofBranch(DB::table('supplier_bills as b')->join('journal_entries as bj', 'bj.id', '=', 'b.journal_entry_id'), 'bj', trashable: false)->whereDate('bj.entry_date', '<=', $this->end)->exists()) {
            return $this->aged($bills->map(fn ($bill) => [
                (string) ($bill->due_date ?: $bill->bill_date),
                FeesAtMonthEnd::cents($bill->total) - FeesAtMonthEnd::cents($bill->paid),
            ])->all());
        }

        $lines = $this->lines()->where('a.account_code', 'like', '40%')
            ->orderBy('e.entry_date')->orderBy('e.id')
            ->get(['l.account_id', 'e.entry_date', 'l.debit', 'l.credit']);

        if ($lines->isEmpty()) {
            return null;
        }

        // No bill to match a payment to: a payment settles the oldest debt first.
        $owed = [];
        foreach ($lines->groupBy('account_id') as $account) {
            $paid = $account->sum(fn ($l) => FeesAtMonthEnd::cents($l->debit));
            foreach ($account as $l) {
                $credit = FeesAtMonthEnd::cents($l->credit);
                $owed[] = [(string) $l->entry_date, $credit - min($credit, $paid)];
                $paid -= min($credit, $paid);
            }
        }

        return $this->aged($owed);
    }

    /** @param  list<array{0: string, 1: int}>  $owed  day due, cents */
    private function aged(array $owed): array
    {
        $asOf = Carbon::parse($this->end);
        $buckets = ['0_30' => 0, '31_60' => 0, '61_90' => 0, '90_plus' => 0];

        foreach ($owed as [$due, $cents]) {
            if ($cents > 0) {
                $days = max(0, (int) Carbon::parse(substr($due, 0, 10))->diffInDays($asOf, false));
                $buckets[FeesAtMonthEnd::bucket($days)] += $cents;
            }
        }

        return ['total' => FeesAtMonthEnd::money(array_sum($buckets)), 'ageing' => array_map(FeesAtMonthEnd::money(...), $buckets)];
    }

    /* ---------------------------------------------------------------- bank */

    /**
     * The bank and mobile money statements checked against the books in the
     * month: what they said and what the books said on the same day. Null when
     * none was. Only a check that was finished counts, and the last one of each
     * account; a cash count is left out, since the school writes it itself.
     *
     * The two differ by what the bank had not yet seen, a cheque not yet cashed
     * for one. That is the figure the console shows as the difference.
     *
     * @return array{statement: Money, books: Money, reference: string}|null
     */
    public function bankCheck(): ?array
    {
        $checks = DB::table('bank_reconciliations as r')
            ->join('chart_of_accounts as a', 'a.id', '=', 'r.chart_of_account_id')
            ->where('r.status', \App\Models\BankReconciliation::STATUS_COMPLETED)
            ->whereDate('r.statement_date', '>=', $this->start)->whereDate('r.statement_date', '<=', $this->end)
            ->where('a.account_code', 'like', '5%')->where('a.account_code', 'not like', '57%')->where('a.account_code', 'not like', '59%')
            // A bank belongs to the branch whose bank it is on the payment accounts page.
            ->when(BranchContext::onlyBranch() !== $this->branchId, fn ($q) => $q->whereExists(fn ($b) => $b->selectRaw('1')
                ->from('payment_accounts as p')->whereColumn('p.chart_of_account_id', 'a.id')->where('p.branch_id', $this->branchId)))
            ->orderBy('r.statement_date')->orderBy('r.id')
            ->get(['r.chart_of_account_id', 'r.statement_date', 'r.statement_reference', 'r.statement_closing_balance', 'r.book_balance', 'a.account_code'])
            ->keyBy('chart_of_account_id');

        if ($checks->isEmpty()) {
            return null;
        }

        return [
            'statement' => Money::sum($checks->map(fn ($c) => Money::fromNumeric((string) $c->statement_closing_balance))->values()->all()),
            'books' => Money::sum($checks->map(fn ($c) => Money::fromNumeric((string) $c->book_balance))->values()->all()),
            'reference' => mb_substr($checks->map(fn ($c) => trim($c->account_code.' '.$c->statement_reference).' '.substr((string) $c->statement_date, 0, 10))->implode('; '), 0, 120),
        ];
    }

    /* ----------------------------------------------------------- internals */

    private ?\Illuminate\Support\Collection $byAccount = null;

    /** The month's posted debits and credits, account by account. */
    private function monthByAccount(): \Illuminate\Support\Collection
    {
        return $this->byAccount ??= $this->lines()
            ->whereDate('e.entry_date', '>=', $this->start)
            ->groupBy('a.id', 'a.account_code', 'a.class_number')
            ->orderBy('a.account_code')
            ->selectRaw('a.account_code as code, a.class_number, SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->get();
    }

    /** The lines of the branch's posted entries up to month end, with their account. */
    private function lines(): Builder
    {
        return $this->entries()
            ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id');
    }

    /** The branch's posted entries up to month end, without the year-end closing. */
    private function entries(): Builder
    {
        return $this->ofBranch(DB::table('journal_entries as e'))
            ->where('e.is_posted', true)
            ->where('e.journal_type', '!=', 'closing')
            ->whereDate('e.entry_date', '<=', $this->end);
    }

    /** A row with no branch belongs to the only branch there is, as everywhere here. */
    private function ofBranch(Builder $query, string $alias = 'e', bool $trashable = true): Builder
    {
        return $query
            ->when($trashable, fn ($q) => $q->whereNull($alias.'.deleted_at'))
            ->where(fn ($q) => $q->where($alias.'.branch_id', $this->branchId)
                ->when(BranchContext::onlyBranch() === $this->branchId, fn ($one) => $one->orWhereNull($alias.'.branch_id')));
    }
}
