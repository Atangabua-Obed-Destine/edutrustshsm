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
        'reason', 'description', 'apply_to', 'fee_category_id', 'shares',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'shares' => 'array',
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
     * a fee billed later; it is one sum, and `shares` says how much of it
     * each fee carries. A sum given before shares were kept came off every
     * fee, as the families were told then, and stays so. A charge owed in full
     * (full_price) is touched by a discount on its own category alone.
     *
     * @param  \Illuminate\Support\Collection<int, FeeDiscount>|null  $given  the enrolment's discounts, when already at hand
     */
    public static function takenOff(StudentFee $fee, float $price, ?\Illuminate\Support\Collection $given = null): ?float
    {
        $given = ($given ?? static::where('student_enrollment_id', $fee->student_enrollment_id)->get())
            ->filter(fn (FeeDiscount $d) => $d->apply_to === 'specific_category'
                ? (int) $d->fee_category_id === (int) $fee->fee_category_id
                : ! $fee->full_price && match (true) {
                    $d->discount_type === 'percentage' => true,
                    $d->shares !== null => isset($d->shares[$fee->id]),
                    default => $fee->created_at && $fee->created_at <= $d->created_at,
                });

        return $given->isEmpty() ? null : min($price, (float) $given->sum(fn (FeeDiscount $d) => $d->shares !== null && $d->apply_to !== 'specific_category'
            ? min($price, (float) $d->shares[$fee->id])
            : $d->amountOn($price)));
    }

    /**
     * One sum off the whole bill, shared over the fees: tuition first, then
     * the largest, each as far as it is still unpaid.
     *
     * @param  \Illuminate\Support\Collection<int, StudentFee>  $fees
     * @return array{0: array<int, float>, 1: float} francs by fee id, and what no fee could carry
     */
    public static function shareOut(float $sum, \Illuminate\Support\Collection $fees): array
    {
        $shares = [];
        foreach ($fees->sortByDesc(fn (StudentFee $f) => [(int) $f->feeCategory?->is_tuition, (float) $f->original_amount]) as $fee) {
            // A late fine is not what the discount is for.
            $take = min($sum, floor(max(0, min((float) $fee->balance, (float) $fee->net_amount - (float) $fee->fine_amount))));
            if ($take >= 1) {
                $shares[$fee->id] = $take;
                $sum = round($sum - $take, 2);
            }
        }

        return [$shares, $sum];
    }

    /** "50 % off all fees", as the request for it said. */
    public function inWords(): string
    {
        return (new FeeDiscountRequest($this->only(FeeDiscountRequest::TERMS)))->setRelation('feeCategory', $this->feeCategory)->inWords();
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
