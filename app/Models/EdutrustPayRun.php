<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How one reporting job last went for one branch. See RunLog.
 *
 * Not BelongsToBranch, for the same reason as EdutrustPayOutbox: written in
 * the console, where the active branch means nothing.
 */
class EdutrustPayRun extends Model
{
    protected $table = 'edutrustpay_runs';

    protected $fillable = [
        'branch_id', 'job', 'ok', 'problem', 'months', 'detail', 'tries',
        'last_run_at', 'last_ok_at', 'failed_since',
    ];

    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'ok' => 'boolean',
            'tries' => 'integer',
            'last_run_at' => 'datetime',
            'last_ok_at' => 'datetime',
            'failed_since' => 'datetime',
        ];
    }
}
