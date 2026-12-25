<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class Payroll extends Model
{
    use Auditable;

    public const STATUS_UNPAID = 0;
    public const STATUS_PAID = 1;

    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'user_id', 'basic_salary', 'salary_type', 'hours_worked', 'claim_reference', 'total_earning', 'total_allowance',
        'bonus', 'total_deduction', 'gross_salary', 'taxable_salary', 'tax', 'employer_tax',
        'net_salary', 'total_cost', 'salary_month', 'pay_date', 'payment_method',
        'payment_account_id', 'bank_account_id', 'status', 'note', 'created_by',
        'paid_days', 'period_days', 'approved_by', 'approved_at', 'payslip_emailed_at',
    ];

    protected function casts(): array
    {
        return [
            'basic_salary' => 'decimal:2',
            'total_earning' => 'decimal:2',
            'total_allowance' => 'decimal:2',
            'bonus' => 'decimal:2',
            'total_deduction' => 'decimal:2',
            'gross_salary' => 'decimal:2',
            'tax' => 'decimal:2',
            'employer_tax' => 'decimal:2',
            'net_salary' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'taxable_salary' => 'decimal:2',
            'salary_type' => 'integer',
            'hours_worked' => 'float',
            'paid_days' => 'decimal:2',
            'period_days' => 'decimal:2',
            'pay_date' => 'date',
            'approved_at' => 'datetime',
            'payslip_emailed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function details()
    {
        return $this->hasMany(PayrollDetail::class);
    }

    public function allowances()
    {
        return $this->details()->where('status', 1);
    }

    public function deductions()
    {
        return $this->details()->where('status', 0);
    }

    /** The hours it pays, in the order of the claim form. */
    public function hourLines()
    {
        return $this->hasMany(PayrollHourLine::class)->orderBy('sort')->orderBy('id');
    }

    /** What the salary itself comes to, without the hours paid beside it. */
    public function baseEarning(): float
    {
        return round((float) ($this->total_earning ?: $this->basic_salary) - (float) $this->hourLines->sum('amount'), 2);
    }

    public function paymentAccount()
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function bankAccount()
    {
        return $this->belongsTo(StaffBankAccount::class, 'bank_account_id');
    }

    public function taxLines()
    {
        return $this->hasMany(PayrollTaxLine::class);
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }
}
