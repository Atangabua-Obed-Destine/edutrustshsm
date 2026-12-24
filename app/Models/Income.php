<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class Income extends Model
{
    use Auditable, BelongsToBranch;

    use Concerns\KeepsClosedMonths;

    public static function moneyDate(): string
    {
        return 'date';
    }

    public static function moneyFields(): array
    {
        return ['amount', 'date', 'category_id', 'payment_account_id', 'payment_method'];
    }

    protected $fillable = [
        'branch_id',
        'budget_line_id',
        'category_id', 'title', 'invoice_id', 'amount', 'date', 'reference',
        'payment_method', 'payment_account_id', 'note', 'attach', 'status',
        'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'date' => 'date',
            'status' => 'boolean',
        ];
    }

    public function category()
    {
        return $this->belongsTo(IncomeCategory::class, 'category_id');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function budgetLine()
    {
        return $this->belongsTo(BudgetLine::class);
    }
}
