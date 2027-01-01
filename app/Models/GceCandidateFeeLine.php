<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of what a GCE entry costs, as it was on the day it was priced. */
class GceCandidateFeeLine extends Model
{
    protected $fillable = ['gce_candidate_id', 'kind', 'label', 'quantity', 'unit_amount', 'amount', 'for_board'];

    protected function casts(): array
    {
        return ['unit_amount' => 'decimal:2', 'amount' => 'decimal:2', 'for_board' => 'boolean'];
    }
}
