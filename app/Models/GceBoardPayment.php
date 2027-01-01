<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/** The Board's money for a series, paid over to the Board or to the centre the school enters through. */
class GceBoardPayment extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id', 'gce_registration_session_id', 'number', 'payee', 'amount', 'payment_date',
        'payment_method', 'reference', 'payment_account_id', 'journal_entry_id', 'note', 'created_by',
        'reversed_at', 'reversed_by', 'reversal_reason', 'reversal_journal_entry_id',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'payment_date' => 'date', 'reversed_at' => 'datetime'];
    }

    public function registrationSession() { return $this->belongsTo(GceRegistrationSession::class, 'gce_registration_session_id'); }
    public function paymentAccount() { return $this->belongsTo(PaymentAccount::class); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by'); }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }
}
