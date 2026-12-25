<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One lesson of a member of staff paid by the hour: was it given? Unlike the
 * daily staff register, this one is pay: it fills in the hours of a payslip,
 * which are then checked against the signed claim form.
 */
class StaffHourlyAttendance extends Model
{
    use Auditable;

    /** The word for each status; HALF is a lesson that ran for part of its time. */
    public const STATUSES = [
        'present' => 'Present',
        'half' => 'Half the lesson',
        'absent' => 'Absent',
        'leave' => 'Leave',
        'holiday' => 'Holiday',
    ];

    /** How much of the lesson is paid. */
    private const SHARE = ['present' => 1.0, 'half' => 0.5];

    /** The statuses that are paid. */
    public const PAID = ['present', 'half'];

    protected $fillable = [
        'user_id', 'academic_session_id', 'subject_id', 'class_section_id', 'date', 'start_time', 'end_time', 'status', 'note', 'recorded_by',
    ];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function classSection()
    {
        return $this->belongsTo(ClassSection::class);
    }

    /** @param  string  $month  "2026-11" */
    public function scopeForMonth($query, string $month)
    {
        $start = Carbon::parse($month.'-01');

        return $query->whereDate('date', '>=', $start->toDateString())->whereDate('date', '<=', $start->copy()->endOfMonth()->toDateString());
    }

    public function share(): float
    {
        return self::SHARE[$this->status] ?? 0.0;
    }

    /** Is the length of the lesson known? */
    public function hasTimes(): bool
    {
        return $this->start_time && $this->end_time && strtotime($this->end_time) > strtotime($this->start_time);
    }

    /** The minutes paid. */
    public function paidMinutes(): float
    {
        return $this->hasTimes() ? (strtotime($this->end_time) - strtotime($this->start_time)) / 60 * $this->share() : 0.0;
    }

    /**
     * Another paid lesson of the same person on that day that starts at a
     * different time and runs over these times. Lessons that start together
     * are two classes taken as one, which lessons() already pays once.
     */
    public static function overlapping(int $userId, Carbon $date, ?string $start, ?string $end, ?int $exceptId = null): ?self
    {
        $at = fn ($time) => substr((string) $time, 0, 5);
        if (! $start || ! $end) {
            return null;
        }

        return self::with('user')->where('user_id', $userId)->whereDate('date', $date)->whereIn('status', self::PAID)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->whereNotNull('start_time')->whereNotNull('end_time')->orderBy('start_time')->get()
            ->first(fn (self $r) => $at($r->start_time) !== $at($start) && $at($r->start_time) < $at($end) && $at($start) < $at($r->end_time));
    }

    /**
     * One record per lesson: nobody teaches two classes at the same minute, so
     * two classes taken together (two streams for English, say) are one lesson
     * paid once. The record that pays most stands for it.
     *
     * @param  Collection<int, self>  $records
     * @return Collection<int, self>
     */
    public static function lessons(Collection $records): Collection
    {
        return $records
            ->groupBy(fn (self $r) => $r->start_time
                ? $r->user_id.'|'.$r->date->toDateString().'|'.substr($r->start_time, 0, 5)
                : 'record '.$r->id)
            ->map(fn (Collection $same) => $same->sortBy([
                fn ($a, $b) => $b->paidMinutes() <=> $a->paidMinutes(),
                fn ($a, $b) => $b->share() <=> $a->share(),
                fn ($a, $b) => $a->id <=> $b->id,
            ])->first())
            ->values();
    }
}
