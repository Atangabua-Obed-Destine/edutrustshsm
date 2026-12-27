<?php

namespace App\Services\Accounting;

use App\Support\WindowsInstaller;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Integrity checks on the general ledger: does every record that moved money
 * have exactly one live posting that matches it, and is every entry sound?
 *
 * Ported in behaviour from paxhitestbed's LedgerHealth (2026-11-23). It reads
 * the tables directly, so it finds what the application code would not:
 * rows deleted under an observer's feet, entries filed in the wrong year,
 * header totals that disagree with their lines. It changes nothing.
 *
 * Reversals are told apart by reversed_entry_id. They deliberately keep the
 * original's reference_type, which TaxRemittanceService relies on to net an
 * un-paid payroll to zero.
 */
class LedgerHealth
{
    /** How many example rows each check returns. */
    private const SAMPLE = 20;

    /**
     * Every check, worst first.
     *
     * @return array<int, array{key: string, label: string, severity: string, count: int, advice: string, rows: Collection}>
     */
    public function checks(): array
    {
        return [
            $this->check('trial_balance', __('Posted debits equal posted credits'), 'stop', $this->trialBalance(),
                __('The ledger as a whole is out of balance. An entry was changed outside the application; restore it from a backup or correct it with a balancing entry.')),
            $this->check('unbalanced', __('Every posted entry balances'), 'stop', $this->unbalancedEntries(),
                __('Open each entry and compare its lines. An entry that does not balance cannot be posted through the application, so these were changed directly in the database.')),
            $this->check('empty', __('No posted entry is empty'), 'stop', $this->emptyEntries(),
                __('A posted entry with no lines records nothing. Find the record it came from and post it again.')),
            $this->check('source_missing', __('Every live posting still has its record'), 'stop', $this->sourceMissing(),
                __('The receipt, expense or payslip behind these postings no longer exists, but its money is still in the ledger. Reverse the entry with a manual journal entry.')),
            $this->check('orphan_mapping', __('Every live posting has a posted entry'), 'stop', $this->orphanMappings(),
                __('The link says the record is posted, but its journal entry is missing or not posted. Post the record again from Account mappings.')),
            $this->check('amount_drift', __('Postings match their records\' amounts'), 'warn', $this->amountDrift(),
                __('The record was changed after it was posted and the ledger did not follow, usually because its new category has no account mapping. Map the category, then edit and save the record again.')),
            $this->check('date_drift', __('Postings carry their records\' dates'), 'warn', $this->dateDrift(),
                __('The record\'s date changed after posting. The money sits in the wrong month on the statements.')),
            $this->check('header_drift', __('Entry totals agree with their lines'), 'warn', $this->headerDrift(),
                __('The total shown on the entry is not the sum of its lines. Reports read the lines, so the figures are right, but the entry list shows the wrong total.')),
            $this->check('wrong_year', __('Entries are filed in the fiscal year of their date'), 'warn', $this->wrongYear(),
                __('Run php artisan accounting:refile to file them in the right year and period. It shows what it would change first.')),
            $this->check('no_fiscal_year', __('Every posted entry falls inside a fiscal year'), 'warn', $this->noFiscalYear(),
                __('Create the fiscal year these dates belong to, then run php artisan accounting:refile.')),
            $this->check('wrong_period', __('Entries are filed in the period of their date'), 'warn', $this->wrongPeriod(),
                __('Run php artisan accounting:refile to file them in the right year and period. It shows what it would change first.')),
            $this->check('heading_money', __('No money sits on heading or inactive accounts'), 'warn', $this->headingMoney(),
                __('Headings only total their detail accounts. Move the balance to a detail account with a journal entry.')),
            $this->check('mapping_sense', __('Every account mapping points at the right kind of account'), 'warn', $this->mappingsOutsideTheRule(),
                __('Fees credit class 7 (or 4); income credits class 7, 1 or 4 but not suppliers (40); expenses debit class 6, 2, 3 or 4. Choose the right account on Account mappings. What was already posted stays where it went: move it with a journal entry.')),
            $this->check('assets_below_zero', __('No fixed-asset account is below zero'), 'warn', $this->assetsBelowZero(),
                __('More was taken out of the account than was ever put in: an asset disposed of that was never entered, or whose entry was taken back afterwards. Open the asset register and the account ledger; post the missing entry with a journal entry.')),
            $this->check('reversal_orphans', __('Every reversal points at a real entry'), 'warn', $this->reversalOrphans(),
                __('A reversal whose original is gone, or an entry marked reversed with no reversal, cannot be traced. Check it against the record it came from.')),
            $this->check('book_vs_ledger', __('Each cash and bank book agrees with its ledger account'), 'warn', $this->bookVsLedger(),
                __('Since the cash book was linked to its ledger account, the two have moved differently. Usual causes: an opening balance or a deposit/withdrawal typed on the cash book only, or money posted to the ledger account without naming the cash book. Count the money first. A receipt, expense or salary that names no cash box or bank is linked from Unlinked Transactions, never typed again. For what is left: if the ledger is wrong, post the difference with a journal entry; if the book is wrong, record it there as a deposit or withdrawal “Already in the ledger: correct this book only”.')),
            $this->check('payables_unposted', __('Every supplier bill and payment has its posted entry'), 'stop', $this->payablesUnposted(),
                __('An approved bill or a payment has no posted entry for its amount. It was changed outside the application; void it and enter it again.')),
            $this->check('payables_vs_401', __('Supplier bills agree with the suppliers account'), 'warn', $this->payablesDrift(),
                __('The suppliers account in the ledger differs from what approved bills say is owed. Open Supplier aging: the difference is an entry posted to that account by hand or by another module.')),
            $this->check('fees_without_receipts', __('Every fee marked paid is backed by its receipts'), 'warn', $this->feesWithoutReceipts(),
                __('A fee shows a paid amount its verified receipts do not add up to, so the difference never reached the cash books or the ledger. It was changed outside the application, or imported. Check each against the cash book and the receipt books; record the missing receipt, or correct the fee from its page.')),
            // Only once fees are on accrual: before that, fees never reach 411.
            ...(FeeAccrual::enabled() ? [
                $this->check('receivable_tieout', __('What pupils owe on billed fees agrees with the pupils account (411)'), 'warn', $this->receivableTieout(),
                    __('Run php artisan fees:accrual --status to see what is out of line, then php artisan fees:accrual --enable to bring every billing and receipt into line. This check covers what fee billing, receipts and credit used post to 411; the opening entry and arrears of recorded past years are left out, because the opening entry is typed by hand.')),
            ] : []),
            $this->check('unposted_sources', __('Every receipt and expense has reached the ledger'), 'info', $this->unpostedSources(),
                __('These were saved before an account mapping existed for them. Map their categories, then use Post to Ledger on the Unmapped screen.')),
        ];
    }

    /** @return array{key: string, label: string, severity: string, count: int, advice: string, rows: Collection} */
    private function check(string $key, string $label, string $severity, Collection $rows, string $advice): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'severity' => $severity,
            'count' => $rows->count(),
            'advice' => WindowsInstaller::say($advice),
            'rows' => $rows->take(self::SAMPLE)->values(),
        ];
    }

    private function posted(): Builder
    {
        return DB::table('journal_entries as e')->where('e.is_posted', true)->whereNull('e.deleted_at');
    }

    private function trialBalance(): Collection
    {
        $t = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->selectRaw('COALESCE(SUM(l.debit), 0) as d, COALESCE(SUM(l.credit), 0) as c')
            ->first();

        return abs((float) $t->d - (float) $t->c) > 0.01
            ? collect([(object) ['detail' => __('Debits :d, credits :c', ['d' => number_format((float) $t->d, 2), 'c' => number_format((float) $t->c, 2)])]])
            : collect();
    }

    private function unbalancedEntries(): Collection
    {
        return $this->posted()
            ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->groupBy('e.id', 'e.entry_number', 'e.entry_date')
            ->havingRaw('ABS(SUM(l.debit) - SUM(l.credit)) > 0.01')
            ->selectRaw('e.id, e.entry_number, e.entry_date, SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->orderBy('e.id')
            ->get()
            ->map(fn ($r) => $this->row($r, __('Debits :d, credits :c', ['d' => number_format((float) $r->debit, 2), 'c' => number_format((float) $r->credit, 2)])));
    }

    private function emptyEntries(): Collection
    {
        return $this->posted()
            ->whereNotExists(fn ($q) => $q->from('journal_entry_lines as l')->whereColumn('l.journal_entry_id', 'e.id'))
            ->select('e.id', 'e.entry_number', 'e.entry_date')
            ->orderBy('e.id')
            ->get()
            ->map(fn ($r) => $this->row($r, __('No lines')));
    }

    private function headerDrift(): Collection
    {
        return $this->posted()
            ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->groupBy('e.id', 'e.entry_number', 'e.entry_date', 'e.total_debit', 'e.total_credit')
            ->havingRaw('ABS(e.total_debit - SUM(l.debit)) > 0.01 OR ABS(e.total_credit - SUM(l.credit)) > 0.01')
            ->selectRaw('e.id, e.entry_number, e.entry_date, e.total_debit, SUM(l.debit) as lines_debit')
            ->orderBy('e.id')
            ->get()
            ->map(fn ($r) => $this->row($r, __('Entry says :h, lines add up to :l', ['h' => number_format((float) $r->total_debit, 2), 'l' => number_format((float) $r->lines_debit, 2)])));
    }

    /**
     * Entries whose fiscal year is not the one containing their date. An
     * entry with no year is only wrong when a year does cover its date.
     */
    private function wrongYear(): Collection
    {
        return DB::table('journal_entries as e')
            ->whereNull('e.deleted_at')
            ->leftJoin('fiscal_years as fy', function ($j) {
                $j->whereColumn('fy.start_date', '<=', 'e.entry_date')->whereColumn('fy.end_date', '>=', 'e.entry_date');
                $this->sameBranch($j, 'fy');
            })
            ->whereNotNull('fy.id')
            ->where(fn ($x) => $x->whereNull('e.fiscal_year_id')->orWhereColumn('e.fiscal_year_id', '!=', 'fy.id'))
            ->select('e.id', 'e.entry_number', 'e.entry_date', 'e.fiscal_year_id', 'fy.name as should_be')
            ->orderBy('e.id')
            ->get()
            ->map(fn ($r) => $this->row($r, __('Should be in :year', ['year' => $r->should_be])));
    }

    /**
     * Posted entries dated where no fiscal year exists. No closed-year guard
     * can protect them and no year-end closing will ever pick them up.
     * Only meaningful once the school has set up fiscal years at all.
     */
    private function noFiscalYear(): Collection
    {
        if (! DB::table('fiscal_years')->exists()) {
            return collect();
        }

        return $this->posted()
            ->whereNotExists(function ($q) {
                $q->from('fiscal_years as fy')
                    ->whereColumn('fy.start_date', '<=', 'e.entry_date')
                    ->whereColumn('fy.end_date', '>=', 'e.entry_date');
                $this->sameBranch($q, 'fy');
            })
            ->select('e.id', 'e.entry_number', 'e.entry_date')
            ->orderBy('e.id')
            ->get()
            ->map(fn ($r) => $this->row($r, __('No fiscal year covers this date')));
    }

    /** Same branch as the entry, or either side without one (one-branch schools). */
    private function sameBranch($q, string $alias): void
    {
        $q->where(fn ($b) => $b->whereNull("{$alias}.branch_id")->orWhereNull('e.branch_id')->orWhereColumn("{$alias}.branch_id", 'e.branch_id'));
    }

    /** Closing entries carry no period on purpose and are left out. */
    private function wrongPeriod(): Collection
    {
        return DB::table('journal_entries as e')
            ->whereNull('e.deleted_at')
            ->where('e.journal_type', '!=', 'closing')
            ->leftJoin('accounting_periods as p', function ($j) {
                $j->whereColumn('p.start_date', '<=', 'e.entry_date')->whereColumn('p.end_date', '>=', 'e.entry_date');
                $this->sameBranch($j, 'p');
            })
            ->where(function ($q) {
                $q->where(fn ($w) => $w->whereNotNull('p.id')->where(fn ($x) => $x->whereNull('e.accounting_period_id')->orWhereColumn('e.accounting_period_id', '!=', 'p.id')))
                    ->orWhere(fn ($w) => $w->whereNull('p.id')->whereNotNull('e.accounting_period_id'));
            })
            ->select('e.id', 'e.entry_number', 'e.entry_date', 'p.name as should_be')
            ->orderBy('e.id')
            ->get()
            ->map(fn ($r) => $this->row($r, __('Should be in :period', ['period' => $r->should_be ?? __('no period')])));
    }

    /**
     * The tables behind each posting type: [table, amount column, date expression or null].
     *
     * @return array<string, array{0: string, 1: string, 2: ?string}>
     */
    private function sources(): array
    {
        return [
            'income' => ['incomes', 'amount', 'date'],
            'expense' => ['expenses', 'amount', 'date'],
            'fee_payment' => ['payment_allocations', 'amount', 'payment'],
            'credit_applied' => ['payment_allocations', 'amount', 'payment'],
            'arrears_collected' => ['payment_allocations', 'amount', 'payment'],
            'student_credit' => ['student_credits', 'amount', 'payment'],
            // The payroll entry also carries deductions owed to others and
            // loan repayments, on both sides, so its total is cost + those.
            'payroll' => ['payrolls', '(s.total_cost + COALESCE((SELECT SUM(d.amount) FROM payroll_details d WHERE d.payroll_id = s.id AND d.status = 0 AND (d.liability_account_id IS NOT NULL OR d.staff_loan_id IS NOT NULL)), 0))', null],
            'transfer' => ['payment_account_transfers', 'amount', 'transfer_date'],
            'deposit' => ['payment_account_transactions', 'amount', 'transaction_date'],
            'withdrawal' => ['payment_account_transactions', 'amount', 'transaction_date'],
            'staff_loan' => ['staff_loans', 'amount', 'given_on'],
            'credit_refund' => ['student_credit_refunds', 'amount', null],
        ];
    }

    private function liveMappings(string $type): Builder
    {
        return DB::table('transaction_mappings as m')
            ->where('m.transaction_type', $type)
            ->where('m.status', 'active');
    }

    private function sourceMissing(): Collection
    {
        $rows = collect();
        foreach ($this->sources() as $type => [$table]) {
            $this->liveMappings($type)
                ->leftJoin("{$table} as s", 's.id', '=', 'm.transaction_id')
                ->whereNull('s.id')
                ->leftJoin('journal_entries as e', 'e.id', '=', 'm.journal_entry_id')
                ->select('e.id', 'e.entry_number', 'e.entry_date', 'm.transaction_id', 'm.amount')
                ->get()
                ->each(fn ($r) => $rows->push($this->row($r, __(':type #:id is gone; :amount still posted', [
                    'type' => $type, 'id' => $r->transaction_id, 'amount' => number_format((float) $r->amount, 2),
                ]))));
        }

        return $rows;
    }

    private function orphanMappings(): Collection
    {
        return DB::table('transaction_mappings as m')
            ->where('m.status', 'active')
            ->leftJoin('journal_entries as e', 'e.id', '=', 'm.journal_entry_id')
            ->where(fn ($q) => $q->whereNull('e.id')->orWhereNotNull('e.deleted_at')->orWhere('e.is_posted', false))
            ->select('e.id', 'e.entry_number', 'e.entry_date', 'm.transaction_type', 'm.transaction_id')
            ->orderBy('m.id')
            ->get()
            ->map(fn ($r) => $this->row($r, __(':type #:id', ['type' => $r->transaction_type, 'id' => $r->transaction_id])));
    }

    /**
     * A live posting whose amount differs from its record, or whose entry
     * total differs from the posting.
     */
    private function amountDrift(): Collection
    {
        $rows = collect();
        foreach ($this->sources() as $type => [$table, $amountColumn]) {
            $amount = str_starts_with($amountColumn, '(') ? $amountColumn : "s.{$amountColumn}";
            $this->liveMappings($type)
                ->join("{$table} as s", 's.id', '=', 'm.transaction_id')
                ->join('journal_entries as e', 'e.id', '=', 'm.journal_entry_id')
                ->where(fn ($q) => $q->whereRaw("ABS(m.amount - {$amount}) > 0.01")
                    ->orWhereRaw('ABS(e.total_debit - m.amount) > 0.01'))
                ->select('e.id', 'e.entry_number', 'e.entry_date', 'm.transaction_id', 'm.amount', DB::raw("{$amount} as source_amount"), 'e.total_debit')
                ->get()
                ->each(fn ($r) => $rows->push($this->row($r, __(':type #:id: record :s, posted :p', [
                    'type' => $type, 'id' => $r->transaction_id,
                    's' => number_format((float) $r->source_amount, 2), 'p' => number_format((float) $r->total_debit, 2),
                ]))));
        }

        return $rows;
    }

    private function dateDrift(): Collection
    {
        $rows = collect();
        foreach ($this->sources() as $type => [$table, , $date]) {
            if (! $date) {
                continue;
            }
            $q = $this->liveMappings($type)
                ->join("{$table} as s", 's.id', '=', 'm.transaction_id')
                ->join('journal_entries as e', 'e.id', '=', 'm.journal_entry_id');

            if ($date === 'payment') {
                $q->join('payments as pay', 'pay.id', '=', 's.payment_id')
                    ->whereNotNull('pay.payment_date')
                    ->whereRaw('DATE(e.entry_date) != DATE(pay.payment_date)')
                    ->addSelect('pay.payment_date as source_date');
            } else {
                $q->whereNotNull("s.{$date}")
                    ->whereRaw("DATE(e.entry_date) != DATE(s.{$date})")
                    ->addSelect("s.{$date} as source_date");
            }

            $q->addSelect('e.id', 'e.entry_number', 'e.entry_date', 'm.transaction_id')
                ->get()
                // A record dated in a month that is closed was filed on the
                // day it was recorded instead (JournalEntry::fileDate): later
                // than its own date, by design.
                ->reject(fn ($r) => substr((string) $r->entry_date, 0, 10) > substr((string) $r->source_date, 0, 10)
                    && \App\Models\JournalEntry::fileDate(substr((string) $r->source_date, 0, 10))[1])
                ->each(fn ($r) => $rows->push($this->row($r, __(':type #:id is dated :date', [
                    'type' => $type, 'id' => $r->transaction_id, 'date' => substr((string) $r->source_date, 0, 10),
                ]))));
        }

        return $rows;
    }

    private function headingMoney(): Collection
    {
        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->where(fn ($q) => $q->where('a.account_category', '!=', 'detail')->orWhere('a.is_active', false)->orWhereNotNull('a.deleted_at'))
            ->groupBy('a.id', 'a.account_code', 'a.account_name')
            ->havingRaw('ABS(SUM(l.debit) - SUM(l.credit)) > 0.01')
            ->selectRaw('a.account_code, a.account_name, SUM(l.debit) - SUM(l.credit) as net')
            ->orderBy('a.account_code')
            ->get()
            ->map(fn ($r) => (object) ['id' => null, 'entry_number' => $r->account_code, 'entry_date' => null,
                'detail' => $r->account_name.': '.number_format((float) $r->net, 2)]);
    }

    /**
     * Fixed-asset accounts below zero: more taken out (a disposal) than was
     * ever put in. An asset disposed of that was never entered, or whose
     * entry was taken back afterwards.
     */
    private function assetsBelowZero(): Collection
    {
        $accounts = DB::table('fixed_asset_categories')->whereNotNull('asset_account_id')->pluck('asset_account_id')->unique();
        if ($accounts->isEmpty()) {
            return collect();
        }

        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->whereIn('a.id', $accounts)
            ->groupBy('a.id', 'a.account_code', 'a.account_name')
            ->havingRaw('SUM(l.debit) - SUM(l.credit) < -0.01')
            ->selectRaw('a.account_code, a.account_name, SUM(l.debit) - SUM(l.credit) as net')
            ->orderBy('a.account_code')
            ->get()
            ->map(fn ($r) => (object) ['id' => null, 'entry_number' => $r->account_code, 'entry_date' => null,
                'detail' => $r->account_name.': '.number_format((float) $r->net, 2)]);
    }

    /** Mappings that book a fee, income or expense to an account of the wrong kind (AccountRules). */
    private function mappingsOutsideTheRule(): Collection
    {
        $rules = app(AccountRules::class);

        return \App\Models\DefaultAccountMapping::where('status', 'active')
            ->whereIn('mapping_type', ['fee_payment', 'income', 'expense'])
            ->with(['debitAccount', 'creditAccount'])->orderBy('mapping_type')->get()
            ->map(fn ($m) => [$m, $rules->bookingRefusal($m->mapping_type, $m->debit_account_id, $m->credit_account_id)])
            ->filter(fn ($pair) => $pair[1] !== null)
            ->map(fn ($pair) => (object) ['id' => null, 'entry_number' => __(ucfirst(str_replace('_', ' ', $pair[0]->mapping_type))), 'entry_date' => null,
                'detail' => $pair[1]])
            ->values();
    }

    /**
     * A reversal must point at an existing entry, and an entry marked reversed
     * must have a reversal. A closing entry undone by reopening the year is
     * marked reversed without one, by design, and is left out.
     */
    private function reversalOrphans(): Collection
    {
        $dangling = DB::table('journal_entries as r')
            ->whereNull('r.deleted_at')
            ->whereNotNull('r.reversed_entry_id')
            ->leftJoin('journal_entries as o', 'o.id', '=', 'r.reversed_entry_id')
            ->whereNull('o.id')
            ->select('r.id', 'r.entry_number', 'r.entry_date')
            ->get()
            ->map(fn ($r) => $this->row($r, __('Reverses an entry that no longer exists')));

        $unmatched = DB::table('journal_entries as o')
            ->whereNull('o.deleted_at')
            ->where('o.is_reversed', true)
            ->where('o.is_posted', true)
            ->where('o.journal_type', '!=', 'closing')
            ->whereNotExists(fn ($q) => $q->from('journal_entries as r')->whereColumn('r.reversed_entry_id', 'o.id')->whereNull('r.deleted_at')->where('r.is_posted', true))
            ->select('o.id', 'o.entry_number', 'o.entry_date')
            ->get()
            ->map(fn ($r) => $this->row($r, __('Marked reversed, but no reversal exists')));

        return $dangling->concat($unmatched);
    }

    /**
     * Each ledger account that payment accounts are linked to, against those
     * books, counting only what was RECORDED since the link. The ledger
     * account may carry years of history from before any book pointed at it
     * (paxhitestbed's point), and comparing balances would flag every school
     * from the first day. Several books may share one account (two tills on
     * 571), so they are compared together, from the earliest link.
     *
     * A receipt, expense or salary posted before the link and tied to the book
     * afterwards (Unlinked > Link Account) makes its cash book line now, while
     * its entry is older. Its entry is counted then, so that both sides hold
     * the same money. The other way round, an entry made since that only takes
     * back one from before the link is left out, as the one it takes back is.
     */
    private function bookVsLedger(): Collection
    {
        $groups = DB::table('payment_accounts')
            ->whereNotNull('chart_of_account_id')
            ->get(['id', 'chart_of_account_id', 'ledger_linked_at'])
            ->groupBy('chart_of_account_id');

        return $groups->map(function ($books, $accountId) {
            $since = $books->pluck('ledger_linked_at')->filter()->min();
            $bookIds = $books->pluck('id')->all();

            $book = (float) DB::table('payment_account_transactions')
                ->whereIn('payment_account_id', $bookIds)
                ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
                ->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'credit' THEN amount ELSE -amount END), 0) as n")
                ->value('n');

            $gl = (float) DB::table('journal_entry_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('e.is_posted', true)->whereNull('e.deleted_at')
                ->where('l.account_id', $accountId)
                ->when($since, fn ($q) => $q->where(fn ($w) => $w
                    ->where(fn ($new) => $new->where('e.created_at', '>=', $since)
                        ->whereNotExists(fn ($o) => $o->from('journal_entries as o')->whereColumn('o.id', 'e.reversed_entry_id')->where('o.created_at', '<', $since)))
                    ->orWhere(fn ($old) => $old->where('e.created_at', '<', $since)
                        ->whereExists(fn ($x) => $this->linkedSince($x, $since, $bookIds)))))
                ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as n')->value('n');

            if (abs($gl - $book) < 0.01) {
                return null;
            }
            $account = DB::table('chart_of_accounts')->where('id', $accountId)->first();

            return (object) ['id' => null, 'entry_number' => $account?->account_code, 'entry_date' => $since,
                'detail' => __(':account: cash book :book, ledger :gl', [
                    'account' => $account?->account_name,
                    'book' => number_format($book, 2),
                    'gl' => number_format($gl, 2),
                ])];
        })->filter()->values();
    }

    /**
     * The entry (e) is the standing one of a record whose cash book line (t)
     * was made since the link. A fee receipt is posted piece by piece: one
     * entry for each fee it paid, and one for what was left over as the
     * pupil's credit.
     *
     * @param  array<int>  $bookIds
     */
    private function linkedSince($query, string $since, array $bookIds): void
    {
        $query->from('transaction_mappings as m')
            ->join('payment_account_transactions as t', fn ($j) => $j->whereIn('t.payment_account_id', $bookIds)->where('t.created_at', '>=', $since))
            ->whereColumn('m.journal_entry_id', 'e.id')
            ->where('m.status', 'active')
            ->where(fn ($own) => $own
                ->where(fn ($same) => $same->where('t.reference_type', '!=', 'fee_payment')
                    ->whereColumn('m.transaction_type', 't.reference_type')->whereColumn('m.transaction_id', 't.reference_id'))
                ->orWhere(fn ($fee) => $fee->where('t.reference_type', 'fee_payment')
                    ->whereIn('m.transaction_type', ['fee_payment', 'arrears_collected'])
                    ->whereIn('m.transaction_id', fn ($a) => $a->from('payment_allocations')->whereColumn('payment_allocations.payment_id', 't.reference_id')->select('payment_allocations.id')))
                ->orWhere(fn ($credit) => $credit->where('t.reference_type', 'fee_payment')
                    ->where('m.transaction_type', 'student_credit')
                    ->whereIn('m.transaction_id', fn ($c) => $c->from('student_credits')->whereColumn('student_credits.payment_id', 't.reference_id')->select('student_credits.id'))));
    }

    /** Same rules as the Unmapped screen, counted rather than listed. */
    private function unpostedSources(): Collection
    {
        $posted = fn (string ...$types) => DB::table('transaction_mappings')
            ->whereIn('transaction_type', $types)->whereIn('status', ['active', 'reversed'])->select('transaction_id');

        $rows = collect();
        foreach (['income' => 'incomes', 'expense' => 'expenses'] as $type => $table) {
            DB::table($table)->whereNotIn('id', $posted($type))->select('id', 'amount', 'date')->orderBy('id')->get()
                ->each(fn ($r) => $rows->push((object) ['id' => null, 'entry_number' => $type.' #'.$r->id,
                    'entry_date' => $r->date, 'detail' => number_format((float) $r->amount, 2)]));
        }

        DB::table('payment_allocations as a')
            ->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->where('p.verification_status', 'verified')
            ->where('p.payment_method', '!=', 'prior_system')
            ->whereNotIn('a.id', $posted('fee_payment', 'credit_applied', 'arrears_collected'))
            ->select('a.id', 'a.amount', 'p.payment_date', 'p.receipt_number')
            ->orderBy('a.id')
            ->get()
            ->each(fn ($r) => $rows->push((object) ['id' => null, 'entry_number' => $r->receipt_number ?: 'allocation #'.$r->id,
                'entry_date' => $r->payment_date, 'detail' => number_format((float) $r->amount, 2)]));

        // An over-payment held for the pupil (Dr cash / Cr 419), and a credit
        // paid back (Dr 419 / Cr cash): the same rule the observers post by.
        DB::table('student_credits as c')
            ->join('payments as p', 'p.id', '=', 'c.payment_id')
            ->whereNotIn('p.payment_method', \App\Models\Payment::NON_CASH_METHODS)
            ->whereNotIn('c.id', $posted('student_credit'))
            ->select('c.id', 'c.amount', 'p.payment_date', 'p.receipt_number')
            ->orderBy('c.id')
            ->get()
            ->each(fn ($r) => $rows->push((object) ['id' => null, 'entry_number' => __('Credit').' #'.$r->id.($r->receipt_number ? ' ('.$r->receipt_number.')' : ''),
                'entry_date' => $r->payment_date, 'detail' => number_format((float) $r->amount, 2)]));

        DB::table('student_credit_refunds')
            ->where('status', \App\Models\StudentCreditRefund::STATUS_PROCESSED)
            ->whereNotIn('id', $posted('credit_refund'))
            ->select('id', 'amount', 'processed_at')
            ->orderBy('id')
            ->get()
            ->each(fn ($r) => $rows->push((object) ['id' => null, 'entry_number' => __('Refund').' #'.$r->id,
                'entry_date' => $r->processed_at, 'detail' => number_format((float) $r->amount, 2)]));

        return $rows;
    }

    /** An approved or voided bill, or a payment, whose entry is missing, unposted or of another amount. */
    private function payablesUnposted(): Collection
    {
        $bad = fn ($q, string $amount) => $q->where(fn ($w) => $w->whereNull('e.id')->orWhere('e.is_posted', false)
            ->orWhereNotNull('e.deleted_at')->orWhereRaw("ABS(e.total_debit - {$amount}) > 0.01"));

        $bills = DB::table('supplier_bills as b')->whereIn('b.status', ['approved', 'void'])
            ->leftJoin('journal_entries as e', 'e.id', '=', 'b.journal_entry_id')
            ->where(fn ($q) => $bad($q, 'b.total'))
            ->select('e.id', 'e.entry_number', 'e.entry_date', 'b.number')->get();
        $payments = DB::table('supplier_payments as p')
            ->leftJoin('journal_entries as e', 'e.id', '=', 'p.journal_entry_id')
            ->where(fn ($q) => $bad($q, 'p.amount'))
            ->select('e.id', 'e.entry_number', 'e.entry_date', 'p.number')->get();

        return $bills->concat($payments)->map(fn ($r) => $this->row($r, __(':number has no matching posted entry', ['number' => $r->number])));
    }

    /**
     * What approved bills say is owed, against the suppliers account. Only
     * once the school uses supplier bills: before that, the account carries
     * whatever was posted to it by hand, and that is not a fault.
     */
    private function payablesDrift(): Collection
    {
        if (! DB::table('supplier_bills')->where('status', '!=', 'draft')->exists()) {
            return collect();
        }
        $aging = app(SupplierPayables::class)->aging();
        if (abs($aging['difference']) < 0.01) {
            return collect();
        }

        return collect([(object) ['id' => null, 'entry_number' => '401', 'entry_date' => $aging['as_of'],
            'detail' => __('Bills :bills, ledger :gl', ['bills' => number_format($aging['totals']['total'], 2), 'gl' => number_format($aging['ledger_balance'], 2)])]]);
    }

    /**
     * Fees whose paid amount their verified receipts do not account for
     * (paxhitestbed's credit audit, "fees paid with no receipt on file").
     * Every way a fee is paid here goes through a receipt's allocations,
     * credit used and receipts from before the switch included, so the two
     * must agree; a gap was written outside the application.
     */
    private function feesWithoutReceipts(): Collection
    {
        $receipts = DB::table('payment_allocations as pa')
            ->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->where('p.verification_status', 'verified')
            ->groupBy('pa.student_fee_id')
            ->selectRaw('pa.student_fee_id, SUM(pa.amount) as n');

        return DB::table('student_fees as f')
            ->leftJoinSub($receipts, 'r', 'r.student_fee_id', '=', 'f.id')
            ->whereRaw('ABS(f.paid_amount - COALESCE(r.n, 0)) > 0.01')
            ->select('f.id', 'f.paid_amount', DB::raw('COALESCE(r.n, 0) as receipts'), 'f.updated_at')
            ->orderBy('f.id')
            ->get()
            ->map(fn ($r) => (object) ['id' => null, 'entry_number' => __('Fee #:id', ['id' => $r->id]), 'entry_date' => $r->updated_at,
                'detail' => __('Marked paid :paid; receipts :receipts', ['paid' => number_format((float) $r->paid_amount, 2), 'receipts' => number_format((float) $r->receipts, 2)])]);
    }

    /**
     * Fees on accrual: the part of 411 written by billing, receipts and credit
     * used, against what the billed fees still ask (FeeAccrual::tieOut).
     */
    private function receivableTieout(): Collection
    {
        $tie = app(FeeAccrual::class)->tieOut();
        if ($tie['agrees']) {
            return collect();
        }
        $code = $tie['account_id'] ? DB::table('chart_of_accounts')->where('id', $tie['account_id'])->value('account_code') : '411';

        return collect([(object) ['id' => null, 'entry_number' => $code, 'entry_date' => null,
            'detail' => __('Billed fees still owe :owed; 411 holds :gl from billing and receipts (difference :diff)', [
                'owed' => number_format($tie['expected'], 2), 'gl' => number_format($tie['ledger'], 2), 'diff' => number_format($tie['difference'], 2),
            ])]]);
    }

    private function row(object $r, string $detail): object
    {
        return (object) [
            'id' => $r->id ?? null,
            'entry_number' => $r->entry_number ?? null,
            'entry_date' => $r->entry_date ?? null,
            'detail' => $detail,
        ];
    }
}
