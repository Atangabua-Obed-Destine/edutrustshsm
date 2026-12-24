<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class FeeDiscount extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'student_enrollment_id', 'discount_type', 'value',
        'reason', 'description', 'apply_to', 'fee_category_id',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
        ];
    }

    /**
     * The discount on one fee, in whole francs: FCFA has no sub-unit, and a
     * 0.50 balance left a fee "partial" forever, on the defaulters list and
     * open to fines.
     */
    public function amountOn(float $price): float
    {
        return $this->discount_type === 'percentage'
            ? round($price * (float) $this->value / 100, 0)
            : min(round((float) $this->value, 0), $price);
    }

    public function enrollment()
    {
        return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id');
    }

    public function feeCategory()
    {
        return $this->belongsTo(FeeCategory::class);
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
