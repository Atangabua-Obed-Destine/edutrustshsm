<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Whether the records behind a month are still in this system.
 *
 * Old months are prepared again each night. If a year has been cleared out, or
 * the system was set up again from nothing, they would come out empty, and an
 * empty month would replace the good one on the console. A record cancelled or
 * corrected is still a record, so a month emptied that way does go.
 */
final class RecordsBehind
{
    /** Where each source of a daybook line is kept. */
    private const TABLES = [
        'payment' => 'payments', 'income' => 'incomes', 'expense' => 'expenses', 'payroll' => 'payrolls',
        'refund' => 'student_credit_refunds', 'remittance' => 'tax_remittances', 'supplier' => 'supplier_payments',
        'loan' => 'staff_loans', 'asset' => 'fixed_assets', 'account' => 'payment_account_transactions',
        'opening' => 'payment_account_transactions',
        'gce' => 'gce_payments', 'gce-board' => 'gce_board_payments',
    ];

    /** Where money that moved is recorded => the day it moved. */
    private const MONEY_DATES = [
        'payments' => 'payment_date', 'incomes' => 'date', 'expenses' => 'date',
        'payrolls' => 'pay_date', 'payment_account_transactions' => 'transaction_date',
    ];

    /** Parts that need money to have been recorded; the others describe the school. */
    private const MONEY_PARTS = [
        Capability::LEDGER, Capability::PAYROLL, Capability::PAYABLES, Capability::BANK_RECON,
        Capability::ENROLMENT, Capability::RECEIVABLES,
    ];

    /**
     * Whether a document says nothing about money at all.
     *
     * @param  array<string, mixed>  $document
     */
    public static function none(string $kind, array $document): bool
    {
        return match ($kind) {
            'daybook' => ($document['lines'] ?? []) === [],
            'budget_sheet' => collect($document['lines'] ?? [])->every(fn (array $l) => self::amount($l['month']) == 0.0 && self::amount($l['to_date']) == 0.0),
            default => array_intersect(self::MONEY_PARTS, $document['capabilities'] ?? []) === [],
        };
    }

    /**
     * Whether what was sent for a month can no longer be worked out, because
     * the records it came from are not here any more.
     *
     * An expense typed by mistake is deleted, not kept as cancelled. When it was
     * the only line of a month still being worked on, that is a correction and
     * goes. The same in a month long over is asked about first.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $now
     */
    public static function gone(int $branchId, string $kind, string $period, array $sent, array $now): bool
    {
        $end = Carbon::createFromFormat('!Y-m', $period)->endOfMonth();

        return match ($kind) {
            'daybook' => ! self::none($kind, $sent) && self::none($kind, $now) && ! self::anyLineLeft($sent['lines'])
                && (PeriodReportBuilder::isLongOver($period) || ! self::anyMoneyBy($branchId, $end)),
            'budget_sheet' => ! self::none($kind, $sent) && self::none($kind, $now) && ! self::anyMoneyBy($branchId, $end),
            default => self::reportGone($branchId, $end, $sent, $now),
        };
    }

    /**
     * The entries that keep a month's books from going, when the report sent
     * before had them: they name no branch, in a system with several. One such
     * entry takes the books of every branch away, and a report without them
     * would replace the good one.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $now
     * @return list<string> their numbers
     */
    public static function entriesOfNoBranch(int $branchId, string $kind, string $period, array $sent, array $now): array
    {
        $lost = $kind === 'report' && in_array(Capability::LEDGER, $sent['capabilities'] ?? [], true)
            && ! in_array(Capability::LEDGER, $now['capabilities'] ?? [], true);

        return $lost ? (new LedgerSummaryService($branchId, $period))->entriesOfNoBranch() : [];
    }

    /**
     * Whether the books a changed daybook or budget sheet leans on were in the
     * reports and are here no more. The lines come from the receipts and the
     * payments, but the day a payment was voided, or a receipt typed again came
     * in, stands only in the books, and that may be in a later month. A sheet
     * also adds up the months since its budget began.
     *
     * A report sent since without books says that they were removed on purpose.
     *
     * @param  array<string, mixed>  $now
     */
    public static function booksGone(int $branchId, string $kind, string $period, array $now): bool
    {
        if ($kind === 'report') {
            return false;
        }

        return EdutrustPayOutbox::where('branch_id', $branchId)->where('kind', 'report')
            ->where('period', '>=', min($period, substr($now['budget']['starts'] ?? $period, 0, 7)))
            ->orderBy('sequence')->get(['period', 'payload'])->keyBy('period')
            ->contains(fn (EdutrustPayOutbox $last) => in_array(Capability::LEDGER, json_decode($last->payload, true)['capabilities'] ?? [], true)
                && ! self::anyEntryIn($branchId, Carbon::createFromFormat('!Y-m', $last->period)->endOfMonth()));
    }

    private static function reportGone(int $branchId, Carbon $end, array $sent, array $now): bool
    {
        $lost = fn (string ...$parts) => array_diff(array_intersect($parts, $sent['capabilities'] ?? []), $now['capabilities'] ?? []) !== [];
        $day = $end->toDateString();

        if ($lost(Capability::LEDGER) && ! self::anyEntryIn($branchId, $end)) {
            return true;
        }

        // Billed by that month end, as every version of this system has counted
        // it. What was owed used to be today's debt, also in a month before the
        // first bill: leaving that out is putting it right, not losing it.
        $billed = max(self::amount($sent['operational']['expected_fees'] ?? 0), self::amount($sent['operational']['fees']['expected'] ?? 0));

        if ($billed > 0 && $lost(Capability::ENROLMENT, Capability::RECEIVABLES, Capability::FEES)
            && ! (new FeesAtMonthEnd($branchId, $day))->billed()->exists()
            && ! self::ofBranch('student_fees', $branchId)->whereDate('created_at', '<=', $day)->exists()) {
            return true;
        }

        return self::amount($sent['operational']['collected'] ?? 0) > 0
            && self::amount($now['operational']['collected'] ?? 0) == 0.0
            && ! self::ofBranch('payments', $branchId)->whereDate('payment_date', '<=', $day)->exists();
    }

    /** Money in a document just built, a decimal string in one that was sent. */
    private static function amount(mixed $value): float
    {
        return (float) ($value instanceof Money ? $value->value() : $value);
    }

    /** @param  list<array<string, mixed>>  $lines */
    private static function anyLineLeft(array $lines): bool
    {
        $ids = [];

        foreach ($lines as $line) {
            [$source, $id] = array_pad(explode(':', (string) ($line['source_id'] ?? ''), 2), 2, '');

            $source = str_replace('_reversal', '', $source);

            if (isset(self::TABLES[$source])) {
                $ids[self::TABLES[$source]][] = (int) $id;
            }
        }

        foreach ($ids as $table => $list) {
            foreach (array_chunk($list, 500) as $some) {
                if (DB::table($table)->whereIn('id', $some)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function anyEntryIn(int $branchId, Carbon $end): bool
    {
        return self::ofBranch('journal_entries', $branchId)
            ->whereDate('entry_date', '>=', $end->copy()->startOfMonth()->toDateString())->whereDate('entry_date', '<=', $end->toDateString())->exists();
    }

    private static function anyMoneyBy(int $branchId, Carbon $end): bool
    {
        foreach (self::MONEY_DATES as $table => $column) {
            if (self::ofBranch($table, $branchId)->whereDate($column, '<=', $end->toDateString())->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The month of the first record a kind of document is made of, so that
     * months before the school began here are not sent empty. Money paid in the
     * system before this one is no beginning here.
     */
    public static function firstMonth(int $branchId, string $kind): ?string
    {
        $dates = $kind === 'report'
            ? [
                self::ofBranch('student_fees', $branchId)->min('created_at'),
                self::ofBranch('payments', $branchId)->where('payment_method', '!=', 'prior_system')
                    ->where(fn (Builder $q) => $q->where('verification_status', 'verified')->orWhereNotNull('taken_back_on'))->min('payment_date'),
                self::ofBranch('journal_entries', $branchId)->where('is_posted', true)->whereNull('deleted_at')->min('entry_date'),
            ]
            : collect(self::MONEY_DATES)->map(fn (string $column, string $table) => self::ofBranch($table, $branchId)->min($column))->all();

        $dates = array_filter($dates);

        return $dates === [] ? null : substr((string) min($dates), 0, 7);
    }

    /** An entry of the books may name no branch where there is only one. */
    private static function ofBranch(string $table, int $branchId): Builder
    {
        return DB::table($table)->where(fn (Builder $q) => $q->where('branch_id', $branchId)
            ->when($table === 'journal_entries', fn (Builder $books) => $books->orWhereNull('branch_id')));
    }
}
