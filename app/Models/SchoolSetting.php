<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Model;

class SchoolSetting extends Model
{
    use Auditable;
    use BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'school_name', 'school_short_name', 'school_code', 'address',
        'city', 'region', 'po_box', 'phone', 'email', 'website',
        'logo', 'motto', 'school_level_mode', 'currency', 'student_id_prefix', 'receipt_prefix',
        'max_terms_per_session', 'max_sequences_per_term', 'pass_mark',
        'promotion_threshold', 'min_attendance_percent', 'max_mark',
    ];

    protected function casts(): array
    {
        return [
            'pass_mark' => 'decimal:1',
            'promotion_threshold' => 'decimal:1',
            'max_mark' => 'decimal:1',
        ];
    }

    /**
     * The settings row for the active branch. In All-Branches / no-context mode
     * (e.g. console, or owner consolidated view) falls back to any first row so
     * branding helpers still resolve.
     */
    public static function current(): ?self
    {
        // Every page asks a dozen times or more: once per request is enough.
        // Not in a queue worker, whose one "request" lasts for days.
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return static::read();
        }
        $kept = request()->attributes;
        $key = 'school-setting:'.(BranchContext::isActive() && ! BranchContext::isAllBranches() ? BranchContext::current() : 'any');
        if (! $kept->has($key)) {
            $kept->set($key, static::read());
        }

        return $kept->get($key);
    }

    protected static function booted(): void
    {
        $changed = function () {
            foreach (request()->attributes->keys() as $key) {
                str_starts_with($key, 'school-setting:') && request()->attributes->remove($key);
            }
        };
        static::saved($changed);
        static::deleted($changed);
    }

    private static function read(): ?self
    {
        if (BranchContext::isActive() && ! BranchContext::isAllBranches()) {
            $branchId = BranchContext::current();
            if ($branchId) {
                return static::withoutBranchScope()->where('branch_id', $branchId)->first()
                    ?? static::withoutBranchScope()->first();
            }
        }

        return static::withoutBranchScope()->first();
    }

    /** What a mark is out of, as printed after the slash: 20, 100. */
    public static function outOf(): string
    {
        return self::writeMax(static::current()?->max_mark);
    }

    public static function writeMax(float|string|null $max): string
    {
        return rtrim(rtrim(number_format((float) ($max ?? 20), 1, '.', ''), '0'), '.');
    }

    /** The mark that passes. A school that marks out of 100 does not pass at 10. */
    public static function passMark(): float
    {
        return (float) (static::current()?->pass_mark ?? 10);
    }

    /** A mark as it was given: 9.75, 12.3, 14. */
    public static function writeMark(float|string|null $mark): string
    {
        return $mark === null ? '' : rtrim(rtrim(number_format((float) $mark, 2, '.', ''), '0'), '.');
    }

    /** Whether the school-level mode has been chosen for this installation. */
    public function isLevelModeConfigured(): bool
    {
        return ! empty($this->school_level_mode);
    }

    /**
     * The school_level keys this installation operates, derived from the mode.
     * Falls back to both levels when the mode is unset.
     *
     * @return array<int, string>
     */
    public function activeSchoolLevels(): array
    {
        return match ($this->school_level_mode) {
            'nursery_primary' => ['nursery_primary'],
            'secondary' => ['secondary'],
            default => ['nursery_primary', 'secondary'], // 'both' or unset
        };
    }

    /**
     * The currency as people write it. XAF is its code: right in a bank file,
     * and read by nobody at a school counter.
     */
    public function getMoneyNameAttribute(): string
    {
        return in_array(strtoupper(trim((string) $this->currency)), ['', 'XAF', 'CFA', 'FCFA', 'F CFA'], true) ? 'FCFA' : $this->currency;
    }
}
