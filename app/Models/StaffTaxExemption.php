<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class StaffTaxExemption extends Model
{
    use Auditable;
    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'user_id', 'tax_setting_id', 'custom_percentage', 'custom_fixed_amount',
        'reason', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'custom_percentage' => 'decimal:4',
            'custom_fixed_amount' => 'decimal:2',
            'expires_at' => 'date',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function taxSetting()
    {
        return $this->belongsTo(TaxSetting::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * In force for the payroll month containing $date: not yet expired when
     * that month began, so one ending in the middle of a month still covers
     * it. Judged on the payroll's month, never on the day it is prepared
     * (paxhitestbed cc18923).
     */
    public function inForceFor(string $date): bool
    {
        return $this->expires_at === null
            || $this->expires_at->toDateString() >= \Illuminate\Support\Carbon::parse($date)->startOfMonth()->toDateString();
    }

    public function scopeNotExpired($query)
    {
        return $query->where(fn ($q) => $q->whereNull('expires_at')->orWhereDate('expires_at', '>=', now()->toDateString()));
    }
}
