<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A template for a journal entry that repeats on a schedule.
 */
class RecurringJournalEntry extends Model
{
    use Auditable, BelongsToBranch;

    /** Frequencies the schedule column allows, with their labels. */
    public const FREQUENCIES = [
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'quarterly' => 'Quarterly',
        'yearly' => 'Yearly',
    ];

    protected $fillable = [
        'branch_id', 'title', 'description', 'frequency',
        'start_date', 'end_date', 'next_run_date', 'last_run_date',
        'runs_generated', 'auto_post', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'next_run_date' => 'date',
            'last_run_date' => 'date',
            'auto_post' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function lines()
    {
        return $this->hasMany(RecurringJournalEntryLine::class)->orderBy('line_number');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Templates whose next run has arrived. */
    public function scopeDue($query, ?string $asOf = null)
    {
        $asOf = $asOf ?: now()->toDateString();

        return $query->active()
            ->whereDate('next_run_date', '<=', $asOf)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $asOf));
    }

    public function totalDebit(): float
    {
        return (float) $this->lines->sum('debit');
    }

    public function totalCredit(): float
    {
        return (float) $this->lines->sum('credit');
    }

    /** A template that does not balance can never produce a postable entry. */
    public function isBalanced(): bool
    {
        return abs($this->totalDebit() - $this->totalCredit()) < 0.01;
    }

    /**
     * The run date following a given one.
     *
     * Months are stepped without overflow (31 January is followed by
     * 28 February, not 3 March) and the template keeps its day: a template
     * on the 31st runs on 31 March after 28 February. Stepping from the
     * previous run alone used to stay on the 28th from then on. The day is
     * the start date's, unless the run was moved to another day (resumed on a
     * chosen date), which then becomes its day.
     */
    public function advanceFrom(Carbon $date): Carbon
    {
        if ($this->frequency === 'weekly') {
            return $date->copy()->addWeek();
        }

        $months = match ($this->frequency) {
            'quarterly' => 3,
            'yearly' => 12,
            default => 1,
        };

        $day = $this->start_date?->day ?? $date->day;
        if ($date->day !== min($day, $date->daysInMonth)) {
            $day = $date->day;
        }

        $next = $date->copy()->startOfMonth()->addMonthsNoOverflow($months);

        return $next->day(min($day, $next->daysInMonth));
    }

    public function hasFinished(): bool
    {
        return $this->end_date !== null && $this->next_run_date->gt($this->end_date);
    }
}
