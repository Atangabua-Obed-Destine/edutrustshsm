<?php

namespace App\Models;

use Carbon\Carbon;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class FiscalYear extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'name', 'start_date', 'end_date', 'is_active', 'is_closed', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'is_active' => 'boolean',
            'is_closed' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Enforce exactly one active fiscal year.
        static::saving(function (FiscalYear $fy) {
            if ($fy->is_active) {
                static::where('id', '!=', $fy->id ?? 0)->where('is_active', true)->update(['is_active' => false]);
            }
        });

        // Where the books begin decides which depreciation months were
        // charged in the old ones: a year added before the first moves it.
        static::saved(fn (FiscalYear $fy) => $fy->wasChanged('start_date') || $fy->wasRecentlyCreated
            ? \App\Services\DepreciationService::reflagBeforeBooks() : null);
        static::deleted(fn () => \App\Services\DepreciationService::reflagBeforeBooks());
    }

    public function periods()
    {
        return $this->hasMany(AccountingPeriod::class)->orderBy('period_number');
    }

    public function journalEntries()
    {
        return $this->hasMany(JournalEntry::class);
    }

    public static function active(): ?self
    {
        return static::where('is_active', true)->first();
    }

    /** Years sharing at least one day with the given span. */
    public static function overlapping(string $start, string $end, ?int $exceptId = null)
    {
        return static::whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId));
    }

    /**
     * The fiscal year an entry dated $date belongs to, open or closed.
     *
     * Entries are filed by their own date, never by whichever year happens to
     * be active: a back-dated receipt, or a reversal of last year's entry,
     * filed under the active year lands in the wrong exercice (paxhitestbed
     * found 912 entries misfiled that way). Returning a closed year lets
     * JournalEntry::post() refuse it rather than slipping it into the open one.
     */
    public static function forDate(?string $date): ?self
    {
        if (! $date) {
            return null;
        }

        return static::whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->orderBy('start_date')
            ->first();
    }

    /** Create monthly accounting periods spanning the year. */
    public function generatePeriods(): void
    {
        if ($this->periods()->exists()) {
            return;
        }

        $cursor = Carbon::parse($this->start_date)->startOfMonth();
        $end = Carbon::parse($this->end_date)->startOfMonth();
        $n = 1;

        while ($cursor <= $end) {
            $this->periods()->create([
                'period_number' => $n,
                'name' => $cursor->format('F Y'),
                'start_date' => $cursor->copy()->startOfMonth()->toDateString(),
                'end_date' => $cursor->copy()->endOfMonth()->toDateString(),
            ]);
            $cursor->addMonth();
            $n++;
        }
    }

    public function canClose(): bool
    {
        return ! $this->periods()->where('is_closed', false)->exists()
            && ! $this->journalEntries()->draft()->exists();
    }
}
