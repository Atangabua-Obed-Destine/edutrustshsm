<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A ledger line on the reconciled account, offered on one reconciliation.
 * amount is signed: + money in (a debit on the account), - money out.
 */
class BankReconciliationItem extends Model
{
    protected $fillable = [
        'bank_reconciliation_id', 'journal_entry_line_id', 'entry_date',
        'description', 'amount', 'is_cleared', 'is_adjustment',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'amount' => 'decimal:2',
            'is_cleared' => 'boolean',
            'is_adjustment' => 'boolean',
        ];
    }

    public function reconciliation()
    {
        return $this->belongsTo(BankReconciliation::class, 'bank_reconciliation_id');
    }

    public function line()
    {
        return $this->belongsTo(JournalEntryLine::class, 'journal_entry_line_id');
    }
}
