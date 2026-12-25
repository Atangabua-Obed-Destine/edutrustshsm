<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * A discount somebody asks for. Nothing on the pupil's bill changes until an
 * administrator approves it; it then becomes a FeeDiscount (App\Services\FeeDiscounts).
 */
class FeeDiscountRequest extends Model
{
    use Auditable, BelongsToBranch;

    public const REQUESTED = 'requested';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    /** What a discount says about itself, asked for or given. */
    public const TERMS = ['student_enrollment_id', 'discount_type', 'value', 'reason', 'description', 'apply_to', 'fee_category_id'];

    protected $fillable = [
        'branch_id', ...self::TERMS,
        'status', 'requested_by', 'reviewed_by', 'reviewed_at', 'rejection_reason', 'fee_discount_id',
    ];

    protected function casts(): array
    {
        return ['value' => 'decimal:2', 'reviewed_at' => 'datetime'];
    }

    public function scopeWaiting($query)
    {
        return $query->where('status', self::REQUESTED);
    }

    /** "50 % off all fees", "10 000 FCFA off Tuition". */
    public function inWords(): string
    {
        return __(':value off :fees', [
            'value' => $this->discount_type === 'percentage' ? (float) $this->value.' %' : format_currency($this->value),
            'fees' => $this->apply_to === 'all_fees' ? __('all fees') : ($this->feeCategory?->name ?? __('one fee')),
        ]);
    }

    public function enrollment()
    {
        return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id');
    }

    public function feeCategory()
    {
        return $this->belongsTo(FeeCategory::class);
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewedBy()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
