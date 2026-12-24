<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Support\LevelContext;
use Illuminate\Database\Eloquent\Model;

class Form extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'name', 'short_name', 'level', 'school_level', 'education_system',
        'has_streams', 'display_order', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'has_streams' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Two-tier taxonomy: school_level -> its valid sub-levels.
     */
    public const LEVELS = [
        'secondary' => ['first_cycle', 'second_cycle'],
        'nursery_primary' => ['nursery', 'primary'],
    ];

    /**
     * The last class of its level (Nursery 3, Class 6, Form 5, Upper Sixth):
     * the only classes a pupil graduates from (paxhitestbed round 4, A8).
     */
    public function isFinalOfLevel(): bool
    {
        return ! static::where('is_active', true)->whereKeyNot($this->id)
            ->where('school_level', $this->school_level)->where('level', $this->level)
            ->when($this->education_system, fn ($q) => $q->where('education_system', $this->education_system))
            ->where('display_order', '>', $this->display_order)
            ->exists();
    }

    public static function levelsFor(string $schoolLevel): array
    {
        return self::LEVELS[$schoolLevel] ?? [];
    }

    /**
     * What each sub-level is called, and the classes it covers.
     *
     * Screens used to hardcode the secondary pair, which left the student form
     * offering "First Cycle / Second Cycle" to a nursery school — and, because
     * its form dropdown matches on this value, offering no classes at all.
     */
    /** The section a filter opens on: French only for a school with no English class in it. */
    public static function systemOf(\Illuminate\Support\Collection $forms): string
    {
        return $forms->contains('education_system', 'english') ? 'english' : ($forms->first()?->education_system ?? 'english');
    }

    public static function levelLabel(?string $level): string
    {
        return match ($level) {
            'nursery' => __('Nursery'),
            'primary' => __('Primary'),
            'first_cycle' => __('First Cycle'),
            'second_cycle' => __('Second Cycle'),
            default => (string) $level,
        };
    }

    /**
     * The school's own first and last class at a level, e.g. "Pre Nursery –
     * Nursery 2", rather than a generic "Nursery 1–3" that names classes
     * the school does not have.
     */
    public static function classesAt(string $level): string
    {
        $names = static::query()->where('level', $level)->where('is_active', true)
            ->orderBy('display_order')->pluck('name');

        return match ($names->count()) {
            0 => '',
            1 => (string) $names->first(),
            default => $names->first().' – '.$names->last(),
        };
    }

    public static function levelHint(?string $level): string
    {
        return match ($level) {
            'nursery' => __('Nursery 1–3'),
            'primary' => __('Class 1–6'),
            'first_cycle' => __('Form 1–5'),
            'second_cycle' => __('6th Form'),
            default => '',
        };
    }

    /**
     * The sub-levels a school level offers, as value => [label, hint].
     *
     * @return array<string, array{label: string, hint: string}>
     */
    public static function subLevelsFor(string $schoolLevel): array
    {
        $levels = [];

        foreach (self::levelsFor($schoolLevel) as $level) {
            $levels[$level] = ['label' => self::levelLabel($level), 'hint' => self::classesAt($level) ?: self::levelHint($level)];
        }

        return $levels;
    }

    /** Forms belonging to the school levels this installation actually runs. */
    public function scopeForActiveSchoolLevels($query)
    {
        return $query->whereIn('school_level', \App\Support\LevelContext::options());
    }

    public function streams()
    {
        return $this->belongsToMany(Stream::class, 'form_stream');
    }

    public function subjects()
    {
        return $this->belongsToMany(Subject::class, 'form_subject')
            ->withPivot('stream_id', 'coefficient', 'type');
    }

    public function classSections()
    {
        return $this->hasMany(ClassSection::class);
    }

    public function feeStructures()
    {
        return $this->hasMany(FeeStructure::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('display_order');
    }

    public function scopeForCurrentLevel($query)
    {
        return $query->where('school_level', LevelContext::current());
    }
}
