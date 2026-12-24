<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One tax on one payslip, as it was computed that month, and the authority it
 * is owed to (liability_account_id: State 447, CNPS 431...). The payment
 * entry credits each authority from these lines, and the remittance screen
 * reads the same split.
 */
class PayrollTaxLine extends Model
{
    protected $fillable = [
        'payroll_id', 'user_id', 'salary_month', 'tax_group_id', 'tax_setting_id',
        'label', 'employee_amount', 'employer_amount', 'liability_account_id',
    ];

    protected function casts(): array
    {
        return ['employee_amount' => 'decimal:2', 'employer_amount' => 'decimal:2'];
    }

    public function payroll()
    {
        return $this->belongsTo(Payroll::class);
    }

    public function liabilityAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'liability_account_id');
    }
}
