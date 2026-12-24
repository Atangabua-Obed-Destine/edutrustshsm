<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Money paid to a supplier, split over approved bills. Voided, never deleted. */
class SupplierPayment extends Model
{
    protected $fillable = [
        'supplier_id', 'number', 'payment_date', 'amount', 'payment_method', 'payment_account_id', 'cash_account_id',
        'reference', 'note', 'journal_entry_id', 'void_journal_entry_id', 'voided_by', 'voided_at', 'void_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'voided_at' => 'datetime',
        ];
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function allocations()
    {
        return $this->hasMany(SupplierPaymentAllocation::class);
    }

    public function paymentAccount()
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function cashAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'cash_account_id');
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

    public function voider()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function isVoid(): bool
    {
        return $this->voided_at !== null;
    }
}
