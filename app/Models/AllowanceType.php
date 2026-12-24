<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class AllowanceType extends Model
{
    use BelongsToBranch;

    protected $fillable = [
        'branch_id', 'title', 'is_taxable', 'status'];

    protected function casts(): array
    {
        return ['status' => 'boolean', 'is_taxable' => 'boolean'];
    }
}
