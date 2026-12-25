<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class StudentFee extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'student_enrollment_id', 'fee_category_id',
        'original_amount', 'discount_amount', 'waiver_amount', 'fine_amount', 'full_price',
        'net_amount', 'paid_amount', 'balance', 'status',
        'due_date', 'instalments', 'last_reminded_at', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'original_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'waiver_amount' => 'decimal:2',
            'fine_amount' => 'decimal:2',
            'full_price' => 'boolean',
            'net_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance' => 'decimal:2',
            'due_date' => 'date',
            'instalments' => 'array',
            'last_reminded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // A discount or a correction: the agreement on the fee follows. Money
        // that comes in or goes back is put on the plan by whoever records it.
        static::updated(function (StudentFee $fee) {
            if ($fee->wasChanged('net_amount')) {
                PaymentPlan::where('student_fee_id', $fee->id)->where('status', 'active')->get()
                    ->each(fn (PaymentPlan $plan) => $plan->fitTo((float) $fee->balance));
            }
        });
    }

    /**
     * Recompute net, balance and status from the components.
     *
     * The formula lived in five places (fee sync, quick assign, discount apply
     * and reverse, payment allocation) and had already drifted — the discount
     * reversal, for instance, had lost the "waived" status branch. Fines would
     * have made it six. One method, one definition.
     */
    public function recalculate(): static
    {
        $net = (float) $this->original_amount
            - (float) $this->discount_amount
            - (float) $this->waiver_amount
            + (float) $this->fine_amount;

        $this->net_amount = max(0, round($net, 2));
        $this->balance = max(0, round((float) $this->net_amount - (float) $this->paid_amount, 2));

        // The day shown on the fee is that of the first part not yet paid; on
        // a settled fee, that of the last.
        if ($this->instalments) {
            $this->due_date = $this->partsLeft()[0]['due'] ?? max(array_column($this->instalments, 'due'));
        }

        $this->status = match (true) {
            (float) $this->balance > 0 && (float) $this->paid_amount > 0 => 'partial',
            (float) $this->balance > 0 => 'unpaid',
            // Nothing left to pay: either it was settled, or it was written off
            // entirely by a discount/waiver and was never really charged.
            (float) $this->net_amount <= 0 && (float) $this->paid_amount <= 0 => 'waived',
            default => 'paid',
        };

        return $this;
    }

    /** The class's days, for what this pupil owes after discounts. Fines are apart. */
    public function calendarOnTheBill(): array
    {
        return \App\Support\FeeCalendar::spread($this->instalments, max(0, (float) $this->net_amount - (float) $this->fine_amount)) ?? [];
    }

    /** @return list<array{due: string, amount: float}> the parts not paid yet */
    private function partsLeft(): array
    {
        $paid = (float) $this->paid_amount;
        $left = [];
        foreach ($this->calendarOnTheBill() as $part) {
            $unpaid = round($part['amount'] - min($paid, $part['amount']), 2);
            $paid = max(0, $paid - $part['amount']);
            if ($unpaid > 0.005) {
                $left[] = ['due' => $part['due'], 'amount' => $unpaid];
            }
        }

        return $left;
    }

    /**
     * What is left to pay and by when, oldest first; together, the balance.
     * One definition for reminders, ageing and what the family is shown.
     *
     * A payment plan comes before the class's days: it is what was agreed
     * with this family. What the plan does not cover, a fine or a fee raised
     * since, is due with the fee itself. A part with no day is never late.
     *
     * @return list<array{due: ?\Illuminate\Support\Carbon, amount: float}>
     */
    public function unpaidParts(): array
    {
        $balance = (float) $this->balance;
        if ($balance <= 0.005) {
            return [];
        }

        $plan = $this->paymentPlan?->status === 'active' ? $this->paymentPlan : null;
        $parts = $plan
            ? $plan->installments->whereNotIn('status', ['paid', 'cancelled'])->sortBy('due_date')
                ->map(fn ($i) => ['due' => $i->due_date, 'amount' => round($i->balance, 2)])->filter(fn ($p) => $p['amount'] > 0.005)->values()->all()
            : array_map(fn ($p) => ['due' => \Illuminate\Support\Carbon::parse($p['due']), 'amount' => $p['amount']], $this->partsLeft());

        $rest = round($balance - array_sum(array_column($parts, 'amount')), 2);
        if ($rest > 0.005) {
            if ($this->instalments && ! $plan && $parts) {
                $parts[0]['amount'] = round($parts[0]['amount'] + $rest, 2);
            } else {
                $parts[] = ['due' => $plan ? null : $this->due_date, 'amount' => $rest];
            }
        }

        return $parts;
    }

    /** How much of the balance should already have been paid on a day. */
    public function lateAmount(?\Carbon\CarbonInterface $on = null): float
    {
        $on = ($on ?? now())->toDateString();

        return round(array_sum(array_column(array_filter($this->unpaidParts(), fn ($p) => $p['due'] && $p['due']->toDateString() < $on), 'amount')), 2);
    }

    /**
     * What is late on a day, and what has no day and so is owed already.
     * What a payment plan does not cover is due with the fee itself: it has
     * the fee's own day here, and is owed at once only when the fee has none.
     */
    public function toPayBy(\Carbon\CarbonInterface $on): float
    {
        $on = $on->toDateString();

        return round(array_sum(array_column(array_filter($this->unpaidParts(), function ($p) use ($on) {
            $due = $p['due'] ?? $this->due_date;

            return ! $due || $due->toDateString() < $on;
        }), 'amount')), 2);
    }

    /**
     * What is already paid on parts whose day has not come on a day: money
     * the school holds ahead of the days agreed. A family judged on all its
     * fees together (ResultsWhenOwing) has this counted for it, wherever the
     * cashier's order put the money. A fee with no day has nothing ahead.
     */
    public function paidAhead(\Carbon\CarbonInterface $on): float
    {
        $on = $on->toDateString();
        $ahead = fn ($due) => $due && \Illuminate\Support\Carbon::parse($due)->toDateString() >= $on;

        // A plan paid to the end early is "completed": its days still stand
        // while the fee is settled. Once the fee owes again (money moved off
        // it, a price raised) the plan no longer rules, as in unpaidParts().
        $plan = $this->paymentPlan;
        if ($plan && ($plan->status === 'active' || ($plan->status === 'completed' && (float) $this->balance <= 0.005))) {
            return round(min((float) $this->paid_amount, (float) $plan->installments->where('status', '!=', 'cancelled')
                ->filter(fn ($i) => $ahead($i->due_date))->sum('paid_amount')), 2);
        }

        if ($this->instalments) {
            $billed = array_sum(array_column(array_filter($this->calendarOnTheBill(), fn ($p) => $ahead($p['due'])), 'amount'));
            $unpaid = array_sum(array_column(array_filter($this->unpaidParts(), fn ($p) => $ahead($p['due'])), 'amount'));

            return max(0.0, round($billed - $unpaid, 2));
        }

        return $ahead($this->due_date) ? round((float) $this->paid_amount, 2) : 0.0;
    }

    /**
     * What a pupil still owes from other school years.
     *
     * Promotion closes last year's enrolment and opens a new one; the unpaid
     * fees stay billed where they were. They are still owed, and every screen
     * that shows what a family owes shows them, under this one definition.
     */
    public function scopeArrearsOf($query, ?int $studentId, ?int $currentSessionId)
    {
        return $query->where('balance', '>', 0)
            ->whereHas('enrollment', fn ($q) => $q->where('student_id', $studentId)
                // Earlier years only: next year's fees, billed when the pupil
                // is promoted in June, are not a debt yet.
                ->when($currentSessionId, fn ($q) => $q->whereIn('academic_session_id', AcademicSession::where(
                    'start_date', '<', AcademicSession::whereKey($currentSessionId)->value('start_date')
                )->select('id'))));
    }

    /**
     * Fees billed for a school year that comes after this one. They can be
     * paid early, and are shown apart: they are no debt yet.
     */
    public function scopeAheadOf($query, StudentEnrollment $enrollment)
    {
        return $query->whereHas('enrollment', fn ($q) => $q->where('student_id', $enrollment->student_id)
            ->whereIn('academic_session_id', AcademicSession::where(
                'start_date', '>', AcademicSession::whereKey($enrollment->academic_session_id)->value('start_date')
            )->select('id')));
    }

    /**
     * Whether this fee is of another year than the one asked about: 'arrears'
     * for an earlier year, 'ahead' for one still to come, null for the same.
     */
    public function whenFor(?AcademicSession $year): ?string
    {
        $billedFor = $this->enrollment?->academicSession;
        if (! $year || ! $billedFor || $billedFor->is($year)) {
            return null;
        }

        return $billedFor->start_date < $year->start_date ? 'arrears' : 'ahead';
    }

    /** The same in words, for a screen; $received for a receipt. */
    public function yearInWords(?AcademicSession $year, bool $received = false): ?string
    {
        $name = ['year' => $this->enrollment?->academicSession?->name];

        return match ($this->whenFor($year)) {
            'arrears' => __('Arrears :year', $name),
            'ahead' => $received ? __('in advance for :year', $name) : __('For :year, not due yet', $name),
            default => null,
        };
    }

    /** This enrolment's fees and the pupil's arrears from other years. */
    public function scopeOwedOn($query, StudentEnrollment $enrollment)
    {
        return $query->where(fn ($q) => $q
            ->where('student_fees.student_enrollment_id', $enrollment->id)
            ->orWhere(fn ($q) => $q->arrearsOf($enrollment->student_id, $enrollment->academic_session_id)));
    }

    public function enrollment()
    {
        return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id');
    }

    public function feeCategory()
    {
        return $this->belongsTo(FeeCategory::class);
    }

    public function allocations()
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function paymentPlan()
    {
        // The last one made: a fee whose first plan was cancelled has two.
        return $this->hasOne(PaymentPlan::class)->latestOfMany();
    }
}
