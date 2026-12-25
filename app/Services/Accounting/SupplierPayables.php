<?php

namespace App\Services\Accounting;

use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillLine;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Services\PaymentAccountService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Supplier bills and the payments that settle them: every rule, in one place
 * (paxhitestbed parity, 2026-11-24).
 *
 * The ledger
 *   approve a bill   debit each line's expense account, credit 401
 *                    (an opening balance debits the equity account chosen)
 *   void a bill      the reversing entry
 *   pay              debit 401, credit the cash box or bank
 *   void a payment   the reversing entry, and the cash book entry taken back
 *
 * Each posting is written in the same transaction as the record it belongs
 * to, through PostsJournalEntries, so a date in a closed month is filed on
 * today like every other module's.
 *
 * What is owed
 *   One definition, owedQuery(): a bill's total less its allocations from
 *   payments that are not void. Nothing stores "paid".
 *
 * As of a date
 *   A bill counts from the date its entry was filed until the date of its
 *   reversal, a payment likewise. So the aging on any date agrees with the
 *   balance of 401 on that date, even when a posting moved out of a closed
 *   month.
 *
 * The budget
 *   An approved bill is spending against its category's budget line on the
 *   bill date (BudgetActualsService::addSupplierBills). Paying it is not a
 *   second cost. An opening balance is last year's cost and never reaches
 *   the budget.
 */
class SupplierPayables
{
    use Concerns\PostsJournalEntries;

    /** The mapping an expense category's ledger account and budget line come from. */
    public const MAPPING_TYPE = 'expense';

    public const PAYABLE_CODE = '401';

    /** Aging buckets, by days past due. */
    public const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'over_90'];

    private const CENT = 0.005;

    public function __construct(private PaymentAccountService $books)
    {
    }

    /* ===================================================================
     |  Accounts
     |===================================================================*/

    /** 401 Fournisseurs, the account supplier debts are owed on. */
    public function payableAccount(): ?ChartOfAccount
    {
        return ChartOfAccount::postable()->where('account_code', self::PAYABLE_CODE)->first();
    }

    /** The ledger account a category's spending is debited to, or null when it has none. */
    public function expenseAccountFor(?int $categoryId): ?ChartOfAccount
    {
        if (! $categoryId) {
            return null;
        }

        $accountId = DB::table('default_account_mappings')
            ->where('mapping_type', self::MAPPING_TYPE)
            ->where('category_id', $categoryId)
            ->where('status', 'active')
            ->value('debit_account_id');
        $account = $accountId ? ChartOfAccount::find($accountId) : null;

        // A cost is never debited to a third-party or a cash account.
        if (! $account || ! $account->canPost() || in_array((int) $account->class_number, [4, 5], true)) {
            return null;
        }

        return $account;
    }

    /** Equity accounts an opening balance may be set against. */
    public function openingAccounts(): Collection
    {
        return ChartOfAccount::postable()->where('class_number', 1)->orderBy('account_code')->get();
    }

    /**
     * The equity account offered first for an opening balance: retained
     * earnings (12, report à nouveau) when the chart has one, else a reserve
     * (11). What was owed before the school started is a cost of earlier
     * years, which is where 12 records it.
     */
    public function defaultOpeningAccountId(): ?int
    {
        foreach (['121', '12', '111', '11'] as $code) {
            $id = ChartOfAccount::postable()->where('account_code', $code)->value('id')
                ?? ChartOfAccount::postable()->where('account_code', 'like', $code.'%')->orderBy('account_code')->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        return null;
    }

    /* ===================================================================
     |  What is owed: the one definition
     |===================================================================*/

    /**
     * Approved bills with what has been paid on them (column "paid").
     *
     * Without $asOf: approved now, with every payment that is not void.
     * With $asOf: as the ledger stood that day.
     */
    public function owedQuery(?string $asOf = null): Builder
    {
        $paid = DB::table('supplier_payment_allocations as a')
            ->join('supplier_payments as p', 'p.id', '=', 'a.supplier_payment_id')
            ->whereColumn('a.supplier_bill_id', 'b.id');

        if ($asOf) {
            $paid->join('journal_entries as pj', 'pj.id', '=', 'p.journal_entry_id')
                ->leftJoin('journal_entries as pv', 'pv.id', '=', 'p.void_journal_entry_id')
                ->whereDate('pj.entry_date', '<=', $asOf)
                ->where(fn ($q) => $q->whereNull('p.voided_at')->orWhereDate('pv.entry_date', '>', $asOf));
        } else {
            $paid->whereNull('p.voided_at');
        }
        $paid->selectRaw('COALESCE(SUM(a.amount), 0)');

        $query = DB::table('supplier_bills as b')
            ->join('suppliers as s', 's.id', '=', 'b.supplier_id')
            ->select('b.*', 's.name as supplier_name')
            ->selectSub($paid, 'paid');

        if ($asOf) {
            $query->join('journal_entries as bj', 'bj.id', '=', 'b.journal_entry_id')
                ->leftJoin('journal_entries as bv', 'bv.id', '=', 'b.void_journal_entry_id')
                ->whereDate('bj.entry_date', '<=', $asOf)
                ->where(fn ($q) => $q->where('b.status', SupplierBill::APPROVED)
                    ->orWhere(fn ($q) => $q->where('b.status', SupplierBill::VOID)->whereDate('bv.entry_date', '>', $asOf)));
        } else {
            $query->where('b.status', SupplierBill::APPROVED);
        }

        return $query;
    }

    /**
     * Bills with something still owed, oldest due first. Each row carries
     * paid and owed.
     */
    public function openBills(?int $supplierId = null, ?string $asOf = null): Collection
    {
        return $this->owedQuery($asOf)
            ->when($supplierId, fn ($q) => $q->where('b.supplier_id', $supplierId))
            ->orderBy('b.due_date')->orderBy('b.bill_date')->orderBy('b.id')
            ->get()
            ->map(fn ($bill) => $this->withOwed($bill))
            ->filter(fn ($bill) => $bill->owed > self::CENT)
            ->values();
    }

    /** What is owed on each of the given bills now; bills not approved owe nothing. */
    public function owedFor(array $billIds): array
    {
        if (! $billIds) {
            return [];
        }

        return $this->owedQuery()->whereIn('b.id', $billIds)->get()
            ->mapWithKeys(fn ($bill) => [(int) $bill->id => $this->withOwed($bill)->owed])
            ->all();
    }

    /** What is owed on one bill now. */
    public function owedOn(SupplierBill $bill): float
    {
        return (float) ($this->owedFor([$bill->id])[$bill->id] ?? 0.0);
    }

    /** What is owed to each supplier now, by supplier id. */
    public function owedBySupplier(): array
    {
        return $this->openBills()->groupBy('supplier_id')
            ->map(fn ($bills) => round($bills->sum('owed'), 2))->all();
    }

    /** 'draft', 'unpaid', 'part_paid', 'paid' or 'void', worked out from the payments. */
    public function paymentState(SupplierBill $bill, ?float $owed = null): string
    {
        if ($bill->isDraft()) {
            return 'draft';
        }
        if ($bill->isVoid()) {
            return 'void';
        }
        $owed ??= $this->owedOn($bill);

        if ($owed <= self::CENT) {
            return 'paid';
        }

        return $owed < (float) $bill->total - self::CENT ? 'part_paid' : 'unpaid';
    }

    private function withOwed(object $bill): object
    {
        $bill->paid = round((float) $bill->paid, 2);
        $bill->owed = round((float) $bill->total - $bill->paid, 2);

        return $bill;
    }

    /* ===================================================================
     |  Bills
     |===================================================================*/

    /**
     * Create or change a draft.
     *
     * $data: supplier_id, kind, supplier_reference, bill_date, due_date (empty:
     * from the supplier's terms), description, and either lines [[description,
     * expense_category_id, amount], ...] or, for an opening balance,
     * opening_account_id and opening_amount.
     */
    public function saveDraft(array $data, ?int $userId, ?SupplierBill $bill = null): SupplierBill
    {
        if ($bill && ! $bill->isDraft()) {
            throw new RuntimeException(__('Only a draft bill can be changed. Void an approved bill and enter it again.'));
        }

        $supplier = Supplier::find($data['supplier_id'] ?? null);
        if (! $supplier) {
            throw new RuntimeException(__('Choose the supplier.'));
        }

        $kind = ($data['kind'] ?? SupplierBill::KIND_BILL) === SupplierBill::KIND_OPENING
            ? SupplierBill::KIND_OPENING : SupplierBill::KIND_BILL;

        $billDate = Carbon::parse($data['bill_date'])->toDateString();
        $dueDate = ! empty($data['due_date'])
            ? Carbon::parse($data['due_date'])->toDateString()
            : Carbon::parse($billDate)->addDays((int) ($supplier->payment_terms_days ?? 0))->toDateString();

        if ($dueDate < $billDate) {
            throw new RuntimeException(__('The due date cannot be before the bill date.'));
        }

        $reference = trim((string) ($data['supplier_reference'] ?? '')) ?: null;
        if ($duplicate = $this->findDuplicate($supplier->id, $reference, $bill?->id)) {
            throw new RuntimeException(__('Invoice :ref from this supplier is already entered as :number. One invoice cannot be entered twice.',
                ['ref' => $reference, 'number' => $duplicate->number]));
        }

        $lines = $this->cleanLines($data, $kind);

        return DB::transaction(function () use ($data, $userId, $bill, $supplier, $kind, $billDate, $dueDate, $reference, $lines) {
            $bill ??= new SupplierBill([
                'number' => $this->nextNumber('SB', 'supplier_bills', $billDate),
                'status' => SupplierBill::DRAFT,
                'created_by' => $userId,
            ]);

            $bill->fill([
                'supplier_id' => $supplier->id,
                'kind' => $kind,
                'supplier_reference' => $reference,
                'bill_date' => $billDate,
                'due_date' => $dueDate,
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'total' => round(array_sum(array_column($lines, 'amount')), 2),
            ])->save();

            $bill->lines()->delete();
            foreach ($lines as $i => $line) {
                SupplierBillLine::create($line + ['supplier_bill_id' => $bill->id, 'line_number' => $i + 1]);
            }

            return $bill->fresh('lines');
        });
    }

    /** @return array<int, array{description: ?string, expense_category_id: ?int, account_id: ?int, amount: float}> */
    private function cleanLines(array $data, string $kind): array
    {
        if ($kind === SupplierBill::KIND_OPENING) {
            $amount = round((float) ($data['opening_amount'] ?? 0), 2);
            $account = ChartOfAccount::find($data['opening_account_id'] ?? null);

            if ($amount <= 0) {
                throw new RuntimeException(__('An opening balance has to be more than zero.'));
            }
            if (! $account || (int) $account->class_number !== 1 || ! $account->canPost()) {
                throw new RuntimeException(__('Choose the equity (class 1) account the opening balance is set against.'));
            }

            return [[
                'description' => __('Opening balance'),
                'expense_category_id' => null,
                'account_id' => $account->id,
                'amount' => $amount,
            ]];
        }

        $lines = [];
        foreach ($data['lines'] ?? [] as $line) {
            $amount = round((float) ($line['amount'] ?? 0), 2);
            $categoryId = ($line['expense_category_id'] ?? null) ?: null;
            $description = trim((string) ($line['description'] ?? ''));

            // A row the form added and left empty.
            if ($amount == 0.0 && ! $categoryId && $description === '') {
                continue;
            }
            if ($amount <= 0) {
                throw new RuntimeException(__('Every line needs an amount above zero.'));
            }
            if (! $categoryId || ! ExpenseCategory::whereKey($categoryId)->exists()) {
                throw new RuntimeException(__('Every line needs an expense category.'));
            }

            $lines[] = [
                'description' => $description ?: null,
                'expense_category_id' => (int) $categoryId,
                'account_id' => null,
                'amount' => $amount,
            ];
        }

        if (! $lines) {
            throw new RuntimeException(__('A bill needs at least one line.'));
        }

        return $lines;
    }

    /** Delete a draft. It posted nothing, so nothing is left behind. */
    public function deleteDraft(SupplierBill $bill): void
    {
        if (! $bill->isDraft()) {
            throw new RuntimeException(__('Only a draft bill can be deleted. Void an approved bill instead.'));
        }

        DB::transaction(function () use ($bill) {
            $bill->lines()->delete();
            $bill->delete();
        });
    }

    /** Another bill that is not void, from the same supplier, under the same invoice number. */
    public function duplicateOf(SupplierBill $bill): ?SupplierBill
    {
        return $this->findDuplicate((int) $bill->supplier_id, $bill->supplier_reference, $bill->id);
    }

    private function findDuplicate(int $supplierId, ?string $reference, ?int $exceptId): ?SupplierBill
    {
        $reference = mb_strtolower(trim((string) $reference));
        if ($reference === '') {
            return null;
        }

        return SupplierBill::where('supplier_id', $supplierId)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where('status', '!=', SupplierBill::VOID)
            ->whereRaw('LOWER(TRIM(supplier_reference)) = ?', [$reference])
            ->first();
    }

    /**
     * Approve a draft: post the cost and the debt on the bill date.
     *
     * Each line's ledger account comes from its category's mapping. A
     * category with no mapping is refused and named; there is no catch-all
     * account (the school's choice).
     */
    public function approve(SupplierBill $bill, ?int $userId): SupplierBill
    {
        return DB::transaction(function () use ($bill, $userId) {
            $bill = SupplierBill::with('supplier')->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if (! $bill->isDraft()) {
                throw new RuntimeException(__('That bill is not a draft, so it cannot be approved again.'));
            }

            $lines = $bill->lines()->with('category')->get();
            if ($lines->isEmpty() || (float) $bill->total <= 0) {
                throw new RuntimeException(__('A bill needs at least one line before it can be approved.'));
            }
            if (abs(round((float) $lines->sum('amount'), 2) - (float) $bill->total) > self::CENT) {
                throw new RuntimeException(__('The lines do not add up to the bill total. Save the bill again.'));
            }
            if ($duplicate = $this->duplicateOf($bill)) {
                throw new RuntimeException(__('Invoice :ref from this supplier is already entered as :number. One invoice cannot be entered twice.',
                    ['ref' => $bill->supplier_reference, 'number' => $duplicate->number]));
            }

            $payable = $this->payableAccount();
            if (! $payable) {
                throw new RuntimeException(__('The chart of accounts has no account 401 (Suppliers) to post supplier debts to. Add it before approving.'));
            }

            if ($bill->isOpeningBalance()) {
                foreach ($lines as $line) {
                    $account = ChartOfAccount::find($line->account_id);
                    if (! $account || (int) $account->class_number !== 1 || ! $account->canPost()) {
                        throw new RuntimeException(__('Choose the equity (class 1) account the opening balance is set against.'));
                    }
                }
            } else {
                // Decided now and kept on the line: a later change to the
                // mapping does not move a bill already posted.
                $unmapped = [];
                foreach ($lines as $line) {
                    $account = $this->expenseAccountFor($line->expense_category_id);
                    if (! $account) {
                        $unmapped[] = $line->category->title ?? '#'.$line->expense_category_id;

                        continue;
                    }
                    $line->account_id = $account->id;
                    $line->save();
                }
                if ($unmapped) {
                    throw new RuntimeException(trans_choice(
                        'The expense category :names has no ledger account mapped. Map it under Accounting, Account Mappings, then approve again.|The expense categories :names have no ledger account mapped. Map them under Accounting, Account Mappings, then approve again.',
                        count(array_unique($unmapped)),
                        ['names' => '"'.implode('", "', array_unique($unmapped)).'"']
                    ));
                }
            }

            $supplierName = $bill->supplier->name ?? '';
            $description = trim(__('Supplier bill').' '.$bill->number.' - '.$supplierName
                .($bill->supplier_reference ? ' ('.$bill->supplier_reference.')' : ''));

            $entryLines = $lines->map(fn (SupplierBillLine $line) => [
                $line->account_id, (float) $line->amount, 0,
                trim(($line->description ?: ($line->category->title ?? __('Opening balance'))).' - '.$supplierName),
            ])->all();
            $entryLines[] = [$payable->id, 0, (float) $bill->total, __('Owed to :supplier', ['supplier' => $supplierName]).' - '.$bill->number];

            $entry = $this->postEntry($bill->bill_date->toDateString(), $description, 'supplier_bill', $bill->id, $entryLines, $userId);

            $bill->forceFill([
                'status' => SupplierBill::APPROVED,
                'journal_entry_id' => $entry->id,
                'approved_by' => $userId,
                'approved_at' => now(),
            ])->save();

            AuditLog::log('supplier_bill_approved', SupplierBill::class, $bill->id, ['status' => SupplierBill::DRAFT],
                ['status' => SupplierBill::APPROVED, 'total' => (float) $bill->total, 'journal_entry' => $entry->entry_number]);

            return $bill;
        });
    }

    /**
     * Void an approved bill with the reversing entry. Refused while a payment
     * that is not void is allocated to it: void the payment first.
     */
    public function voidBill(SupplierBill $bill, ?int $userId, ?string $reason = null): SupplierBill
    {
        return DB::transaction(function () use ($bill, $userId, $reason) {
            $bill = SupplierBill::whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if (! $bill->isApproved()) {
                throw new RuntimeException(__('Only an approved bill can be voided. A draft can simply be deleted.'));
            }

            $live = SupplierPaymentAllocation::where('supplier_bill_id', $bill->id)
                ->whereHas('payment', fn ($q) => $q->whereNull('voided_at'))
                ->with('payment')->get();
            if ($live->isNotEmpty()) {
                throw new RuntimeException(__('Payments :numbers are recorded against this bill. Void those payments first.',
                    ['numbers' => $live->pluck('payment.number')->unique()->implode(', ')]));
            }

            $original = JournalEntry::findOrFail($bill->journal_entry_id);
            $reversal = $this->postReversal($original, $original->entry_date->toDateString(),
                __('Void of supplier bill :number', ['number' => $bill->number]).($reason ? ': '.$reason : ''), $userId);

            $bill->forceFill([
                'status' => SupplierBill::VOID,
                'void_journal_entry_id' => $reversal->id,
                'voided_by' => $userId,
                'voided_at' => now(),
                'void_reason' => $reason,
            ])->save();

            AuditLog::log('supplier_bill_voided', SupplierBill::class, $bill->id, ['status' => SupplierBill::APPROVED],
                ['status' => SupplierBill::VOID, 'reason' => $reason, 'journal_entry' => $reversal->entry_number]);

            return $bill;
        });
    }

    /* ===================================================================
     |  Payments
     |===================================================================*/

    /**
     * Pay a supplier.
     *
     * $data: supplier_id, payment_date, amount, payment_account_id,
     * payment_method, reference, note, allocations [bill_id => amount]
     * (optional: without it the oldest bills due are paid first).
     */
    public function pay(array $data, ?int $userId): SupplierPayment
    {
        $supplier = Supplier::find($data['supplier_id'] ?? null);
        if (! $supplier) {
            throw new RuntimeException(__('Choose the supplier.'));
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new RuntimeException(__('A payment has to be for more than zero.'));
        }

        $date = Carbon::parse($data['payment_date'])->toDateString();
        if ($date > now()->toDateString()) {
            throw new RuntimeException(__('A payment cannot be dated in the future.'));
        }

        return DB::transaction(function () use ($data, $userId, $supplier, $amount, $date) {
            $box = PaymentAccount::whereKey($data['payment_account_id'] ?? null)->lockForUpdate()->first();
            if (! $box) {
                throw new RuntimeException(__('Choose the cash box or bank account the money is paid from.'));
            }
            if (bccomp((string) $box->current_balance, (string) $amount, 2) < 0) {
                throw new RuntimeException(__('There is not enough in :account to pay this (:balance available).',
                    ['account' => $box->title, 'balance' => format_amount($box->current_balance)]));
            }

            $method = trim((string) ($data['payment_method'] ?? '')) ?: null;
            $cash = $this->cashAccount($box, $method);
            if (! $cash) {
                throw new RuntimeException(__('The payment account :account is not linked to a ledger account, and the chart has no 571 or 521 to use instead.',
                    ['account' => $box->title]));
            }
            $payable = $this->payableAccount();
            if (! $payable) {
                throw new RuntimeException(__('The chart of accounts has no account 401 (Suppliers) to post supplier debts to. Add it before approving.'));
            }

            // Lock this supplier's approved bills: two people paying the same
            // bill at once must not both see it as unpaid.
            SupplierBill::where('supplier_id', $supplier->id)->where('status', SupplierBill::APPROVED)->lockForUpdate()->get(['id']);

            $open = $this->openBills($supplier->id)->keyBy('id');
            $requested = $data['allocations'] ?? null;
            $allocations = $this->allocate($open, $amount, is_array($requested) ? $requested : null);

            foreach (array_keys($allocations) as $billId) {
                if (Carbon::parse($open[$billId]->bill_date)->toDateString() > $date) {
                    throw new RuntimeException(__('Bill :number is dated after the payment. A bill cannot be paid before it was issued.',
                        ['number' => $open[$billId]->number]));
                }
            }

            $payment = SupplierPayment::create([
                'supplier_id' => $supplier->id,
                'number' => $this->nextNumber('SP', 'supplier_payments', $date),
                'payment_date' => $date,
                'amount' => $amount,
                'payment_method' => $method,
                'payment_account_id' => $box->id,
                'cash_account_id' => $cash->id,
                'reference' => trim((string) ($data['reference'] ?? '')) ?: null,
                'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'created_by' => $userId,
            ]);

            foreach ($allocations as $billId => $part) {
                SupplierPaymentAllocation::create([
                    'supplier_payment_id' => $payment->id,
                    'supplier_bill_id' => $billId,
                    'amount' => $part,
                ]);
            }

            // The bills are all kept with the payment; the entry names the first few.
            $paid = collect(array_keys($allocations))->map(fn ($id) => $open[$id]->number);
            $numbers = $paid->take(5)->implode(', ').($paid->count() > 5 ? ' +'.($paid->count() - 5) : '');
            $description = __('Supplier payment').' '.$payment->number.' - '.$supplier->name.' ('.$numbers.')';

            $entry = $this->postEntry($date, $description, 'supplier_payment', $payment->id, [
                [$payable->id, $amount, 0, __('Paid to :supplier', ['supplier' => $supplier->name])],
                [$cash->id, 0, $amount, $description],
            ], $userId);

            $payment->forceFill(['journal_entry_id' => $entry->id])->save();

            $this->books->debit($box, $amount, [
                'transaction_date' => $date,
                'title' => __('Supplier payment').' - '.$supplier->name,
                'description' => $description,
                'reference_type' => PaymentAccountTransaction::REF_SUPPLIER_PAYMENT,
                'reference_id' => $payment->id,
                'payment_method' => $method,
                'payment_reference' => $payment->reference,
            ]);

            AuditLog::log('supplier_payment_recorded', SupplierPayment::class, $payment->id, null, [
                'supplier' => $supplier->name, 'amount' => $amount, 'bills' => $allocations, 'journal_entry' => $entry->entry_number,
            ]);

            return $payment->fresh(['allocations', 'supplier', 'cashAccount', 'paymentAccount']);
        });
    }

    /**
     * Split a payment over open bills. Given parts are checked; without them
     * the oldest bills due are paid first. The parts always add up to the
     * payment and no bill gets more than is owed on it.
     *
     * @return array<int, float> bill id => amount
     */
    private function allocate(Collection $open, float $amount, ?array $requested): array
    {
        $owedTotal = round($open->sum('owed'), 2);

        if ($amount > $owedTotal + self::CENT) {
            throw new RuntimeException(__('That is more than is owed to this supplier (:owed). Payments in advance are not recorded here.',
                ['owed' => format_amount($owedTotal)]));
        }

        if ($requested !== null) {
            $requested = array_filter($requested, fn ($v) => $v !== null && $v !== '' && round((float) $v, 2) != 0.0);
            if (! $requested) {
                throw new RuntimeException(__('Allocate the payment to at least one bill.'));
            }

            $out = [];
            foreach ($requested as $billId => $part) {
                $part = round((float) $part, 2);
                if ($part < 0) {
                    throw new RuntimeException(__('An amount allocated to a bill cannot be negative.'));
                }
                if (! isset($open[$billId])) {
                    throw new RuntimeException(__('One of the bills chosen is not an unpaid bill of this supplier.'));
                }
                if ($part > $open[$billId]->owed + self::CENT) {
                    throw new RuntimeException(__('More is allocated to bill :number than is owed on it (:owed).',
                        ['number' => $open[$billId]->number, 'owed' => format_amount($open[$billId]->owed)]));
                }
                $out[(int) $billId] = $part;
            }
            if (abs(round(array_sum($out), 2) - $amount) > self::CENT) {
                throw new RuntimeException(__('The amounts allocated to the bills (:allocated) do not add up to the payment (:amount).',
                    ['allocated' => format_amount(array_sum($out)), 'amount' => format_amount($amount)]));
            }

            return $out;
        }

        $out = [];
        $left = $amount;
        foreach ($open as $bill) {
            if ($left <= self::CENT) {
                break;
            }
            $part = round(min($left, $bill->owed), 2);
            $out[(int) $bill->id] = $part;
            $left = round($left - $part, 2);
        }

        return $out;
    }

    /**
     * The ledger account the money leaves: the payment account's own link,
     * else 571 for cash and 521 otherwise, as payroll does.
     */
    public function cashAccount(PaymentAccount $box, ?string $method = null): ?ChartOfAccount
    {
        $linked = PaymentAccount::ledgerAccountIdFor($box->id);
        if ($linked && ($account = ChartOfAccount::find($linked))) {
            return $account;
        }

        $type = strtolower((string) ($box->accountType->slug ?? '').' '.($box->accountType->title ?? ''));
        $isCash = str_contains(strtolower((string) $method), 'cash') || str_contains($type, 'cash');

        foreach ($isCash ? ['571', '57', '521', '52'] : ['521', '52', '571', '57'] as $code) {
            $account = ChartOfAccount::postable()->where('account_code', $code)->first()
                ?? ChartOfAccount::postable()->where('account_code', 'like', $code.'%')->orderBy('account_code')->first();
            if ($account) {
                return $account;
            }
        }

        return null;
    }

    /** Void a payment: the reversing entry, the cash book entry taken back, the bills owed again. */
    public function voidPayment(SupplierPayment $payment, ?int $userId, ?string $reason = null): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $userId, $reason) {
            $payment = SupplierPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->isVoid()) {
                throw new RuntimeException(__('That payment has already been voided.'));
            }

            $original = JournalEntry::findOrFail($payment->journal_entry_id);
            $reversal = $this->postReversal($original, $original->entry_date->toDateString(),
                __('Void of supplier payment :number', ['number' => $payment->number]).($reason ? ': '.$reason : ''), $userId);

            $this->books->reverseFor(PaymentAccountTransaction::REF_SUPPLIER_PAYMENT, $payment->id);

            $payment->forceFill([
                'void_journal_entry_id' => $reversal->id,
                'voided_by' => $userId,
                'voided_at' => now(),
                'void_reason' => $reason,
            ])->save();

            AuditLog::log('supplier_payment_voided', SupplierPayment::class, $payment->id, ['voided' => false],
                ['voided' => true, 'reason' => $reason, 'journal_entry' => $reversal->entry_number]);

            return $payment;
        });
    }

    /* ===================================================================
     |  Reports
     |===================================================================*/

    /**
     * What is owed on a date, by supplier and by how far past due. The total
     * is compared with the balance of 401 on the same date.
     */
    public function aging(?string $asOf = null): array
    {
        $asOf = $asOf ? Carbon::parse($asOf)->toDateString() : now()->toDateString();
        $suppliers = [];
        $totals = array_fill_keys(self::BUCKETS, 0.0) + ['total' => 0.0];

        foreach ($this->openBills(null, $asOf) as $bill) {
            $days = (int) Carbon::parse($bill->due_date)->startOfDay()->diffInDays(Carbon::parse($asOf)->startOfDay(), false);
            $bucket = match (true) {
                $days <= 0 => 'current',
                $days <= 30 => 'd1_30',
                $days <= 60 => 'd31_60',
                $days <= 90 => 'd61_90',
                default => 'over_90',
            };
            $bill->days_overdue = max(0, $days);
            $bill->bucket = $bucket;

            $id = (int) $bill->supplier_id;
            $suppliers[$id] ??= ['supplier_id' => $id, 'name' => $bill->supplier_name, 'bills' => []]
                + array_fill_keys(self::BUCKETS, 0.0) + ['total' => 0.0];
            $suppliers[$id][$bucket] = round($suppliers[$id][$bucket] + $bill->owed, 2);
            $suppliers[$id]['total'] = round($suppliers[$id]['total'] + $bill->owed, 2);
            $suppliers[$id]['bills'][] = $bill;
            $totals[$bucket] = round($totals[$bucket] + $bill->owed, 2);
            $totals['total'] = round($totals['total'] + $bill->owed, 2);
        }

        uasort($suppliers, fn ($a, $b) => $b['total'] <=> $a['total']);
        $ledger = $this->ledgerBalance($asOf);

        return [
            'as_of' => $asOf,
            'suppliers' => array_values($suppliers),
            'totals' => $totals,
            'ledger_balance' => $ledger,
            'difference' => round($ledger - $totals['total'], 2),
        ];
    }

    /** The balance of 401 on a date: credit less debit, posted entries only. */
    public function ledgerBalance(?string $asOf = null): float
    {
        $payable = $this->payableAccount();
        if (! $payable) {
            return 0.0;
        }

        return round((float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $payable->id)
            ->where('j.is_posted', true)
            ->whereNull('j.deleted_at')
            ->when($asOf, fn ($q) => $q->whereDate('j.entry_date', '<=', $asOf))
            ->selectRaw('COALESCE(SUM(l.credit) - SUM(l.debit), 0) as n')
            ->value('n'), 2);
    }

    /**
     * One supplier's account between two dates: bills, payments and their
     * voids, each on the date its entry was filed, with a running balance.
     * The closing balance is what owedQuery() says is owed on the closing date.
     */
    public function statement(int $supplierId, ?string $from = null, ?string $to = null): array
    {
        $to = $to ? Carbon::parse($to)->toDateString() : now()->toDateString();
        $from = $from ? Carbon::parse($from)->toDateString() : null;
        $events = [];

        $bills = SupplierBill::with(['journalEntry', 'voidJournalEntry'])
            ->where('supplier_id', $supplierId)->whereNotNull('journal_entry_id')->get();
        foreach ($bills as $bill) {
            if (! $bill->journalEntry) {
                continue;
            }
            $events[] = ['date' => $bill->journalEntry->entry_date->toDateString(), 'order' => 1, 'type' => 'bill',
                'number' => $bill->number, 'reference' => $bill->supplier_reference, 'model_id' => $bill->id,
                'description' => $bill->isOpeningBalance() ? __('Opening balance') : ($bill->description ?: __('Supplier bill')),
                'due_date' => $bill->due_date->toDateString(), 'billed' => (float) $bill->total, 'paid' => 0.0];
            if ($bill->voidJournalEntry) {
                $events[] = ['date' => $bill->voidJournalEntry->entry_date->toDateString(), 'order' => 2, 'type' => 'bill_void',
                    'number' => $bill->number, 'reference' => $bill->supplier_reference, 'model_id' => $bill->id,
                    'description' => __('Bill voided').($bill->void_reason ? ': '.$bill->void_reason : ''),
                    'due_date' => null, 'billed' => -(float) $bill->total, 'paid' => 0.0];
            }
        }

        $payments = SupplierPayment::with(['journalEntry', 'voidJournalEntry', 'allocations.bill'])
            ->where('supplier_id', $supplierId)->whereNotNull('journal_entry_id')->get();
        foreach ($payments as $payment) {
            if (! $payment->journalEntry) {
                continue;
            }
            $paidBills = $payment->allocations->map(fn ($a) => $a->bill->number ?? '')->filter()->implode(', ');
            $events[] = ['date' => $payment->journalEntry->entry_date->toDateString(), 'order' => 3, 'type' => 'payment',
                'number' => $payment->number, 'reference' => $payment->reference, 'model_id' => $payment->id,
                'description' => __('Payment').($paidBills ? ': '.$paidBills : ''),
                'due_date' => null, 'billed' => 0.0, 'paid' => (float) $payment->amount];
            if ($payment->voidJournalEntry) {
                $events[] = ['date' => $payment->voidJournalEntry->entry_date->toDateString(), 'order' => 4, 'type' => 'payment_void',
                    'number' => $payment->number, 'reference' => $payment->reference, 'model_id' => $payment->id,
                    'description' => __('Payment voided').($payment->void_reason ? ': '.$payment->void_reason : ''),
                    'due_date' => null, 'billed' => 0.0, 'paid' => -(float) $payment->amount];
            }
        }

        usort($events, fn ($a, $b) => [$a['date'], $a['order'], $a['model_id']] <=> [$b['date'], $b['order'], $b['model_id']]);

        $opening = 0.0;
        $balance = null;
        $billed = 0.0;
        $paid = 0.0;
        $rows = [];

        foreach ($events as $e) {
            if ($e['date'] > $to) {
                continue;
            }
            $change = $e['billed'] - $e['paid'];
            if ($from && $e['date'] < $from) {
                $opening = round($opening + $change, 2);

                continue;
            }
            $balance = round(($balance ?? $opening) + $change, 2);
            $billed = round($billed + $e['billed'], 2);
            $paid = round($paid + $e['paid'], 2);
            $rows[] = $e + ['balance' => $balance];
        }

        return [
            'from' => $from,
            'to' => $to,
            'opening' => $opening,
            'rows' => $rows,
            'billed' => $billed,
            'paid' => $paid,
            'closing' => round($opening + $billed - $paid, 2),
        ];
    }

    /* ===================================================================
     |  Numbering
     |===================================================================*/

    /** SB-2026-0001 / SP-2026-0001, by the year of the document's date; the highest by value, not by string. */
    private function nextNumber(string $prefix, string $table, string $date): string
    {
        $head = $prefix.'-'.Carbon::parse($date)->year.'-';
        $next = \App\Support\NextNumber::take("$table:$head", fn () => \App\Support\NextNumber::highest(DB::table($table), 'number', $head));

        return $head.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
