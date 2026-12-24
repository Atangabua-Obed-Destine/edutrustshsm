<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Money received for a PTA levy. One that was taken back is soft-deleted: it
 * no longer counts anywhere, and its receipt number stays explained.
 */
class PtaLevyPayment extends Model
{
    use Auditable;
    use BelongsToBranch;
    use SoftDeletes;

    protected $fillable = [
        'branch_id', 'pta_levy_id', 'guardian_id', 'student_id',
        'amount_paid', 'payment_date', 'payment_method', 'reference',
        'receipt_ref', 'income_id', 'proof_path', 'status', 'verified_by', 'verified_at',
        'taken_back_reason', 'taken_back_by',
    ];

    protected function casts(): array
    {
        return [
            'amount_paid' => 'decimal:2',
            'payment_date' => 'date',
            'verified_at' => 'datetime',
        ];
    }

    public function levy() { return $this->belongsTo(PtaLevy::class, 'pta_levy_id'); }
    public function guardian() { return $this->belongsTo(Guardian::class); }
    public function student() { return $this->belongsTo(Student::class); }
    public function income() { return $this->belongsTo(Income::class); }
    public function verifiedBy() { return $this->belongsTo(User::class, 'verified_by'); }
    public function takenBackBy() { return $this->belongsTo(User::class, 'taken_back_by'); }

    /** Money that counts. */
    public function scopeReceived($query)
    {
        return $query->where('status', 'verified');
    }
}
