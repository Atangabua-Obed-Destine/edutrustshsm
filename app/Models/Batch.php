<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\HasStockName;
use Illuminate\Database\Eloquent\Model;

class Batch extends Model
{
    use BelongsToBranch, HasStockName;

    protected $fillable = [
        'branch_id',
        'name', 'shortcode', 'description', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }
}
