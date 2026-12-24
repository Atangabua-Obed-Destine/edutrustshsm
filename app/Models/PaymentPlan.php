<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class PaymentPlan extends Model
{
    use Auditable;
    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'student_fee_id', 'total_amount', 'number_of_installments',
        'late_fee_percentage', 'grace_period_days', 'status', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'late_fee_percentage' => 'decimal:2',
            'grace_period_days' => 'integer',
            'number_of_installments' => 'integer',
        ];
    }

    public function studentFee()
    {
        return $this->belongsTo(StudentFee::class);
    }

    public function installments()
    {
        return $this->hasMany(PaymentPlanInstallment::class)->orderBy('installment_number');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Bring the plan down to what its fee still owes.
     *
     * A scholarship given after the agreement left a plan asking for money
     * nobody owes, active for ever. What is no longer owed comes off the last
     * instalments first, so the dates agreed for the next ones stand. A fee
     * that goes up does not change the agreement: the difference is owed
     * outside it, and the plan's page says so.
     */
    public function fitTo(float $owed): void
    {
        $lines = $this->installments()->where('status', '!=', 'cancelled')->get();
        $tooMuch = round($lines->sum(fn ($i) => $i->balance) - max(0, $owed), 2);
        if ($lines->isEmpty() || $tooMuch < 0.01) {
            return;
        }

        foreach ($lines->reverse() as $line) {
            $off = min($tooMuch, $line->balance);
            if ($off <= 0) {
                continue;
            }
            $tooMuch = round($tooMuch - $off, 2);
            if ((float) $line->paid_amount <= 0 && $off >= (float) $line->amount - 0.01) {
                $line->update(['status' => 'cancelled']);
            } else {
                $amount = round((float) $line->amount - $off, 2);
                $line->update(['amount' => $amount, 'status' => $amount <= (float) $line->paid_amount + 0.01 ? 'paid' : $line->status]);
            }
        }

        $left = $lines->where('status', '!=', 'cancelled');
        $this->update([
            'total_amount' => $left->sum('amount'),
            'number_of_installments' => $left->count() ?: $this->number_of_installments,
            'status' => match (true) {
                $left->isEmpty() => 'cancelled',
                $left->every(fn ($i) => $i->status === 'paid') => 'completed',
                default => $this->status,
            },
        ]);
    }

    /** Plans with an instalment whose day has passed. */
    public function scopeOverdue($query)
    {
        return $query->where('payment_plans.status', 'active')
            ->whereHas('installments', fn ($q) => $q->unpaid()->whereDate('due_date', '<', today()));
    }

    public function getOverdueAmountAttribute(): float
    {
        return $this->status === 'active' ? (float) $this->installments->where('state', 'overdue')->sum('balance') : 0.0;
    }

    public function getPaidAmountAttribute(): float
    {
        return (float) $this->installments->sum('paid_amount');
    }

    public function getRemainingAmountAttribute(): float
    {
        return (float) $this->total_amount - $this->paid_amount;
    }

    public function getProgressAttribute(): float
    {
        if ($this->total_amount <= 0) return 100;
        return round(($this->paid_amount / $this->total_amount) * 100, 1);
    }
}
