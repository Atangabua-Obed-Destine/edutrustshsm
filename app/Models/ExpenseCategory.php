<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\HasStockTitle;
use Illuminate\Database\Eloquent\Model;

class ExpenseCategory extends Model
{
    use Auditable, BelongsToBranch, HasStockTitle;

    protected $fillable = ['branch_id', 'title', 'slug', 'description', 'status'];

    protected function casts(): array
    {
        return ['status' => 'boolean'];
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class, 'category_id');
    }
}
