<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class PaymentAccount extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'title', 'account_number', 'account_type_id', 'chart_of_account_id', 'ledger_linked_at', 'opening_balance',
        'current_balance', 'description', 'status', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'current_balance' => 'decimal:2',
            'status' => 'boolean',
            'ledger_linked_at' => 'datetime',
        ];
    }

    public function accountType()
    {
        return $this->belongsTo(PaymentAccountType::class, 'account_type_id');
    }

    protected static function booted(): void
    {
        // The day the link starts (or moves to another ledger account).
        static::saving(function (PaymentAccount $account) {
            if ($account->isDirty('chart_of_account_id')) {
                $account->ledger_linked_at = $account->chart_of_account_id ? now() : null;
            }
        });
    }

    /** Its account in the books (class 5), when the school has linked it. */
    public function ledgerAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_id');
    }

    /** The ledger account money in this payment account posts to, or null if unlinked. */
    public static function ledgerAccountIdFor(?int $paymentAccountId): ?int
    {
        if (! $paymentAccountId) {
            return null;
        }
        $id = static::withoutGlobalScopes()->whereKey($paymentAccountId)->value('chart_of_account_id');

        return $id ? (int) $id : null;
    }

    public function transactions()
    {
        return $this->hasMany(PaymentAccountTransaction::class)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id');
    }

    public function transfersFrom()
    {
        return $this->hasMany(PaymentAccountTransfer::class, 'from_account_id');
    }

    public function transfersTo()
    {
        return $this->hasMany(PaymentAccountTransfer::class, 'to_account_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive($query)
    {
        return $query->where('status', true);
    }

    /**
     * Recompute current_balance (and each balance_after) from the ledger,
     * in chronological order. Maintenance/repair action for drift.
     *
     * Starts from zero because the opening balance is itself recorded as the
     * first credit transaction (so it is already part of the ledger).
     */
    public function recomputeBalance(): string
    {
        $running = '0';

        $rows = $this->transactions()
            ->reorder()
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        foreach ($rows as $txn) {
            $running = $txn->transaction_type === 'credit'
                ? bcadd($running, (string) $txn->amount, 2)
                : bcsub($running, (string) $txn->amount, 2);
            $txn->update(['balance_after' => $running]);
        }

        $this->update(['current_balance' => $running]);

        return $running;
    }
}
