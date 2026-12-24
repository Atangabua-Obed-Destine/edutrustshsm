<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * A loan or salary advance to a member of staff, repaid by a fixed
 * instalment taken from each payslip (paxhitestbed parity, 2026-11-23).
 *
 * What has been repaid is never stored: it is the sum of this loan's lines on
 * PAID payslips, so un-paying a payslip puts its instalment back on the
 * balance by itself.
 */
class StaffLoan extends Model
{
    use Auditable, BelongsToBranch;

    public const KINDS = ['loan' => 'Loan', 'advance' => 'Salary advance'];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'branch_id', 'user_id', 'kind', 'title', 'amount', 'instalment', 'start_month', 'given_on',
        'status', 'payment_account_id', 'note', 'journal_entry_id', 'reversal_entry_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'instalment' => 'decimal:2',
            'start_month' => 'date',
            'given_on' => 'date',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function lines()
    {
        return $this->hasMany(PayrollDetail::class, 'staff_loan_id');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    /** Repaid on payslips already paid. */
    public function repaid(): float
    {
        return (float) $this->lines()->whereHas('payroll', fn ($q) => $q->where('status', Payroll::STATUS_PAID))->sum('amount');
    }

    /** Set aside on payslips generated but not yet paid, other than $exceptPayrollId. */
    public function pending(?int $exceptPayrollId = null): float
    {
        return (float) $this->lines()
            ->whereHas('payroll', fn ($q) => $q->where('status', Payroll::STATUS_UNPAID)
                ->when($exceptPayrollId, fn ($w) => $w->where('id', '!=', $exceptPayrollId)))
            ->sum('amount');
    }

    public function balance(): float
    {
        return max(0.0, round((float) $this->amount - $this->repaid(), 2));
    }

    /** What may still be taken: the balance less what other unpaid payslips already hold. */
    public function available(?int $exceptPayrollId = null): float
    {
        return max(0.0, round((float) $this->amount - $this->repaid() - $this->pending($exceptPayrollId), 2));
    }

    /** The instalment due on the payslip for $month ("Y-m"). */
    public function dueFor(string $month, ?int $exceptPayrollId = null): float
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return 0.0;
        }
        if (Carbon::parse($month.'-01')->lt($this->start_month->copy()->startOfMonth())) {
            return 0.0;
        }

        return round(min((float) $this->instalment, $this->available($exceptPayrollId)), 2);
    }

    /**
     * Deduction lines for every active loan of $userId due in $month.
     *
     * @return array<int, array{title: string, amount: float, staff_loan_id: int}>
     */
    public static function dueLines(int $userId, string $month, ?int $exceptPayrollId = null): array
    {
        return static::where('user_id', $userId)->where('status', self::STATUS_ACTIVE)->orderBy('id')->get()
            ->map(fn (self $loan) => ['title' => $loan->title, 'amount' => $loan->dueFor($month, $exceptPayrollId), 'staff_loan_id' => $loan->id])
            ->filter(fn ($line) => $line['amount'] > 0.005)
            ->values()
            ->all();
    }

    public function isRepaid(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->balance() <= 0.004;
    }
}
