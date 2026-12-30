<?php

namespace App\Services\EdutrustPay;

use App\Services\Accounting\BooksReady;
use Carbon\Carbon;
use Closure;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Assembles one branch's contract payload for one calendar month.
 *
 * The report is GENERATED from the school's own records, never typed by anyone.
 *
 * WHAT IS IN IT IS DECIDED FROM THE DATA, month by month. A part is sent when
 * the records behind it are there for that month; otherwise it is left out and
 * the reason is given in words, never sent as zero. A school that keeps no
 * books here goes on sending its fees, pupils and staff; the month its first
 * entries are posted, its income, spending and cash go too, with nothing to
 * switch on. part() is the one place that decides: the report, the settings
 * page, the command and `edutrustpay:doctor` all ask it.
 */
class PeriodReportBuilder
{
    /**
     * How the figures are worked out. Raised when a past month would now come
     * out differently for a reason the usual comparison leaves aside (what was
     * owed at a past month end, for one), so that each month already sent is
     * compared in full once more. See RefilingRule.
     *
     * 2: what is owed is what was owed at month end, not today; the parts from
     *    the books.
     * 3: a fee is billed from its first receipt on when it was typed later;
     *    collected is all the money received for fees and kept, and the rate
     *    is the part of the bills that was paid.
     */
    public const RULES = 3;

    /** Days after a month ends during which its figures are still expected to move. */
    public const GRACE_DAYS = 10;

    /** @var array<string, string> part => why it is not in the last report built */
    private array $leftOut = [];

    /**
     * @return array<string, mixed>
     */
    public function build(int $branchId, string $period, int $sequence = 1, ?string $status = null): array
    {
        $settings = app(SettingsResolver::class)->forBranch($branchId);

        if ($settings === null) {
            throw new \RuntimeException(
                "Branch $branchId has no EdutrustPay credentials. Each branch is a separate institution "
                .'with its own reference and key — set them under Settings → EdutrustPay Reporting.'
            );
        }

        return ReportingLanguage::use(function () use ($settings, $branchId, $period, $sequence, $status) {
            $parts = $this->parts($branchId, $period);
            $this->leftOut = array_filter(array_map(fn (array $part) => $part['why'], $parts));

            $builder = PayloadBuilder::for($settings['institution_ref'], $period)
                ->status($status ?? $this->statusFor($branchId, $period))
                ->sequence($sequence)
                ->generatedAt(Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z'))
                ->currency('XAF');

            foreach ($parts as $part) {
                if ($part['add']) {
                    ($part['add'])($builder);
                }
            }

            return $builder->build();
        });
    }

    /** @return array<string, string> part => why it is not in the last report built */
    public function leftOut(): array
    {
        return $this->leftOut;
    }

    /**
     * Every part a school can send, for one month: how to add it, or why it is
     * left out.
     *
     * @return array<string, array{add: ?Closure, why: ?string}>
     */
    public function parts(int $branchId, string $period): array
    {
        $parts = [];

        foreach (ReportParts::ALL as $part) {
            $parts[$part] = $this->part($branchId, $period, $part);
        }

        return $parts;
    }

    /**
     * @return array{add: ?Closure, why: ?string}
     */
    public function part(int $branchId, string $period, string $part): array
    {
        if (! in_array($part, ReportParts::allowed(), true)) {
            return $part === Capability::BUDGET
                ? self::without(__('The budget goes on its own, as a budget sheet: every line, with what has been spent.'))
                : self::without(__('Switched off in this system’s configuration (config/edutrustpay.php).'));
        }

        $month = Carbon::createFromFormat('!Y-m', $period);
        $end = $month->copy()->endOfMonth()->toDateString();
        $named = ['month' => $month->translatedFormat('F Y')];
        $books = new LedgerSummaryService($branchId, $period);
        $people = new PeopleSummaryService($branchId, $period);

        return match ($part) {
            Capability::LEDGER => ($why = $this->noBooks($books, $named)) !== null ? self::without($why)
                : self::with(function (PayloadBuilder $b) use ($books) {
                    $result = $books->result();
                    $b->ledger($result['income'], $result['expenditure'], $result['surplus'], $books->cash(), $books->control())
                        ->groupNames($books->groupNames());
                }),

            Capability::INTEGRITY => $this->noBooks($books, $named) !== null ? self::without(__('They go with the income, spending and cash from the books.'))
                : self::with(fn (PayloadBuilder $b) => $b->integrity($books->hash(), $books->auditEvents(), $books->reversals(), $books->lateEntries())),

            Capability::PAYROLL => ($pay = $books->payroll()) === null
                ? self::without(__('No salary has been paid through payroll here yet.'))
                : self::with(fn (PayloadBuilder $b) => $b->payroll($pay['cost'], $pay['owed'])),

            Capability::PAYABLES => ($debts = $books->payables()) === null
                ? self::without(__('No supplier’s bill is recorded here, and the books have nothing on the suppliers’ accounts (40).'))
                : self::with(fn (PayloadBuilder $b) => $b->payables($debts['total'], $debts['ageing'])),

            Capability::BANK_RECON => ($check = $books->bankCheck()) === null
                ? self::without(__('No bank or mobile money statement of :month was checked against the books (Accounting, Bank reconciliation).', $named))
                : self::with(fn (PayloadBuilder $b) => $b->bankRecon($check['statement'], $check['books'], $check['reference'])),

            Capability::ENROLMENT => $this->enrolment(new FeeSummaryService($branchId, $period), $named),

            Capability::RECEIVABLES => $this->receivables(new FeesAtMonthEnd($branchId, $end)),

            Capability::FEES_CHARGED => ($charged = $this->feesCharged($branchId, $end)) === null
                ? self::without(__('No fee was set or billed for the school year by the end of :month.', $named))
                : self::with(fn (PayloadBuilder $b) => $b->feesCharged($charged['session'], $charged['rows'])),

            // Students per form, in the session the month falls in. Before the first
            // session there is nothing to count, so the part is left out and the
            // console says it was not sent; a zero would read as an empty school.
            Capability::STUDENTS => ($session = $people->session()) === null
                ? self::without(__('No school year had begun by the end of :month.', $named))
                : self::with(fn (PayloadBuilder $b) => $b->students($session->name, collect($people->studentsByForm())
                    ->map(fn (int $students, string $form) => ['level' => $form, 'students' => $students])
                    ->values()
                    ->all())),

            // Number, name, department and post. Never pay.
            Capability::STAFF => self::with(fn (PayloadBuilder $b) => $b->staff($people->staff())),

            // The fee position for the school year, as at month end: expected,
            // collected, owed and overpaid, by form and fee, and how many pupils have
            // paid. Before the first session, nothing is sent.
            Capability::FEES => ($year = (new FeeYearService($branchId, $period))->position()) === null
                ? self::without(__('No school year had begun by the end of :month.', $named))
                : self::with(fn (PayloadBuilder $b) => $b->fees($year['session'], $year['rows'], $year['students'])),
        };
    }

    /** @return array{add: Closure, why: null} */
    private static function with(Closure $add): array
    {
        return ['add' => $add, 'why' => null];
    }

    /** @return array{add: null, why: string} */
    private static function without(string $why): array
    {
        return ['add' => null, 'why' => $why];
    }

    /**
     * Why the books of the month cannot be summarised, or null when they can.
     *
     * One posted entry in the month is enough: from then on what the books say
     * is what the school says. A month with none is left out, because a school
     * that stopped posting would otherwise report a month with no income.
     */
    private function noBooks(LedgerSummaryService $books, array $named): ?string
    {
        if ($orphans = $books->entriesOfNoBranch()) {
            return trans_choice('{1} One entry of the books names no branch, and this system has several, so this branch’s books cannot be told apart.|[2,*] :count entries of the books name no branch, and this system has several, so this branch’s books cannot be told apart.', count($orphans))
                .' '.__('Ask the technician to give it its branch: :entries.', ['entries' => self::few($orphans)]);
        }

        if ($books->entryCount() > 0) {
            return null;
        }

        $drafts = $books->drafts();
        $waiting = $drafts ? ' '.trans_choice('{1} One entry is waiting as a draft: post it.|[2,*] :count entries are waiting as drafts: post them.', $drafts) : '';

        if ($books->entriesSoFar() > 0) {
            return __('Nothing is posted in the books for :month.', $named).$waiting;
        }

        $missing = BooksReady::missing();

        return __('Nothing is posted in the books of this school yet, so its income, spending and cash are not known here.').$waiting
            .($missing ? ' '.__('What is missing: :list.', ['list' => implode('; ', $missing)]) : '');
    }

    /** @param  list<string>  $list */
    public static function few(array $list): string
    {
        return implode(', ', array_slice($list, 0, 5)).(count($list) > 5 ? ' …' : '');
    }

    /**
     * What each form is charged, so the body can compare it with the fees it has
     * set. Amounts and head counts only: no student is named.
     *
     * Both the fee structure and the amounts really billed are reported. A bill
     * can differ from the structure, and that difference is exactly what the body
     * wants to see, while a structure nobody has been billed on yet still says
     * what the school intends to charge. The billed amount is before discounts
     * and waivers, so a bursary does not read as a cheaper fee.
     *
     * Queried by branch directly: the branch scope is inactive in the console.
     * With nothing to report the block is omitted, and the console says it cannot
     * check. A zero would look like a fee of nothing.
     *
     * @return array{session: string, rows: list<array<string, mixed>>}|null
     */
    private function feesCharged(int $branchId, string $asOf): ?array
    {
        $session = DB::table('academic_sessions')
            ->where('branch_id', $branchId)
            ->whereDate('start_date', '<=', $asOf)
            ->orderByDesc('start_date')
            ->first();

        if (! $session) {
            return null;
        }

        $billed = (new FeesAtMonthEnd($branchId, $asOf))->billed()
            ->join('class_sections as cs', 'cs.id', '=', 'e.class_section_id')
            ->join('forms as f', 'f.id', '=', 'cs.form_id')
            ->join('fee_categories as c', 'c.id', '=', 'sf.fee_category_id')
            ->where('e.academic_session_id', $session->id)
            ->selectRaw('f.name as level, c.name as category, sf.original_amount as amount, COUNT(DISTINCT e.student_id) as students')
            ->groupBy('f.name', 'c.name', 'sf.original_amount')
            ->get();

        $set = DB::table('fee_structures as s')
            ->join('forms as f', 'f.id', '=', 's.form_id')
            ->join('fee_categories as c', 'c.id', '=', 's.fee_category_id')
            ->where('s.branch_id', $branchId)
            ->where('s.academic_session_id', $session->id)
            ->whereDate('s.created_at', '<=', $asOf)
            ->selectRaw('f.name as level, c.name as category, s.amount as amount, 0 as students')
            ->get();

        // Billed rows first, so a structure that was billed keeps its head count.
        $rows = [];

        foreach ($billed->concat($set) as $row) {
            $amount = Money::of(number_format((float) $row->amount, 2, '.', ''));

            $rows[$row->level."\0".$row->category."\0".$amount->value()] ??= [
                'level' => $row->level,
                'category' => $row->category,
                'amount' => $amount,
                'students' => (int) $row->students,
            ];
        }

        return $rows === [] ? null : ['session' => $session->name, 'rows' => array_values($rows)];
    }

    /** @return array{add: ?Closure, why: ?string} */
    private function enrolment(FeeSummaryService $fees, array $named): array
    {
        // With nothing billed there is no rate to state, and "0 billed" beside
        // money that came in would be untrue: the bills were not typed yet.
        if (($rate = $fees->collectionRate()) === null) {
            return self::without(__('No fee had been billed by the end of :month. What was received by then is in the daybook.', $named));
        }

        $cashShare = $fees->cashShare();

        /*
         * No money has ever been collected, so there is no cash share to state.
         * Sending "0" would claim none of it was cash; the honest move is to
         * withhold the whole enrolment block rather than pad it, since the
         * contract has no way to say "this one figure is unknown".
         */
        if ($cashShare === null) {
            return self::without(__('No fee has been received here yet. What was billed is in the fee position for the year.'));
        }

        return self::with(fn (PayloadBuilder $b) => $b->enrolment($fees->enrolment(), $fees->expectedFees(), $fees->collected(), $rate, $cashShare));
    }

    /**
     * Outstanding student fees as at month end, aged. From the fees and the
     * receipts, and never the pupils' account (411) of the books on top of
     * them: that is the same money.
     *
     * @return array{add: ?Closure, why: ?string}
     */
    private function receivables(FeesAtMonthEnd $fees): array
    {
        if ($fees->totals()['fees'] === 0) {
            return self::without(__('No fee has been billed here yet.'));
        }

        $owed = $fees->owed();

        return self::with(fn (PayloadBuilder $b) => $b->receivables($owed['total'], $owed['ageing']));
    }

    /**
     * Final once nothing more is expected to move.
     *
     * With books, that is for the school to say, by closing the month in its
     * accounts: until then an entry can still be posted into it, also when
     * nothing is in it yet. Without books, or without months set up in them, a
     * month is final ten days after it ends.
     */
    private function statusFor(int $branchId, string $period): string
    {
        $month = Carbon::createFromFormat('!Y-m', $period);
        $keepsBooks = in_array(Capability::LEDGER, ReportParts::allowed(), true)
            && (new LedgerSummaryService($branchId, $period))->entriesSoFar() > 0;

        if ($keepsBooks) {
            $closed = DB::table('accounting_periods')
                ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
                ->whereDate('start_date', '<=', $month->toDateString())
                ->whereDate('end_date', '>=', $month->copy()->endOfMonth()->toDateString())
                ->pluck('is_closed');

            if ($closed->isNotEmpty()) {
                return $closed->every(fn ($c) => (bool) $c) ? 'final' : 'provisional';
            }
        }

        return self::isLongOver($period) ? 'final' : 'provisional';
    }

    /** Whether the month ended more than the days of grace ago. */
    public static function isLongOver(string $period): bool
    {
        return Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->addDays(self::GRACE_DAYS)->isPast();
    }
}
