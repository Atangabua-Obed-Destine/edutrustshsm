<?php

namespace App\Services\EdutrustPay;

use App\Services\DaybookService;
use App\Support\BranchContext;
use Carbon\Carbon;
use EdutrustPay\Contract\Daybook;
use EdutrustPay\Contract\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One branch's daybook for one month, in the shape the console receives.
 *
 * The lines come from DaybookService, the same book the bursar reads here.
 *
 * DaybookService READS EVERY BRANCH AT ONCE, because it queries the tables directly
 * and the branch scope does not reach those queries. Each branch is a separate school
 * on the console, so its lines are narrowed here. A line that cannot be traced to a
 * branch stops the export rather than being filed under the wrong school.
 *
 * THESE LINES NAME PEOPLE. The body chose to hold them, and the settings screen
 * says so to whoever runs this school.
 */
class DaybookExporter
{
    private const KINDS = [
        'payment' => 'fee',
        'income' => 'income',
        'expense' => 'expense',
        'payroll' => 'payroll',
        'refund' => 'refund',
        'remittance' => 'remittance',
        'supplier' => 'expense',
        // Money that is neither income nor a cost of the school. What was put
        // into or taken out of an account by hand is read by AccountMoney.
        'loan' => 'other',
        'asset' => 'other',
        // GCE money is mostly held for the Board; the service charge is a
        // small part of the same receipt.
        'gce' => 'other',
        'gce-board' => 'other',
        'account' => 'other',
        'opening' => 'other',
    ];

    public function __construct(private DaybookService $daybook)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function document(int $branchId, string $period, int $sequence = 1): array
    {
        $settings = app(SettingsResolver::class)->forBranch($branchId);

        if ($settings === null) {
            throw new \RuntimeException("Branch $branchId has no EdutrustPay credentials.");
        }

        $month = Carbon::createFromFormat('!Y-m', $period);
        $lines = ReportingLanguage::use(fn () => $this->lines($month, $branchId));

        return Daybook::build($settings['institution_ref'], $period, $sequence, gmdate('Y-m-d\TH:i:s\Z'), 'XAF', $lines);
    }

    /**
     * The same lines between two dates as the budget sheet takes them: money in
     * less money out, in cents.
     *
     *   as_counted  fees, income and spending, which the sheet has on the same day
     *   later       salaries, tax and suppliers, whose cost it has on another day
     *   neither     what is no income and no spending, and what was given back
     *
     * @return array{as_counted: int, later: int, neither: int}
     */
    public function moved(int $branchId, string $from, string $to): array
    {
        [$rows, $byHand] = $this->rows($branchId, $from, $to);
        $moved = ['as_counted' => 0, 'later' => 0, 'neither' => 0];

        foreach ($rows as $row) {
            $kind = $row['source'] === 'account' ? $byHand[$row['source_id']]['kind'] : self::KINDS[$row['source']];
            $as = match (true) {
                in_array($row['source'], ['payroll', 'remittance', 'supplier'], true) => 'later',
                in_array($kind, ['other', 'refund'], true) => 'neither',
                default => 'as_counted',
            };
            $moved[$as] += FeesAtMonthEnd::cents($row['amount']) * ($row['direction'] === Daybook::IN ? 1 : -1);
        }

        return $moved;
    }

    /** @return array{Collection<int, array<string, mixed>>, array<int, array{kind: string, heading: string}>} the branch's rows, and what was put in or taken out by hand */
    private function rows(int $branchId, string $from, string $to): array
    {
        $rows = $this->forBranch(ReceiptsTypedAgain::daybook($this->daybook, $from, $to)->concat($this->voidedLater($from, $to)), $branchId);

        return [$rows, AccountMoney::read($rows->where('source', 'account')->pluck('source_id'))];
    }

    /** @return list<array<string, mixed>> */
    private function lines(Carbon $month, int $branchId): array
    {
        [$rows, $byHand] = $this->rows($branchId, $month->toDateString(), $month->copy()->endOfMonth()->toDateString());

        return $rows->map(function (array $row) use ($byHand) {
            $is = $row['source'] === 'account' ? $byHand[$row['source_id']] : ['kind' => self::KINDS[$row['source']], 'heading' => (string) $row['heading']];
            $amount = Money::of(number_format((float) $row['amount'], 2, '.', ''));

            // A receipt of a closed month taken back is a minus on the money
            // that came in, in the book here; a payment voided later, a minus on
            // the money that went out. The console reads a correction as a line
            // the other way: a fee going out is taken off the fees.
            $back = $amount->isNegative();

            return [
                'date' => substr((string) $row['date'], 0, 10),
                'ref' => (string) ($row['ref'] ?: $row['source'].'-'.$row['source_id']),
                'description' => (string) ($row['description'] ?: $row['heading']),
                'party' => $row['party'] ?? null,
                'heading' => $is['heading'],
                'kind' => $is['kind'],
                'direction' => ! $back ? $row['direction'] : ($row['direction'] === Daybook::IN ? Daybook::OUT : Daybook::IN),
                'amount' => $back ? Money::zero()->subtract($amount) : $amount,
                'method' => $this->method($row['method'] ?? null),
                'source_id' => $row['source'].($back ? '_reversal' : '').':'.$row['source_id'],
            ];
        })->values()->all();
    }

    /**
     * Suppliers paid and taxes paid over, and voided after their month was
     * closed. The books keep the payment in its month and correct it on a later
     * day; the book here drops it from the month it was paid in, which no longer
     * agrees with its accounts. Sent, it stays on its day and comes back on the
     * day of the correcting entry, as a receipt taken back does. One voided on
     * its own day was a mistake: it is gone, as in the books.
     *
     * @return list<array<string, mixed>> as DaybookService::rows() gives them
     */
    private function voidedLater(string $from, string $to): array
    {
        $rows = [];
        $add = function (string $source, object $p, string $heading, string $ref, string $paid, string $voided, ?string $party) use (&$rows, $from, $to) {
            foreach ([[$p->payment_date, 1, $paid], [$p->corrected_on, -1, $voided]] as [$day, $sign, $words]) {
                $day = substr((string) $day, 0, 10);

                if ($day >= $from && $day <= $to) {
                    $rows[] = ['date' => $day, 'ref' => $ref, 'description' => $words, 'party' => $party, 'method' => $p->payment_method ?? null,
                        'direction' => DaybookService::OUT, 'amount' => $sign * (float) $p->amount, 'heading' => $heading, 'source' => $source, 'source_id' => (int) $p->id];
                }
            }
        };

        $voided = fn (string $table) => DB::table($table.' as p')
            ->join('journal_entries as v', 'v.id', '=', 'p.void_journal_entry_id')
            ->whereNotNull('p.voided_at')
            ->whereRaw('DATE(v.entry_date) <> DATE(p.payment_date)')
            ->where(fn ($q) => $q->where(fn ($paid) => $paid->whereDate('p.payment_date', '>=', $from)->whereDate('p.payment_date', '<=', $to))
                ->orWhere(fn ($back) => $back->whereDate('v.entry_date', '>=', $from)->whereDate('v.entry_date', '<=', $to)))
            ->select('p.*', 'v.entry_date as corrected_on');

        foreach ($voided('tax_remittances')->get() as $p) {
            $of = ['month' => $p->salary_month];
            $add('remittance', $p, __('Taxes and contributions'), $p->reference ?: __('TAX-:id', ['id' => $p->id]),
                __('Taxes and contributions remitted — :month', $of), __('Payment of taxes and contributions of a closed month voided — :month', $of), null);
        }

        foreach ($voided('supplier_payments')->join('suppliers as s', 's.id', '=', 'p.supplier_id')->addSelect('s.name as supplier')->get() as $p) {
            $of = ['supplier' => $p->supplier];
            $add('supplier', $p, __('Suppliers'), $p->number,
                __('Supplier paid — :supplier', $of), __('Supplier payment of a closed month voided — :supplier', $of), $p->reference);
        }

        return $rows;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function forBranch(Collection $rows, int $branchId): Collection
    {
        $unknown = $rows->pluck('source')->unique()->diff(array_keys(self::KINDS));

        if ($unknown->isNotEmpty()) {
            throw new \RuntimeException(
                'The daybook has lines from '.$unknown->implode(', ').', which cannot be traced to a branch. '
                .'Add them to DaybookExporter before sending, or they could be filed under the wrong school.'
            );
        }

        $ids = fn (string $source) => $rows->where('source', $source)->pluck('source_id');
        $owned = fn (string $table, string $source) => DB::table($table)
            ->whereIn('id', $ids($source))
            ->pluck('branch_id', 'id');

        $branchOf = [
            'payment' => $owned('payments', 'payment'),
            'income' => $owned('incomes', 'income'),
            'expense' => $owned('expenses', 'expense'),
            'payroll' => $owned('payrolls', 'payroll'),
            'remittance' => $owned('tax_remittances', 'remittance'),
            'loan' => $owned('staff_loans', 'loan'),
            'asset' => $owned('fixed_assets', 'asset'),
            'gce' => $owned('gce_payments', 'gce'),
            'gce-board' => $owned('gce_board_payments', 'gce-board'),
            'account' => $owned('payment_account_transactions', 'account'),
            'opening' => $owned('payment_account_transactions', 'opening'),
            // A supplier's payment belongs to the school whose cash box paid it.
            'supplier' => DB::table('supplier_payments as p')
                ->join('payment_accounts as a', 'a.id', '=', 'p.payment_account_id')
                ->whereIn('p.id', $ids('supplier'))
                ->pluck('a.branch_id', 'p.id'),
            // A refund has no branch of its own: it belongs to the pupil's enrolment.
            'refund' => DB::table('student_credit_refunds as r')
                ->join('student_credits as c', 'c.id', '=', 'r.student_credit_id')
                ->join('student_enrollments as e', 'e.id', '=', 'c.student_enrollment_id')
                ->whereIn('r.id', $ids('refund'))
                ->pluck('e.branch_id', 'r.id'),
        ];

        // What names no branch belongs to the only branch there is. With several
        // it is somebody's, and a daybook without it would look complete.
        $nobody = BranchContext::onlyBranch();
        $of = fn (array $row) => $branchOf[$row['source']][$row['source_id']] ?? $nobody;

        if (($nameless = $rows->filter(fn (array $row) => $of($row) === null))->isNotEmpty()) {
            throw new CannotSend('no_branch', 'these lines of the daybook name no branch, so what was sent before is left as it is: '
                .PeriodReportBuilder::few($nameless->map(fn (array $row) => (string) ($row['ref'] ?: $row['source'].'-'.$row['source_id']))->values()->all()).'. Give them their branch.');
        }

        return $rows->filter(fn (array $row) => (int) $of($row) === $branchId);
    }

    private function method(?string $method): ?string
    {
        if ($method === null || trim($method) === '') {
            return null;
        }

        $name = strtolower($method);

        return match (true) {
            str_contains($name, 'cash') => 'cash',
            str_contains($name, 'momo'), str_contains($name, 'mobile'), str_contains($name, 'orange'), str_contains($name, 'mtn') => 'mobile_money',
            str_contains($name, 'cheque'), str_contains($name, 'check') => 'cheque',
            str_contains($name, 'bank'), str_contains($name, 'transfer') => 'bank',
            str_contains($name, 'card') => 'card',
            str_contains($name, 'online'), str_contains($name, 'fapshi') => 'online',
            default => 'other',
        };
    }
}
