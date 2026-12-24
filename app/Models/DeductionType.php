<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class DeductionType extends Model
{
    use Auditable;
    use BelongsToBranch;

    protected $fillable = [
        'branch_id', 'title', 'liability_account_id', 'status'];

    /** Who the money withheld is owed to; none means it simply lowers the salary cost. */
    public function liabilityAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'liability_account_id');
    }


    protected function casts(): array
    {
        return ['status' => 'boolean'];
    }
}
