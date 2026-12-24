<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One bank, cash or mobile money statement checked against the ledger.
 * The rules live in App\Services\Accounting\BankReconciliationService.
 */
class BankReconciliation extends Model
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'chart_of_account_id', 'statement_date', 'statement_reference',
        'statement_opening_balance', 'statement_closing_balance',
        'book_balance', 'deposits_in_transit', 'outstanding_payments', 'difference',
        'status', 'notes', 'completed_by', 'completed_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'statement_date' => 'date',
            'statement_opening_balance' => 'decimal:2',
            'statement_closing_balance' => 'decimal:2',
            'book_balance' => 'decimal:2',
            'deposits_in_transit' => 'decimal:2',
            'outstanding_payments' => 'decimal:2',
            'difference' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    public function account()
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_id')->withTrashed();
    }

    public function items()
    {
        return $this->hasMany(BankReconciliationItem::class);
    }

    public function completedBy()
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }
}
