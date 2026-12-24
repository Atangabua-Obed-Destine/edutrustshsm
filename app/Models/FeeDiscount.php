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

    /**
     * What the discounts a pupil holds take off one fee at this price, or
     * null when none concerns it. Also for a fee billed after the discount
     * was given: half off all fees is half off the next one too. A sum off
     * "all fees" was given on the fees of that day, and is not given again on
     * a fee billed later. A charge owed in full (full_price) is touched by a
     * discount on its own category alone.
     *
     * @param  \Illuminate\Support\Collection<int, FeeDiscount>|null  $given  the enrolment's discounts, when already at hand
     */
    public static function takenOff(StudentFee $fee, float $price, ?\Illuminate\Support\Collection $given = null): ?float
    {
        $given = ($given ?? static::where('student_enrollment_id', $fee->student_enrollment_id)->get())
            ->filter(fn (FeeDiscount $d) => $d->apply_to === 'specific_category'
                ? (int) $d->fee_category_id === (int) $fee->fee_category_id
                : ! $fee->full_price && ($d->discount_type === 'percentage' || ($fee->created_at && $fee->created_at <= $d->created_at)));

        return $given->isEmpty() ? null : min($price, (float) $given->sum(fn (FeeDiscount $d) => $d->amountOn($price)));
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
