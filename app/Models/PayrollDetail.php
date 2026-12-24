<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class PayrollDetail extends Model
{
    use Auditable;

    public const TYPE_DEDUCTION = 0;
    public const TYPE_ALLOWANCE = 1;

    use BelongsToBranch;

    protected $fillable = [
        'branch_id', 'payroll_id', 'title', 'amount', 'status',
        'is_taxable', 'deduction_type_id', 'liability_account_id', 'staff_loan_id',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'is_taxable' => 'boolean'];
    }

    public function loan()
    {
        return $this->belongsTo(StaffLoan::class, 'staff_loan_id');
    }

    public function payroll()
    {
        return $this->belongsTo(Payroll::class);
    }
}
