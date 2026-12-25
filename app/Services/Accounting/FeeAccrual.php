<?php

namespace App\Services\Accounting;

use App\Models\DefaultAccountMapping;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\StudentFee;
use App\Models\TransactionMapping;
use App\Services\TransactionAutoMapService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Fees on accrual: what each pupil owes is in the books, on 411.
 *
 *   fee billed          Dr 411 / Cr the category's fee income   (this class)
 *   receipt on it       Dr cash / Cr 411                        (TransactionAutoMapService)
 *   credit used on it   Dr 419 / Cr 411
 *   overpayment         Dr cash / Cr 419, as before
 *
 * So 411 holds, at any date, what pupils owe on billed fees, and income is
 * the year's fees whether or not they have been paid yet.
 *
 * What is billed (isBillable): a fee of an enrolled pupil, in a year that is
 * not recorded from before the system, not waived or cancelled, for its net
 * amount (original - discount - waiver + fine, StudentFee::recalculate) less
 * what was paid on it in the old system (payment_method prior_system): that
 * money was the old system's income, which the opening balances carry, so
 * billing it again would leave a balance on 411 nobody owes. Nothing below a
 * franc is billed. A recorded past year's fees are not billed either: what
 * was still owed at the switch reached 411 through the opening entry and is
 * collected as arrears_collected. Admission applications carry no fees in
 * this app: a fee exists only once the pupil is admitted and enrolled.
 *
 * Derived, not incremental: sync() makes the posted billing of a fee equal
 * what the fee record says it should be. A billing that is no longer right is
 * reversed and written again (the row is marked reversed, never deleted), so
 * sync can run at any time, as often as wanted.
 *
 * Switched on and off only by `php artisan fees:accrual`, which also reposts
 * the receipts already in the books, so the ledger is never half-switched.
 */
class FeeAccrual
{
    use Concerns\PostsJournalEntries;

    public const SETTING_ENABLED = 'fee_accrual_enabled';

    public const SETTING_ACCOUNT = 'fee_receivable_account_id';

    /** reference_type of a billing entry and of its reversal (reference_id = the student fee). */
    public const REFERENCE_TYPE = 'fee_billing';

    /** Postings of money on a fee that settle 411 when the fee is billed. */
    public const SETTLING_TYPES = ['fee_payment', 'credit_applied'];

    /** Reference types whose lines on 411 this module is answerable for. */
    public const RECEIVABLE_TYPES = ['fee_billing', 'fee_payment', 'credit_applied'];

    /** Fee statuses never billed. 'cancelled' is not used by this app today; kept for safety. */
    public const UNBILLED_STATUSES = ['waived', 'cancelled'];

    public function __construct(private TransactionAutoMapService $mapper)
    {
    }

    /* ===================================================================
     |  Settings (school-wide rows in `settings`, read fresh every time)
     |===================================================================*/

    public static function enabled(): bool
    {
        return (string) self::settingValue(self::SETTING_ENABLED) === '1';
    }

    public static function setEnabled(bool $on): void
    {
        self::writeSetting(self::SETTING_ENABLED, $on ? '1' : '0', 'bool');
    }

    /** The receivable fees are billed to: the setting when it names a live account, else 411. */
    public static function receivableAccountId(): ?int
    {
        $live = fn ($q) => $q->whereNull('deleted_at');
        $id = (int) self::settingValue(self::SETTING_ACCOUNT);
        if ($id && DB::table('chart_of_accounts')->where('id', $id)->where($live)->exists()) {
            return $id;
        }

        $fallback = DB::table('chart_of_accounts')->where('account_code', '411')->where($live)->orderBy('id')->value('id');

        return $fallback ? (int) $fallback : null;
    }

    /**
     * The row of this key, a branch's own row before the school-wide one (a
     * single-branch install stamps its branch on every row).
     */
    private static function settingValue(string $key): ?string
    {
        return DB::table('settings')->where('key', $key)
            ->orderByRaw('CASE WHEN branch_id IS NULL THEN 1 ELSE 0 END')
            ->value('value');
    }

    private static function writeSetting(string $key, string $value, string $type): void
    {
        if (DB::table('settings')->where('key', $key)->exists()) {
            DB::table('settings')->where('key', $key)->update(['value' => $value, 'updated_at' => now()]);
        } else {
            DB::table('settings')->insert(['branch_id' => null, 'group' => 'accounting', 'key' => $key, 'value' => $value,
                'type' => $type, 'is_encrypted' => false, 'created_at' => now(), 'updated_at' => now()]);
        }

        Setting::forget();
    }

    /* ===================================================================
     |  Which fees are billed
     |===================================================================*/

    /** Fees billed under accrual, as a query on student_fees (alias sf). */
    public static function billableFees(): Builder
    {
        return DB::table('student_fees as sf')
            ->join('student_enrollments as se', 'se.id', '=', 'sf.student_enrollment_id')
            ->join('students as st', 'st.id', '=', 'se.student_id')
            ->leftJoin('academic_sessions as ses', 'ses.id', '=', 'se.academic_session_id')
            ->where(fn ($q) => $q->whereNull('ses.is_recorded')->orWhere('ses.is_recorded', false))
            ->whereNotIn('sf.status', self::UNBILLED_STATUSES);
    }

    /** Does the rule bill this fee (whether or not accrual is switched on)? */
    public static function isBillable(StudentFee|int|null $fee): bool
    {
        $id = $fee instanceof StudentFee ? $fee->getKey() : $fee;

        return $id && self::billableFees()->where('sf.id', $id)->exists();
    }

    /**
     * The account a receipt or a credit used on a fee credits when the fee is
     * billed: the receivable. Null when the normal income mapping applies
     * (accrual off, another posting type, or a fee that is not billed).
     *
     * @param  int  $id  the payment allocation (fee_payment and credit_applied are posted per allocation)
     */
    public static function settlementAccountFor(string $type, int $id): ?int
    {
        if (! in_array($type, self::SETTLING_TYPES, true) || ! self::enabled()) {
            return null;
        }

        $feeId = DB::table('payment_allocations')->where('id', $id)->value('student_fee_id');

        return $feeId && self::isBillable((int) $feeId) ? self::receivableAccountId() : null;
    }

    /** Paid on the fee in the old system (verified prior_system receipts). */
    private static function priorPaidOn(int $feeId): float
    {
        return (float) DB::table('payment_allocations as pa')
            ->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->where('pa.student_fee_id', $feeId)
            ->where('p.payment_method', 'prior_system')->where('p.verification_status', 'verified')
            ->sum('pa.amount');
    }

    /* ===================================================================
     |  Billing
     |===================================================================*/

    /**
     * What the fee's billing entry should be, or null when it should have none.
     *
     * @return array{amount: float, date: string, debit: ?int, credit: ?int, student_id: int, academic_session_id: ?int, fee_category_id: int, description: string}|null
     */
    public function desired(int $feeId): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $fee = self::billableFees()->where('sf.id', $feeId)
            ->leftJoin('fee_categories as fc', 'fc.id', '=', 'sf.fee_category_id')
            ->select('sf.id', 'sf.net_amount', 'sf.fee_category_id', 'sf.created_at', 'se.student_id', 'se.academic_session_id',
                'fc.name as category', 'st.first_name', 'st.last_name')
            ->first();
        if (! $fee) {
            return null;
        }

        $amount = round((float) $fee->net_amount - self::priorPaidOn($feeId), 2);
        if ($amount < 0.01) {
            return null;
        }

        // The income account is the one a receipt on this category would credit.
        $income = DefaultAccountMapping::where('mapping_type', 'fee_payment')->where('category_id', $fee->fee_category_id)
            ->where('status', 'active')->value('credit_account_id');

        return [
            'amount' => $amount,
            'date' => $fee->created_at ? substr((string) $fee->created_at, 0, 10) : now()->toDateString(),
            'debit' => self::receivableAccountId(),
            'credit' => $income ? (int) $income : null,
            'student_id' => (int) $fee->student_id,
            'academic_session_id' => $fee->academic_session_id ? (int) $fee->academic_session_id : null,
            'fee_category_id' => (int) $fee->fee_category_id,
            'description' => __('Fee billed: :category, :pupil (fee #:id)', [
                'category' => $fee->category ?? __('Fee'),
                'pupil' => trim($fee->first_name.' '.$fee->last_name),
                'id' => $feeId,
            ]),
        ];
    }

    /**
     * Bring one fee's billing into line, inside the caller's transaction.
     *
     * @return string posted | reposted | reversed | unchanged
     *
     * @throws RuntimeException when the billing it needs cannot be written
     */
    public function sync(StudentFee|int $fee, ?int $userId = null): string
    {
        $feeId = $fee instanceof StudentFee ? (int) $fee->getKey() : $fee;
        $userId ??= auth()->id();

        $want = $this->desired($feeId);
        $active = DB::table('fee_billing_postings')->where('student_fee_id', $feeId)->where('status', 'active')
            ->orderBy('id')->lockForUpdate()->get();

        if ($want && $active->count() === 1 && $this->matches($active->first(), $want)) {
            return 'unchanged';
        }
        if (! $want && $active->isEmpty()) {
            return 'unchanged';
        }
        if ($want && (! $want['debit'] || ! $want['credit'])) {
            throw new RuntimeException($want['debit']
                ? __('Fee #:id: its category has no fee income account mapped, so it cannot be billed.', ['id' => $feeId])
                : __('Fee #:id: there is no receivable account (411) to bill it to.', ['id' => $feeId]));
        }

        foreach ($active as $posting) {
            $this->reversePosting($posting, $userId);
        }

        if (! $want) {
            return 'reversed';
        }

        $this->post($feeId, $want, $userId);

        return $active->isNotEmpty() ? 'reposted' : 'posted';
    }

    /** sync() for observers: never throws, so saving a fee never fails on the ledger (the tie-out shows it). */
    public function syncQuietly(StudentFee|int $fee, ?int $userId = null): void
    {
        if (! self::enabled()) {
            return;
        }

        try {
            DB::transaction(fn () => $this->sync($fee, $userId));
        } catch (\Throwable $e) {
            Log::warning('Fee billing could not be synced', ['fee' => $fee instanceof StudentFee ? $fee->getKey() : $fee, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Every fee, and every fee with a live billing (it may since have been
     * deleted under the observer's feet), brought into line.
     *
     * @return array{posted: int, reposted: int, reversed: int, unchanged: int, problems: list<string>}
     */
    public function syncAll(?int $userId = null): array
    {
        $result = ['posted' => 0, 'reposted' => 0, 'reversed' => 0, 'unchanged' => 0, 'problems' => []];
        $ids = DB::table('student_fees')->pluck('id')
            ->merge(DB::table('fee_billing_postings')->where('status', 'active')->pluck('student_fee_id'))
            ->map(fn ($id) => (int) $id)->unique()->sort()->values();

        foreach ($ids as $id) {
            try {
                $result[DB::transaction(fn () => $this->sync($id, $userId))]++;
            } catch (\Throwable $e) {
                $result['problems'][] = \App\Support\Refusal::says($e);
            }
        }

        return $result;
    }

    /* ===================================================================
     |  Receipts and credit used, already in the books
     |===================================================================*/

    /**
     * Repost each live receipt or credit-used posting whose credit side is no
     * longer the one the rules give: to 411 when its fee is billed, back to
     * the income account when it is not (or accrual is off). Only postings
     * moving to or from the receivable are touched.
     *
     * Each is reversed and posted again through TransactionAutoMapService
     * (reverse + postBetween), so the audit trail keeps both. The cash side
     * (debit) is kept as it was posted: only the credit side moves, so no
     * cash book changes.
     *
     * @return array{reposted: int, amount: float, problems: list<string>}
     */
    public function resettle(): array
    {
        $receivable = self::receivableAccountId();
        $result = ['reposted' => 0, 'amount' => 0.0, 'problems' => []];
        if (! $receivable) {
            $result['problems'][] = __('There is no receivable account (411).');

            return $result;
        }

        $mappings = TransactionMapping::withoutGlobalScopes()
            ->whereIn('transaction_type', self::SETTLING_TYPES)->where('status', 'active')
            ->orderBy('id')->get();

        foreach ($mappings as $mapping) {
            $allocation = DB::table('payment_allocations as pa')
                ->join('payments as p', 'p.id', '=', 'pa.payment_id')
                ->leftJoin('student_fees as sf', 'sf.id', '=', 'pa.student_fee_id')
                ->where('pa.id', $mapping->transaction_id)
                ->select('pa.id', 'pa.student_fee_id', 'sf.fee_category_id', 'p.payment_date')
                ->first();
            if (! $allocation) {
                continue; // the record is gone; Ledger Health reports it
            }

            $target = self::settlementAccountFor($mapping->transaction_type, (int) $mapping->transaction_id)
                ?? $this->incomeAccountFor($mapping->transaction_type, $allocation->fee_category_id ? (int) $allocation->fee_category_id : null);
            $current = (int) $mapping->credit_account_id;

            if (! $target) {
                if ($current === $receivable) {
                    $result['problems'][] = __('Receipt line #:id: no income account is mapped to move it back to.', ['id' => $mapping->transaction_id]);
                }

                continue;
            }
            // Only a move onto or off the receivable: a posting whose income
            // account was mapped differently since is not this command's business.
            if (($current === $receivable) === ($target === $receivable)) {
                continue;
            }

            $entry = $mapping->journal_entry_id ? JournalEntry::withoutGlobalScopes()->find($mapping->journal_entry_id) : null;
            $data = [
                'amount' => (float) $mapping->amount,
                'date' => substr((string) ($allocation->payment_date ?? $entry?->entry_date ?? now()), 0, 10),
                'description' => $entry?->description ?: __('Fee payment'),
            ];

            try {
                DB::transaction(function () use ($mapping, $target, $data) {
                    $this->mapper->reverse($mapping->transaction_type, (int) $mapping->transaction_id);
                    $this->mapper->postBetween($mapping->transaction_type, (int) $mapping->transaction_id, (int) $mapping->debit_account_id, $target, $data);
                });
                $result['reposted']++;
                $result['amount'] = round($result['amount'] + (float) $mapping->amount, 2);
            } catch (\Throwable $e) {
                $result['problems'][] = __('Receipt line #:id could not be reposted: :reason', ['id' => $mapping->transaction_id, 'reason' => \App\Support\Refusal::says($e)]);
            }
        }

        return $result;
    }

    /** The income account a receipt (or credit used) on this category credits when it is not settling 411. */
    private function incomeAccountFor(string $type, ?int $categoryId): ?int
    {
        // Same rule TransactionAutoMapService::findRule applies: per category
        // for a receipt, one rule for credit used.
        if ($type === 'fee_payment' && $categoryId === null) {
            return null;
        }

        $id = DefaultAccountMapping::where('mapping_type', $type)->where('status', 'active')
            ->when($type === 'fee_payment', fn ($q) => $q->where('category_id', $categoryId), fn ($q) => $q->whereNull('category_id'))
            ->value('credit_account_id');

        return $id ? (int) $id : null;
    }

    /* ===================================================================
     |  Does 411 hold what pupils owe?
     |===================================================================*/

    /**
     * Two figures.
     *
     * Billed fees (the check): the lines on 411 written by billing, by
     * receipts and by credit used (reference types fee_billing, fee_payment,
     * credit_applied) against what the billed fees still ask: Σ (billed
     * amount - verified receipts and credit used on them, prior_system left
     * out because it was taken off the billing). Before accrual those
     * postings never touched 411, so this is exactly the part of 411 accrual
     * has written, whatever was on it before.
     *
     * The rest of 411 (information): everything else on it (the opening
     * entry, arrears collected, manual entries) against what recorded past
     * years' fees still owe (their balance, as the arrears screens read it).
     * The opening entry is typed by the accountant, so this one can differ
     * for reasons this module cannot see.
     *
     * @return array{account_id: ?int, ledger: float, billed: float, settled: float, expected: float, difference: float, agrees: bool,
     *               arrears: array{ledger: float, expected: float, difference: float, agrees: bool}, total_ledger: float}
     */
    public function tieOut(): array
    {
        $account = self::receivableAccountId();
        $sum = fn (?array $types) => $account ? round((float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $account)->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->when($types, fn ($q) => $q->whereIn('e.reference_type', $types))
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as n')->value('n'), 2) : 0.0;

        $total = $sum(null);
        $ledger = $sum(self::RECEIVABLE_TYPES);

        $prior = DB::table('payment_allocations as pa')->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->where('p.payment_method', 'prior_system')->where('p.verification_status', 'verified')
            ->groupBy('pa.student_fee_id')->selectRaw('pa.student_fee_id, SUM(pa.amount) as prior');
        $billed = round(self::billableFees()->leftJoinSub($prior, 'pr', 'pr.student_fee_id', '=', 'sf.id')
            ->get(['sf.net_amount', 'pr.prior'])
            ->sum(function ($r) {
                $amount = round((float) $r->net_amount - (float) $r->prior, 2);

                return $amount >= 0.01 ? $amount : 0.0;
            }), 2);

        $settled = round((float) self::billableFees()
            ->join('payment_allocations as pa', 'pa.student_fee_id', '=', 'sf.id')
            ->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->where('p.verification_status', 'verified')->where('p.payment_method', '!=', 'prior_system')
            ->sum('pa.amount'), 2);

        $expected = round($billed - $settled, 2);

        $arrearsOwed = round((float) DB::table('student_fees as sf')
            ->join('student_enrollments as se', 'se.id', '=', 'sf.student_enrollment_id')
            ->join('academic_sessions as ses', 'ses.id', '=', 'se.academic_session_id')
            ->where('ses.is_recorded', true)->where('sf.balance', '>', 0)
            ->sum('sf.balance'), 2);
        $arrearsLedger = round($total - $ledger, 2);

        return [
            'account_id' => $account,
            'ledger' => $ledger,
            'billed' => $billed,
            'settled' => $settled,
            'expected' => $expected,
            'difference' => round($ledger - $expected, 2),
            'agrees' => abs($ledger - $expected) < 0.01,
            'arrears' => [
                'ledger' => $arrearsLedger,
                'expected' => $arrearsOwed,
                'difference' => round($arrearsLedger - $arrearsOwed, 2),
                'agrees' => abs($arrearsLedger - $arrearsOwed) < 0.01,
            ],
            'total_ledger' => $total,
        ];
    }

    /* ---- posting ----------------------------------------------------- */

    private function matches(object $posting, array $want): bool
    {
        return abs((float) $posting->amount - $want['amount']) < 0.005
            && (int) $posting->debit_account_id === (int) $want['debit']
            && (int) $posting->credit_account_id === (int) $want['credit']
            && (int) $posting->student_id === (int) $want['student_id']
            && (int) $posting->academic_session_id === (int) $want['academic_session_id'];
    }

    private function post(int $feeId, array $want, ?int $userId): void
    {
        $entry = $this->postEntry($want['date'], $want['description'], self::REFERENCE_TYPE, $feeId, [
            [$want['debit'], $want['amount'], 0],
            [$want['credit'], 0, $want['amount']],
        ], $userId);

        DB::table('fee_billing_postings')->insert([
            'student_fee_id' => $feeId,
            'student_id' => $want['student_id'],
            'academic_session_id' => $want['academic_session_id'],
            'fee_category_id' => $want['fee_category_id'],
            'amount' => $want['amount'],
            'entry_date' => $entry->entry_date->toDateString(),
            'debit_account_id' => $want['debit'],
            'credit_account_id' => $want['credit'],
            'journal_entry_id' => $entry->id,
            'status' => 'active',
            'created_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Reverse on the billing's own date; postEntry files it on today when that month is closed. */
    private function reversePosting(object $posting, ?int $userId): void
    {
        $original = $posting->journal_entry_id ? JournalEntry::withoutGlobalScopes()->with('lines')->find($posting->journal_entry_id) : null;
        $reversalId = null;

        if ($original && $original->is_posted && ! $original->is_reversed) {
            $reversalId = $this->postReversal($original, $original->entry_date->toDateString(),
                __('Fee billing reversed: :description', ['description' => $original->description]), $userId)->id;
        }

        DB::table('fee_billing_postings')->where('id', $posting->id)
            ->update(['status' => 'reversed', 'reversal_entry_id' => $reversalId, 'reversed_at' => now(), 'updated_at' => now()]);
    }
}
