<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * A supplier's invoice: draft -> approved -> void. A draft posts nothing;
 * approving posts the cost and the debt (401); voiding posts the reversal.
 * What is still owed is never stored: see SupplierPayables::owedQuery().
 */
class SupplierBill extends Model
{
    use Auditable;

    public const DRAFT = 'draft';
    public const APPROVED = 'approved';
    public const VOID = 'void';

    public const KIND_BILL = 'bill';
    public const KIND_OPENING = 'opening_balance';

    protected $fillable = [
        'supplier_id', 'kind', 'number', 'supplier_reference', 'bill_date', 'due_date', 'description', 'total',
        'status', 'journal_entry_id', 'approved_by', 'approved_at', 'void_journal_entry_id', 'voided_by',
        'voided_at', 'void_reason', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'bill_date' => 'date',
            'due_date' => 'date',
            'total' => 'decimal:2',
            'approved_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function lines()
    {
        return $this->hasMany(SupplierBillLine::class)->orderBy('line_number');
    }

    public function allocations()
    {
        return $this->hasMany(SupplierPaymentAllocation::class);
    }

    public function journalEntry()
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function voidJournalEntry()
    {
        return $this->belongsTo(JournalEntry::class, 'void_journal_entry_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function voider()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    public function isVoid(): bool
    {
        return $this->status === self::VOID;
    }

    public function isOpeningBalance(): bool
    {
        return $this->kind === self::KIND_OPENING;
    }
}
