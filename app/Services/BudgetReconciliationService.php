<?php

namespace App\Services;

use App\Models\BudgetLine;
use App\Models\ChartOfAccount;
use App\Models\Payment;
use App\Models\Payroll;
use App\Services\Accounting\FeeAccrual;
use App\Services\Accounting\FinancialStatements;
use App\Support\FeeReceipts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Does the budget sheet agree with the ledger, and where it does not, why?
 *
 * The sheet (BudgetActualsService, totalled the way the sheet totals it) and
 * the ledger (posted class 6 and 7 movements, year-end closing left out) are
 * built by different routes from the same money. Rather than turning red at
 * the first difference, every KNOWN cause is named with its amount, and only
 * what is left is "unexplained". That remainder should be zero.
 *
 * Each cause is checked against how THIS app posts (not paxhitestbed's):
 *
 *   expenses, incomes   one entry per record (TransactionAutoMapService,
 *                       reference_type expense / income), only when its
 *                       category has an account mapping;
 *   fee receipts        one entry per allocation (PaymentAllocationObserver):
 *                       fee_payment to class 7, arrears_collected (a recorded
 *                       past year) to 411, credit_applied (student credit
 *                       used) from 419 to class 7; prior_system receipts are
 *                       never posted;
 *   payroll             PayrollAccountingService: 661 gross + deductions owed
 *                       to others, 664 employer charges; the sheet counts the
 *                       paid run's total cost;
 *   depreciation        DepreciationService, reference_type depreciation (68x);
 *                       disposals reference_type asset_disposal;
 *   manual entries      is_system_generated false (journal entries, their
 *                       reversals) and recurring entries;
 *   cash book           a deposit or withdrawal typed on a cash box or bank
 *                       whose reason is a cost or an income (bank charges 631,
 *                       a shortage 658, a surplus 758): reference_type deposit
 *                       / withdrawal, on no line of the sheet;
 *   fee billing         fees on accrual only (FeeAccrual): reference_type
 *                       fee_billing, Dr 411 / Cr class 7 when the fee is
 *                       billed; its receipts and credit used then credit 411;
 *   closing             journal_type closing: excluded from the ledger figure;
 *   closed months       a record dated in a closed month is filed on another
 *                       date ("month closed: filed on" in the description), and
 *                       a reversal of an entry in a closed month falls forward.
 *
 * Nothing is recomputed on the sheet side: its totals come from
 * BudgetActualsService. To attribute a difference to a record, the record's
 * line is resolved the way that service resolves it, and only the records
 * whose sheet and ledger amounts differ are classified.
 */
class BudgetReconciliationService
{
    /** Sheet section => ledger class, and the sign that makes the ledger figure positive. */
    public const SECTIONS = [
        BudgetLine::SECTION_EXPENDITURE => ['class' => 6, 'normal' => 'debit'],
        BudgetLine::SECTION_INCOME => ['class' => 7, 'normal' => 'credit'],
    ];

    /** Journal reference types posted for one source record each. */
    private const FACT_TYPES = ['expense', 'income', 'fee_payment', 'arrears_collected', 'credit_applied'];

    /** Fee allocations are posted under one of these, keyed by allocation id. */
    private const ALLOCATION_TYPES = ['fee_payment', 'arrears_collected', 'credit_applied'];

    /** Entries a person made, or that repeat one a person set up. */
    private const MANUAL_TYPES = ['recurring_entry', 'journal_entry_reversal'];

    /** Text TransactionAutoMapService adds when it files a record on another date. */
    private const FILED_MARKER_EN = 'month closed: filed on';

    /** Order the explained differences are listed in. */
    public const CAUSES = [
        'unposted', 'prior_system', 'arrears_collected', 'student_credit_used', 'fees_billed', 'payroll',
        'manual', 'cash_book', 'depreciation', 'asset_disposal', 'filed_other_date', 'posted_outside_class', 'posted_not_on_sheet',
    ];

    private ?Collection $accounts = null;

    public function __construct(
        private BudgetActualsService $actuals,
        private FinancialStatements $statements,
    ) {}

    /**
     * @return array{from: string, to: string, sections: array<string, array<string, mixed>>, unallocated: array<string, float>, agrees: bool}
     */
    public function reconcile(string $from, string $to): array
    {
        $sheetLines = BudgetLine::sheet();
        $actual = $this->actuals->forPeriod($from, $to);

        $lineSection = $sheetLines->where('is_header', false)->pluck('section', 'id')->all();
        $facts = $this->sheetFacts($from, $to, $lineSection);
        $ledger = $this->ledgerLines($from, $to);
        $payrollSheet = $this->payrollOnSheet($from, $to, $lineSection);

        $sections = [];
        foreach (self::SECTIONS as $section => $meta) {
            $sections[$section] = $this->section($section, $meta['class'], $sheetLines, $actual['lines'], $facts, $ledger, $payrollSheet);
        }

        return [
            'from' => $from,
            'to' => $to,
            'sections' => $sections,
            'unallocated' => $actual['unallocated'],
            'agrees' => collect($sections)->every(fn ($s) => abs($s['unexplained']) < 0.01),
        ];
    }

    /**
     * One section of the sheet against one ledger class.
     *
     * @return array<string, mixed>
     */
    private function section(string $section, int $class, Collection $sheetLines, array $actualLines, array $facts, array $ledger, array $payrollSheet): array
    {
        $sheetTotal = round(BudgetLine::sectionTotal($sheetLines, $actualLines, $section), 2);

        // Ledger, split by where each line came from.
        $byFact = [];
        $bySource = [];
        foreach ($ledger['rows'] as $r) {
            if ($r->class !== $class) {
                continue;
            }
            $amount = $class === 6 ? $r->net : -$r->net;
            $source = $r->source;
            $bySource[$source] = round(($bySource[$source] ?? 0) + $amount, 2);
            if ($r->fact) {
                $byFact[$r->fact] = round(($byFact[$r->fact] ?? 0) + $amount, 2);
            }
        }
        $ledgerTotal = round(array_sum($bySource), 2);

        // Records on this section of the sheet.
        $onSheet = [];
        foreach ($facts as $key => $fact) {
            if ($fact['section'] === $section && $fact['on_sheet']) {
                $onSheet[$key] = $fact['amount'];
            }
        }

        $causes = array_fill_keys(self::CAUSES, ['amount' => 0.0, 'count' => 0]);
        $mismatches = [];

        foreach (array_unique(array_merge(array_keys($onSheet), array_keys($byFact))) as $key) {
            $sheet = $onSheet[$key] ?? 0.0;
            $posted = $byFact[$key] ?? 0.0;
            $diff = round($sheet - $posted, 2);
            if (abs($diff) < 0.005) {
                continue;
            }
            $cause = $this->causeFor($key, $facts[$key] ?? null, $sheet, $posted);
            if ($cause === null) {
                $mismatches[] = ['key' => $key, 'sheet' => $sheet, 'ledger' => $posted, 'difference' => $diff, 'label' => $facts[$key]['label'] ?? $key];

                continue;
            }
            $causes[$cause]['amount'] = round($causes[$cause]['amount'] + $diff, 2);
            $causes[$cause]['count']++;
        }

        // Payroll: the sheet's full cost against what was posted for payroll.
        $sheetPayroll = $payrollSheet[$section] ?? 0.0;
        $ledgerPayroll = $bySource['payroll'] ?? 0.0;
        if (abs($sheetPayroll - $ledgerPayroll) >= 0.005) {
            $causes['payroll'] = ['amount' => round($sheetPayroll - $ledgerPayroll, 2), 'count' => $payrollSheet['runs'] ?? 0];
        }

        // In the ledger only.
        foreach (['manual', 'cash_book', 'depreciation', 'asset_disposal'] as $cause) {
            if (abs($bySource[$cause] ?? 0) >= 0.005) {
                $causes[$cause] = ['amount' => round(-$bySource[$cause], 2), 'count' => $ledger['counts'][$class][$cause] ?? 0];
            }
        }

        // Fees on accrual: billing is income in the ledger when the fee is
        // billed; the sheet counts it when it is paid, and its receipts (on
        // the sheet) settle 411. Together: the fees billed not yet collected.
        if (abs($bySource['fee_billing'] ?? 0) >= 0.005) {
            $causes['fees_billed']['amount'] = round($causes['fees_billed']['amount'] - $bySource['fee_billing'], 2);
            $causes['fees_billed']['count'] += $ledger['counts'][$class]['fee_billing'] ?? 0;
        }

        // Receipts from before the switch are never posted. Named on the
        // income side whenever there are any, with what they come to, even
        // when the sheet leaves them out too and they make no difference.
        $prior = collect($facts)->filter(fn ($f) => $f['method'] === 'prior_system');
        if ($section === BudgetLine::SECTION_INCOME && $prior->isNotEmpty()) {
            $causes['prior_system']['count'] = max($causes['prior_system']['count'], $prior->count());
            $causes['prior_system']['records'] = round($prior->sum('amount'), 2);
        }

        $explained = [];
        foreach ($causes as $cause => $c) {
            if (abs($c['amount']) >= 0.005 || ($cause === 'prior_system' && $c['count'] > 0)) {
                $explained[] = [
                    'cause' => $cause,
                    'label' => $this->label($cause, $section),
                    'count' => $c['count'],
                    'amount' => $c['amount'],
                    'records' => $c['records'] ?? null,
                    'note' => $cause === 'prior_system' ? $this->priorSystemNote() : null,
                ];
            }
        }

        $difference = round($sheetTotal - $ledgerTotal, 2);
        $unexplained = round($difference - array_sum(array_column($explained, 'amount')), 2);

        // What the remainder is made of, so it can be traced.
        $sheetTraced = round(array_sum($onSheet) + $sheetPayroll, 2);
        $breakdown = [];
        if (abs($sheetTotal - $sheetTraced) >= 0.005) {
            $breakdown[] = ['label' => __('On the sheet from sources this check does not trace'), 'amount' => round($sheetTotal - $sheetTraced, 2)];
        }
        foreach ($bySource as $source => $amount) {
            if (str_starts_with($source, 'other:') && abs($amount) >= 0.005) {
                $breakdown[] = ['label' => __('Other ledger postings: :type', ['type' => substr($source, 6)]), 'amount' => round(-$amount, 2)];
            }
        }
        if ($mismatches) {
            $breakdown[] = ['label' => __('Records whose sheet and ledger amounts differ'), 'amount' => round(array_sum(array_column($mismatches, 'difference')), 2)];
        }

        return [
            'section' => $section,
            'class' => $class,
            'sheet' => $sheetTotal,
            'ledger' => $ledgerTotal,
            'difference' => $difference,
            'explained' => $explained,
            'unexplained' => $unexplained,
            'breakdown' => $breakdown,
            'mismatches' => array_slice($mismatches, 0, 50),
            'closing_excluded' => round($class === 6 ? ($ledger['closing'][6] ?? 0) : -($ledger['closing'][7] ?? 0), 2),
        ];
    }

    /** Why a record's sheet and ledger amounts differ, or null when no known rule explains it. */
    private function causeFor(string $key, ?array $fact, float $sheet, float $posted): ?string
    {
        $method = $fact['method'] ?? null;

        if ($method === 'prior_system') {
            return 'prior_system';
        }
        if ($method === 'student_credit' || $this->postedAs($key) === 'credit_applied') {
            return 'student_credit_used';
        }
        if ($this->postedAs($key) === 'arrears_collected' && $sheet > 0) {
            return 'arrears_collected';
        }
        if ($sheet > 0 && $this->settlesReceivable($key)) {
            return 'fees_billed';
        }
        if ($sheet > 0 && ! $this->hasActivePosting($key)) {
            return 'unposted';
        }
        if ($this->filedOnAnotherDate($key)) {
            return 'filed_other_date';
        }
        if ($sheet > 0 && abs($posted) < 0.005) {
            return 'posted_outside_class';
        }
        if (abs($sheet) < 0.005 && abs($posted) >= 0.005) {
            return 'posted_not_on_sheet';
        }

        return null;
    }

    /**
     * Every record that reaches the sheet's income or expenditure, with the
     * line it lands on, resolved as BudgetActualsService resolves it.
     *
     * @param  array<int, string>  $lineSection  sheet line id => section
     * @return array<string, array{type: string, amount: float, section: ?string, on_sheet: bool, method: ?string, label: string}>
     */
    private function sheetFacts(string $from, string $to, array $lineSection): array
    {
        $facts = [];
        $place = function (string $key, string $type, float $amount, $lineId, ?string $method, string $label) use (&$facts, $lineSection) {
            $section = $lineId !== null ? ($lineSection[(int) $lineId] ?? null) : null;
            if (isset($facts[$key])) {
                // A category mapped twice is counted twice by the sheet; so here.
                $facts[$key]['amount'] = round($facts[$key]['amount'] + $amount, 2);

                return;
            }
            $facts[$key] = ['type' => $type, 'amount' => round($amount, 2), 'section' => $section, 'on_sheet' => $section !== null, 'method' => $method, 'label' => $label];
        };

        $expenses = DB::table('expenses as e')
            ->leftJoin('default_account_mappings as m', fn ($j) => $j->on('m.category_id', '=', 'e.category_id')->where('m.mapping_type', '=', 'expense'))
            ->where('e.status', true)->where('e.approval_status', '!=', 'rejected')
            ->whereDate('e.date', '>=', $from)->whereDate('e.date', '<=', $to)
            ->selectRaw('e.id, e.title, e.amount, COALESCE(e.budget_line_id, m.budget_line_id) as line_id')
            ->get();
        foreach ($expenses as $e) {
            $place('expense:'.$e->id, 'expense', (float) $e->amount, $e->line_id, null, __('Expense').' '.$e->title);
        }

        $incomes = DB::table('incomes as i')
            ->leftJoin('default_account_mappings as m', fn ($j) => $j->on('m.category_id', '=', 'i.category_id')->where('m.mapping_type', '=', 'income'))
            ->where('i.status', true)
            ->whereDate('i.date', '>=', $from)->whereDate('i.date', '<=', $to)
            ->selectRaw('i.id, i.title, i.amount, COALESCE(i.budget_line_id, m.budget_line_id) as line_id')
            ->get();
        foreach ($incomes as $i) {
            $place('income:'.$i->id, 'income', (float) $i->amount, $i->line_id, null, __('Income').' '.$i->title);
        }

        // Fee allocations: every verified receipt in the period. Those paid in
        // a way the sheet does not count as cash (Payment::NON_CASH_METHODS)
        // are kept, off the sheet, so their postings can still be named.
        $levelLines = BudgetLine::query()->active()->postable()->whereNotNull('school_level')->pluck('id', 'school_level');
        $allocations = DB::table('payment_allocations as pa')
            ->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->join('student_fees as sf', 'sf.id', '=', 'pa.student_fee_id')
            ->join('fee_categories as fc', 'fc.id', '=', 'sf.fee_category_id')
            ->leftJoin('default_account_mappings as m', fn ($j) => $j->on('m.category_id', '=', 'sf.fee_category_id')->where('m.mapping_type', '=', 'fee_payment'))
            ->leftJoin('student_enrollments as se', 'se.id', '=', 'sf.student_enrollment_id')
            ->leftJoin('class_sections as cs', 'cs.id', '=', 'se.class_section_id')
            ->leftJoin('forms as f', 'f.id', '=', 'cs.form_id')
            ->joinSub(FeeReceipts::moved($from, $to, cashOnly: false), 'moved', 'moved.id', '=', 'p.id')
            ->selectRaw('pa.id, pa.amount * moved.sign as amount, p.payment_method, p.receipt_number, m.budget_line_id as mapped_line, fc.is_tuition, f.level')
            ->get();
        foreach ($allocations as $a) {
            $cash = ! in_array($a->payment_method, Payment::NON_CASH_METHODS, true);
            $lineId = null;
            if ($cash) {
                if ($a->is_tuition && $a->level && isset($levelLines[$a->level])) {
                    $lineId = (int) $levelLines[$a->level];
                } elseif ($a->mapped_line) {
                    $lineId = (int) $a->mapped_line;
                }
            }
            $place('alloc:'.$a->id, 'allocation', (float) $a->amount, $lineId, $a->payment_method, __('Receipt').' '.$a->receipt_number);
        }

        return $facts;
    }

    /**
     * Paid payroll at full cost, on the sheet section its payroll line is in
     * (as BudgetActualsService places it).
     *
     * @return array<string, float|int>
     */
    private function payrollOnSheet(string $from, string $to, array $lineSection): array
    {
        $runs = DB::table('payrolls as p')
            ->where('p.status', Payroll::STATUS_PAID)->whereNotNull('p.pay_date')
            ->whereDate('p.pay_date', '>=', $from)->whereDate('p.pay_date', '<=', $to)
            ->selectRaw('COUNT(*) as runs, SUM(CASE WHEN p.total_cost > 0 THEN p.total_cost ELSE p.gross_salary END) as total')
            ->first();

        $line = BudgetLine::query()->active()->postable()->where('is_payroll', true)->value('id');
        $section = $line ? ($lineSection[(int) $line] ?? null) : null;

        $out = ['runs' => (int) ($runs->runs ?? 0)];
        if ($section) {
            $out[$section] = round((float) ($runs->total ?? 0), 2);
        }

        return $out;
    }

    /**
     * Posted class 6 and 7 movements in the period, per entry and account,
     * each tagged with its source; plus what the closing entries moved.
     *
     * @return array{rows: array<int, object>, counts: array<int, array<string, int>>, closing: array<int, float>, from: string, to: string}
     */
    private function ledgerLines(string $from, string $to): array
    {
        $raw = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->whereDate('e.entry_date', '>=', $from)->whereDate('e.entry_date', '<=', $to)
            ->groupBy('e.id', 'e.journal_type', 'e.reference_type', 'e.reference_id', 'e.is_system_generated', 'l.account_id')
            ->selectRaw('e.id, e.journal_type, e.reference_type, e.reference_id, e.is_system_generated, l.account_id, SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->get();

        $rows = [];
        $counts = [];
        $closing = [];
        $seen = [];
        foreach ($raw as $r) {
            $account = $this->account((int) $r->account_id);
            if (! $account) {
                continue;
            }
            $class = $this->statements->classOf($account);
            if (! in_array($class, [6, 7], true)) {
                continue;
            }
            $net = round((float) $r->debit - (float) $r->credit, 2);
            if ($r->journal_type === 'closing') {
                $closing[$class] = round(($closing[$class] ?? 0) + $net, 2);

                continue;
            }
            [$source, $fact] = $this->sourceOf($r);
            $rows[] = (object) ['class' => $class, 'net' => $net, 'source' => $source, 'fact' => $fact, 'entry' => (int) $r->id];
            if (! isset($seen[$class][$source][$r->id])) {
                $seen[$class][$source][$r->id] = true;
                $counts[$class][$source] = ($counts[$class][$source] ?? 0) + 1;
            }
        }

        return ['rows' => $rows, 'counts' => $counts, 'closing' => $closing, 'from' => $from, 'to' => $to];
    }

    /** @return array{0: string, 1: ?string} source bucket and the record key it belongs to */
    private function sourceOf(object $r): array
    {
        $type = $r->reference_type;

        if (! $r->is_system_generated || in_array($type, self::MANUAL_TYPES, true)) {
            return ['manual', null];
        }
        if (in_array($type, self::FACT_TYPES, true) && $r->reference_id) {
            $key = in_array($type, self::ALLOCATION_TYPES, true) ? 'alloc:'.$r->reference_id : $type.':'.$r->reference_id;

            return ['fact', $key];
        }

        return match ($type) {
            'payroll' => ['payroll', null],
            'depreciation' => ['depreciation', null],
            'asset_disposal' => ['asset_disposal', null],
            'deposit', 'withdrawal' => ['cash_book', null],
            FeeAccrual::REFERENCE_TYPE => ['fee_billing', null],
            default => ['other:'.($type ?: 'system'), null],
        };
    }

    /** How the sheet treats receipts from before the switch, read from the rule the sheet itself follows. */
    private function priorSystemNote(): string
    {
        return in_array('prior_system', Payment::NON_CASH_METHODS, true)
            ? __("Not posted (the year's opening entry carries them) and not counted on the sheet either, which counts only cash received in this system: no difference.")
            : __("On the sheet as cash received, and deliberately not posted: the year's opening entry carries them.");
    }

    private function label(string $cause, string $section): string
    {
        $income = $section === BudgetLine::SECTION_INCOME;

        return match ($cause) {
            'unposted' => $income
                ? __('Receipts on the sheet with no posting: their category has no account mapping')
                : __('Expenses on the sheet with no posting: their category has no account mapping'),
            'prior_system' => __('Receipts paid before the switch (prior system): deliberately not posted'),
            'arrears_collected' => __('Arrears of a recorded past year collected: on the sheet, credited to 411 in the ledger'),
            'student_credit_used' => __('Student credit used on fees: income in the ledger when used, not cash on the sheet'),
            'fees_billed' => __('Fees billed not yet collected: income in the ledger when billed (fees on accrual), on the sheet only when paid'),
            'payroll' => __('Payroll: full cost on the sheet against 66x in the ledger'),
            'manual' => __('Manual and recurring journal entries: in the ledger only'),
            'cash_book' => __('Bank charges, shortages and surpluses recorded as a deposit or withdrawal: in the ledger only'),
            'depreciation' => __('Depreciation (68x): in the ledger only'),
            'asset_disposal' => __('Asset disposals: in the ledger only'),
            'filed_other_date' => __('Dated in a closed month but filed on another date'),
            'posted_outside_class' => $income
                ? __('On the sheet, but posted outside class 7')
                : __('On the sheet, but posted outside class 6 (for example capitalised)'),
            'posted_not_on_sheet' => __('Posted, but on no line of this part of the sheet (inactive, rejected, or category without a budget line)'),
            default => $cause,
        };
    }

    // ------------------------------------------------------------ lookups

    /** @var array<string, array<int, object>> entries per record key, any date */
    private array $entriesCache = [];

    /** @return array<int, object> every posted entry of a record, any date */
    private function entriesOf(string $key): array
    {
        if (isset($this->entriesCache[$key])) {
            return $this->entriesCache[$key];
        }
        [$prefix, $id] = explode(':', $key, 2);
        $types = $prefix === 'alloc' ? self::ALLOCATION_TYPES : [$prefix];

        return $this->entriesCache[$key] = DB::table('journal_entries')
            ->whereIn('reference_type', $types)->where('reference_id', (int) $id)
            ->where('is_posted', true)->whereNull('deleted_at')
            ->get(['id', 'reference_type', 'entry_date', 'description', 'reversed_entry_id'])
            ->all();
    }

    private function postedAs(string $key): ?string
    {
        if (! str_starts_with($key, 'alloc:')) {
            return null;
        }
        $types = array_unique(array_column($this->entriesOf($key), 'reference_type'));

        return count($types) === 1 ? $types[0] : null;
    }

    private function hasActivePosting(string $key): bool
    {
        [$prefix, $id] = explode(':', $key, 2);

        return DB::table('transaction_mappings')
            ->whereIn('transaction_type', $prefix === 'alloc' ? self::ALLOCATION_TYPES : [$prefix])
            ->where('transaction_id', (int) $id)->where('status', 'active')
            ->exists();
    }

    /** A receipt on a billed fee (fees on accrual): its live posting credits the receivable, not income. */
    private function settlesReceivable(string $key): bool
    {
        if (! str_starts_with($key, 'alloc:') || ! ($receivable = FeeAccrual::receivableAccountId())) {
            return false;
        }

        return DB::table('transaction_mappings')
            ->where('transaction_type', 'fee_payment')->where('transaction_id', (int) substr($key, 6))
            ->where('status', 'active')->where('credit_account_id', $receivable)
            ->exists();
    }

    /** Filed on a date other than the record's own: moved out of a closed month, or a reversal that fell forward. */
    private function filedOnAnotherDate(string $key): bool
    {
        $entries = collect($this->entriesOf($key))->keyBy('id');
        $markers = $this->filedMarkers();

        foreach ($entries as $entry) {
            foreach ($markers as $marker) {
                if ($marker !== '' && str_contains((string) $entry->description, $marker)) {
                    return true;
                }
            }
            if ($entry->reversed_entry_id && ($original = $entries->get($entry->reversed_entry_id))
                && substr((string) $original->entry_date, 0, 7) !== substr((string) $entry->entry_date, 0, 7)) {
                return true;
            }
        }

        return false;
    }

    /** The "filed on" marker in English and in French (descriptions are written in the user's language). */
    private function filedMarkers(): array
    {
        $fr = trans('(month closed: filed on :date)', [], 'fr');
        $fr = trim(str_replace([':date', '(', ')'], '', $fr));

        return array_values(array_unique(array_filter([self::FILED_MARKER_EN, $fr])));
    }

    private function account(int $id): ?ChartOfAccount
    {
        $this->accounts ??= ChartOfAccount::withTrashed()->get()->keyBy('id');

        return $this->accounts->get($id);
    }
}
