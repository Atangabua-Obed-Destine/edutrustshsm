<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class AcademicSession extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'name', 'start_date', 'end_date', 'status', 'is_current', 'is_recorded',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'is_current' => 'boolean',
            // A year from before the system: recorded from the report cards,
            // never computed, never current. See App\Services\PastYearRecorder.
            'is_recorded' => 'boolean',
        ];
    }

    /** Current session for the active branch (branch-scoped by BranchScope). */
    public static function current(): ?self
    {
        return static::where('is_current', true)->first();
    }

    /**
     * The years a pupil can be admitted into: this one and any set up after
     * it, the soonest first.
     */
    public static function openForAdmission(): \Illuminate\Support\Collection
    {
        $current = static::current();

        return static::where('is_recorded', false)
            ->where(fn ($q) => $q->where('is_current', true)
                ->orWhere(fn ($q) => $q->whereDate('start_date', '>', $current?->start_date?->toDateString() ?? today()->toDateString())))
            ->orderBy('start_date')->get();
    }

    public function enrollments()
    {
        return $this->hasMany(StudentEnrollment::class);
    }

    /** The current term for the active branch (terms are branch-global). */
    public function currentTerm(): ?Term
    {
        return Term::where('is_current', true)->first();
    }

    /** What the year is, by its dates: a year still to come is never "past". */
    public function getStandingAttribute(): string
    {
        $current = static::current();

        return match (true) {
            $this->is_current => __('Active'),
            ! $this->is_recorded && $this->start_date->gt($current?->start_date ?? today()) => __('Upcoming'),
            default => __('Past'),
        };
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
