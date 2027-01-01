<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class PaymentAccountTransaction extends Model
{
    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'payment_account_id', 'transaction_type', 'amount', 'transaction_date',
        'title', 'description', 'reference_type', 'reference_id', 'reason', 'chart_of_account_id',
        'payment_method', 'payment_reference', 'balance_after', 'attach', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'transaction_date' => 'date',
        ];
    }

    /**
     * Canonical reference_type tokens — one per source, used everywhere
     * (store, transfer, link) so the soft-FK back to the source is consistent.
     */
    public const REF_INCOME = 'income';
    public const REF_EXPENSE = 'expense';
    public const REF_FEE_PAYMENT = 'fee_payment';
    public const REF_TRANSFER = 'transfer';
    public const REF_DEPOSIT = 'deposit';
    public const REF_WITHDRAWAL = 'withdrawal';
    public const REF_PAYROLL = 'payroll';
    public const REF_CREDIT_REFUND = 'credit_refund';
    public const REF_TAX_REMITTANCE = 'tax_remittance';
    public const REF_STAFF_LOAN = 'staff_loan';
    public const REF_SUPPLIER_PAYMENT = 'supplier_payment';
    public const REF_ASSET_DISPOSAL = 'asset_disposal';
    public const REF_GCE_PAYMENT = 'gce_payment';
    public const REF_GCE_BOARD = 'gce_board_payment';

    /** The first line of an account opened with money already in it. */
    public const OPENING_TITLE = 'Opening Balance';

    /**
     * Source types whose transactions must NOT be hand-edited/deleted on the
     * account book (they're owned by the originating record).
     */
    public const LINKED_REFS = [
        self::REF_INCOME, self::REF_EXPENSE, self::REF_FEE_PAYMENT, self::REF_TRANSFER,
        self::REF_PAYROLL, self::REF_CREDIT_REFUND, self::REF_TAX_REMITTANCE, self::REF_STAFF_LOAN,
        self::REF_SUPPLIER_PAYMENT, self::REF_ASSET_DISPOSAL, self::REF_GCE_PAYMENT, self::REF_GCE_BOARD,
    ];

    public function isLinked(): bool
    {
        return in_array($this->reference_type, self::LINKED_REFS, true);
    }

    /**
     * The title as a person reads it. A deposit or withdrawal with a reason
     * keeps its title in English (the reason's own words, unless the person
     * typed one), and it is said in the reader's language where it is shown.
     */
    public function getShownTitleAttribute(): ?string
    {
        // A title such as "Stock" is also the name of a file of words, and
        // then a whole list comes back: the title stands as it was typed.
        $said = $this->reason && $this->title ? __($this->title) : $this->title;
        $said = is_string($said) ? $said : $this->title;

        // Salary payments and other lines written with a description only
        // used to show a dash.
        return ($said === null || $said === '') ? ($this->description ?: null) : $said;
    }

    /**
     * The lines of an account that come after a date, or after one line of
     * that date: the order a statement is read in, whatever order they were
     * typed in.
     */
    public static function laterThan(int $accountId, $date, ?int $id = null)
    {
        $date = \Illuminate\Support\Carbon::parse($date)->toDateString();

        return static::withoutGlobalScopes()->where('payment_account_id', $accountId)
            ->where(fn ($q) => $q->whereDate('transaction_date', '>', $date)
                ->when($id, fn ($q) => $q->orWhere(fn ($same) => $same->whereDate('transaction_date', $date)->where('id', '>', $id))));
    }

    public function laterOnTheAccount()
    {
        return static::laterThan($this->payment_account_id, $this->transaction_date, $this->id);
    }

    /** What a set of lines adds to the balance: money in less money out. */
    public static function net($query): string
    {
        $sums = $query->toBase()->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'credit' THEN amount ELSE -amount END), 0) as net")->value('net');

        return number_format((float) $sums, 2, '.', '');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    /** The other side of a deposit or withdrawal in the ledger. */
    public function ledgerAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Resolve the originating model for this transaction, if any.
     */
    public function reference(): ?Model
    {
        return match ($this->reference_type) {
            self::REF_INCOME => Income::find($this->reference_id),
            self::REF_EXPENSE => Expense::find($this->reference_id),
            self::REF_FEE_PAYMENT => Payment::find($this->reference_id),
            self::REF_TRANSFER => PaymentAccountTransfer::find($this->reference_id),
            self::REF_PAYROLL => Payroll::find($this->reference_id),
            self::REF_CREDIT_REFUND => StudentCreditRefund::find($this->reference_id),
            self::REF_TAX_REMITTANCE => TaxRemittance::find($this->reference_id),
            self::REF_SUPPLIER_PAYMENT => SupplierPayment::find($this->reference_id),
            self::REF_ASSET_DISPOSAL => FixedAsset::find($this->reference_id),
            self::REF_GCE_PAYMENT => GcePayment::find($this->reference_id),
            self::REF_GCE_BOARD => GceBoardPayment::find($this->reference_id),
            default => null,
        };
    }
}
