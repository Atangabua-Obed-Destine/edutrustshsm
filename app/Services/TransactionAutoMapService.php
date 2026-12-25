<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\DefaultAccountMapping;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\TransactionMapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns an operational fact (income/expense/fee payment) into a balanced,
 * posted 2-line journal entry, using the configured DefaultAccountMapping for
 * its category. Idempotent, drift-free (reverse/remap on edit/delete).
 */
class TransactionAutoMapService
{
    /** Types whose DEBIT side is the cash or bank the money came into. */
    public const CASH_IN = ['income', 'fee_payment', 'student_credit', 'arrears_collected'];

    /** Types whose CREDIT side is the cash or bank the money left. */
    public const CASH_OUT = ['expense', 'credit_refund'];

    /**
     * Create + post the journal entry for a fact, and record the TransactionMapping.
     * Returns true if posted, false if no mapping configured (fact left unmapped).
     *
     * @param  array{amount:float|string,date:string,description?:string}  $data
     */
    public function autoMap(string $type, int $id, ?int $categoryId, array $data): bool
    {
        // Idempotent: skip if an active mapping already exists for this fact.
        $existing = TransactionMapping::where('transaction_type', $type)
            ->where('transaction_id', $id)->first();
        if ($existing && $existing->status === 'active') {
            return true;
        }

        $rule = $this->findRule($type, $categoryId);
        if (! $rule || ! $rule->debit_account_id || ! $rule->credit_account_id) {
            Log::warning('Auto-map: no account mapping configured', compact('type', 'id', 'categoryId'));
            return false;
        }

        // The cash side is the account the money really moved through: the
        // ledger account linked to its payment account, when there is one.
        // The mapping keeps deciding the revenue or expense side, and its own
        // cash account is the fallback for an unlinked payment account.
        $debitId = $rule->debit_account_id;
        $creditId = $rule->credit_account_id;
        $linked = PaymentAccount::ledgerAccountIdFor($data['payment_account_id'] ?? null);
        if ($linked && in_array($type, self::CASH_IN, true)) {
            $debitId = $linked;
        } elseif ($linked && in_array($type, self::CASH_OUT, true)) {
            $creditId = $linked;
        }

        // Fees on accrual: money on a fee already billed to the pupil settles
        // what they owe (411). The income was recognised when it was billed.
        if ($receivable = \App\Services\Accounting\FeeAccrual::settlementAccountFor($type, $id)) {
            $creditId = $receivable;
        } elseif ($type === 'credit_applied' && ($arrears = $this->arrearsAccountFor($id))) {
            // Credit used on a fee from a year recorded from paper settles that
            // year's arrears, carried on the receivable by the opening entry,
            // exactly as a cash receipt on it does (arrears_collected). It is
            // not this year's income.
            $creditId = $arrears;
        }

        return $this->postBetween($type, $id, $debitId, $creditId, $data);
    }

    /** The receivable a recorded year's fee is owed on, when the allocation is on one. */
    private function arrearsAccountFor(int $allocationId): ?int
    {
        $recorded = DB::table('payment_allocations as a')
            ->join('student_fees as f', 'f.id', '=', 'a.student_fee_id')
            ->join('student_enrollments as en', 'en.id', '=', 'f.student_enrollment_id')
            ->join('academic_sessions as s', 's.id', '=', 'en.academic_session_id')
            ->where('a.id', $allocationId)
            ->where('s.is_recorded', true)
            ->exists();
        if (! $recorded) {
            return null;
        }

        $rule = $this->findRule('arrears_collected', null);

        return $rule?->credit_account_id ? (int) $rule->credit_account_id : null;
    }

    /**
     * Post a two-line entry between two given accounts for a fact and record
     * its TransactionMapping. Used by autoMap() and by records that name
     * both accounts themselves (a transfer between two payment accounts).
     */
    public function postBetween(string $type, int $id, int $debitId, int $creditId, array $data): bool
    {
        $existing = TransactionMapping::where('transaction_type', $type)
            ->where('transaction_id', $id)->first();
        if ($existing && $existing->status === 'active') {
            return true;
        }

        DB::transaction(function () use ($type, $id, $data, $debitId, $creditId) {
            $entry = $this->buildEntry(
                $debitId,
                $creditId,
                $data['amount'],
                $data['date'],
                $data['description'] ?? ucfirst(str_replace('_', ' ', $type)),
                $type,
                $id
            );

            TransactionMapping::updateOrCreate(
                ['transaction_type' => $type, 'transaction_id' => $id],
                [
                    'debit_account_id' => $debitId,
                    'credit_account_id' => $creditId,
                    'amount' => $data['amount'],
                    'journal_entry_id' => $entry->id,
                    'status' => 'active',
                ]
            );
        });

        return true;
    }

    /** Post a reversal (debit/credit swapped) and mark the mapping reversed. */
    public function reverse(string $type, int $id): void
    {
        $mapping = TransactionMapping::where('transaction_type', $type)
            ->where('transaction_id', $id)->where('status', 'active')->first();
        if (! $mapping) {
            return;
        }

        DB::transaction(function () use ($mapping, $type, $id) {
            // Swap debit/credit to neutralise the original entry.
            $original = $mapping->journalEntry;
            $this->buildEntry(
                $mapping->credit_account_id,
                $mapping->debit_account_id,
                $mapping->amount,
                $this->reversalDate($original),
                'Reversal of ' . ($original?->entry_number ?? "{$type} #{$id}"),
                $type,
                $id,
                reversedEntryId: $original?->id
            );

            if ($original) {
                $original->update(['is_reversed' => true]);
            }
            $mapping->update(['status' => 'reversed']);
        });
    }

    /**
     * Where a reversal belongs in time.
     *
     * Same date as the original entry, so the period it distorted is the period
     * it is corrected in — dating every reversal `now()` left the original month
     * overstated and the current one understated. If that period is already
     * closed the books cannot be reopened, so the reversal falls forward to
     * today, which is the standard correcting-entry treatment.
     */
    private function reversalDate(?JournalEntry $original): string
    {
        $date = $original?->entry_date?->toDateString();
        if (! $date) {
            return now()->toDateString();
        }

        $period = AccountingPeriod::forDate($date);
        $fiscalYearClosed = (bool) $original?->fiscalYear?->is_closed;

        if (($period && $period->is_closed) || $fiscalYearClosed) {
            return now()->toDateString();
        }

        return $date;
    }

    /**
     * reverse() then autoMap(), as one unit — used when a posted amount,
     * category or date changes.
     *
     * If the replacement cannot be written (the new category has no rule) the
     * reversal is rolled back with it, so the fact keeps its original posting
     * instead of being left with none. The edit itself still saves; the
     * difference shows on the ledger health check. Same as paxhitestbed's
     * RemapCouldNotRepost.
     *
     * @return bool true when the fact now carries a posting for its new values
     */
    public function remap(string $type, int $id, ?int $categoryId, array $data): bool
    {
        try {
            return DB::transaction(function () use ($type, $id, $categoryId, $data) {
                $this->reverse($type, $id);

                if (! $this->autoMap($type, $id, $categoryId, $data)) {
                    // Undoes the reversal above; caught just below.
                    throw new RemapCouldNotRepost();
                }

                return true;
            });
        } catch (RemapCouldNotRepost) {
            Log::warning('Auto-map: remap kept the original posting; the replacement could not be written', compact('type', 'id', 'categoryId'));

            return false;
        }
    }

    /**
     * Mapping types whose rule is set per category. Each category needs its
     * own rule; there is no catch-all. A category nobody mapped does not post
     * to a general account where nobody would notice it: it stays unposted and
     * shows on Ledger Health and the Unmapped screen until it is mapped
     * (the school's choice, 2026-11-23, paxhitestbed parity).
     */
    public const PER_CATEGORY = ['income', 'expense', 'fee_payment'];

    private function findRule(string $type, ?int $categoryId): ?DefaultAccountMapping
    {
        $query = DefaultAccountMapping::where('mapping_type', $type)->where('status', 'active');

        if (in_array($type, self::PER_CATEGORY, true)) {
            return $categoryId === null ? null : $query->where('category_id', $categoryId)->first();
        }

        // Credits, arrears and refunds have one rule each, whatever the fee.
        return $query->whereNull('category_id')->first();
    }

    private function buildEntry($debitAccountId, $creditAccountId, $amount, string $date, string $description, string $type, int $id, ?int $reversedEntryId = null): JournalEntry
    {
        // A receipt back-dated into a closed month posts today instead of
        // being refused, which would lose the receipt along with the entry.
        [$date, $moved] = JournalEntry::fileDate($date);
        $filed = $moved ? ' '.__('(month closed: filed on :date)', ['date' => format_date($date)]) : '';
        // The column holds 255 characters. A long title is cut, never the
        // "filed on" words: BudgetReconciliationService looks for them.
        $description = mb_substr($description, 0, 255 - mb_strlen($filed)).$filed;
        $fy = FiscalYear::forDate($date);
        $period = AccountingPeriod::forDate($date);

        $entry = JournalEntry::create([
            'entry_number' => JournalEntry::generateEntryNumber($date),
            'entry_date' => $date,
            'fiscal_year_id' => $fy?->id,
            'accounting_period_id' => $period?->id,
            'journal_type' => 'general',
            'reference_type' => $type,
            'reference_id' => $id,
            'description' => $description,
            'is_system_generated' => true,
            'reversed_entry_id' => $reversedEntryId,
        ]);

        $entry->lines()->create([
            'account_id' => $debitAccountId,
            'line_number' => 1,
            'debit' => $amount,
            'credit' => 0,
            'description' => $description,
        ]);
        $entry->lines()->create([
            'account_id' => $creditAccountId,
            'line_number' => 2,
            'debit' => 0,
            'credit' => $amount,
            'description' => $description,
        ]);

        $entry->post();

        return $entry;
    }
}
