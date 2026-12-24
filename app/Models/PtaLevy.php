<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PtaLevy extends Model
{
    use Auditable;
    use BelongsToBranch;

    protected $fillable = [
        'branch_id', 'academic_session_id', 'form_id',
        'amount', 'due_date', 'description',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'due_date' => 'date',
        ];
    }

    public function academicSession() { return $this->belongsTo(AcademicSession::class); }
    public function form() { return $this->belongsTo(Form::class); }
    public function payments() { return $this->hasMany(PtaLevyPayment::class); }

    /** The levy a pupil is asked for that year: their class's own, or else the one for every class. */
    public static function askedOf(StudentEnrollment $enrollment): ?self
    {
        $formId = $enrollment->classSection?->form_id;

        return static::where('academic_session_id', $enrollment->academic_session_id)
            ->where(fn ($q) => $q->where('form_id', $formId)->orWhereNull('form_id'))
            ->orderByRaw('form_id IS NULL ASC')
            ->orderBy('id')
            ->first();
    }

    /**
     * The pupils asked for it, once each: who is on the year's roll, in its
     * class. A levy for every class leaves out the classes with their own.
     */
    public function pupils(): Builder
    {
        $own = static::where('academic_session_id', $this->academic_session_id)->whereNotNull('form_id')->pluck('form_id');

        return StudentEnrollment::query()->onRoll($this->academic_session_id)
            ->whereHas('classSection', fn ($q) => $this->form_id
                ? $q->where('form_id', $this->form_id)
                : $q->whereNotIn('form_id', $own));
    }

    /** What was received from a pupil for it, or from everyone. */
    public function received(?int $studentId = null): float
    {
        return (float) $this->payments()->received()
            ->when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->sum('amount_paid');
    }

    public function leftFor(int $studentId): float
    {
        return max(0.0, round((float) $this->amount - $this->received($studentId), 2));
    }

    /** Its name on lists and receipts: "PTA Levy 2025/2026, Form 1". */
    public function title(): string
    {
        return trim(($this->description ?: __('PTA Levy')).' '.$this->academicSession?->name).', '.($this->form?->name ?? __('All forms'));
    }
}
