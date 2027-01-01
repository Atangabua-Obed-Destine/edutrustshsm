<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * Money taken for a GCE entry, or given back. Never changed once written: a
 * mistake is reversed, with a reason, and the reversal posts its own entry.
 */
class GcePayment extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id', 'gce_candidate_id', 'kind', 'receipt_number', 'amount', 'board_part', 'service_part',
        'payment_date', 'payment_method', 'reference', 'payment_account_id', 'journal_entry_id',
        'carried_over', 'note', 'taken_by', 'reversed_at', 'reversed_by', 'reversal_reason',
        'reversal_journal_entry_id', 'settled_at', 'settled_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'board_part' => 'decimal:2', 'service_part' => 'decimal:2',
            'payment_date' => 'date', 'carried_over' => 'boolean',
            'reversed_at' => 'datetime', 'settled_at' => 'datetime',
        ];
    }

    public function candidate() { return $this->belongsTo(GceCandidate::class, 'gce_candidate_id'); }
    public function paymentAccount() { return $this->belongsTo(PaymentAccount::class); }
    public function takenBy() { return $this->belongsTo(User::class, 'taken_by'); }
    public function reversedBy() { return $this->belongsTo(User::class, 'reversed_by'); }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }

    /** + for money in, - for money given back. */
    public function signed(): float
    {
        return $this->kind === 'refund' ? -(float) $this->amount : (float) $this->amount;
    }
}
