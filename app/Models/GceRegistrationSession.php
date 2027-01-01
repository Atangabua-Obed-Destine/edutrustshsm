<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * One GCE exam series: "June 2026, Ordinary Level".
 *
 * Subject-count rules and fees live here rather than in code, because the Board
 * changes them between series and a school should not need a deployment to
 * follow this year's rules.
 */
class GceRegistrationSession extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id', 'academic_session_id', 'name', 'level', 'exam_year',
        'centre_number', 'centre_name', 'opens_on', 'closes_on', 'min_subjects', 'max_subjects',
        'passes_for_single', 'o_passes_for_a_level', 'check_compulsory',
        'fee_per_subject', 'base_fee', 'practical_fee', 'g3_fee', 'service_charge_pupil', 'service_charge_external',
        'status',
    ];

    /**
     * What the Board's pages said (camgceb.org, read 2026-12-17, no year given):
     * offered when a series is made, always to be checked with the Board.
     */
    public const BOARD_DEFAULTS = [
        'o_level' => ['base_fee' => 8000, 'fee_per_subject' => 1000, 'practical_fee' => 5000, 'g3_fee' => 1000,
            'min_subjects' => 6, 'max_subjects' => 10, 'passes_for_single' => 4, 'o_passes_for_a_level' => 0, 'check_compulsory' => true],
        'a_level' => ['base_fee' => 9000, 'fee_per_subject' => 2000, 'practical_fee' => 5000, 'g3_fee' => 1000,
            'min_subjects' => 1, 'max_subjects' => 5, 'passes_for_single' => 0, 'o_passes_for_a_level' => 4, 'check_compulsory' => false],
    ];

    protected function casts(): array
    {
        return [
            'opens_on' => 'date',
            'closes_on' => 'date',
            'fee_per_subject' => 'decimal:2',
            'base_fee' => 'decimal:2',
            'practical_fee' => 'decimal:2',
            'g3_fee' => 'decimal:2',
            'service_charge_pupil' => 'decimal:2',
            'service_charge_external' => 'decimal:2',
            'check_compulsory' => 'boolean',
        ];
    }

    public function academicSession() { return $this->belongsTo(AcademicSession::class); }
    public function candidates() { return $this->hasMany(GceCandidate::class); }
    public function boardPayments() { return $this->hasMany(GceBoardPayment::class); }

    public function forms()
    {
        return $this->belongsToMany(Form::class, 'gce_session_form', 'gce_registration_session_id', 'form_id');
    }

    /** Whether entries may still be added or changed: open, and the closing date not passed. */
    public function isOpen(): bool
    {
        return $this->status === 'open' && ! $this->pastClosing();
    }

    public function pastClosing(): bool
    {
        return $this->closes_on !== null && now()->startOfDay()->gt($this->closes_on);
    }

    /** Days left before the closing date, when it is near (a week or less); null otherwise. */
    public function closingSoon(): ?int
    {
        if ($this->status !== 'open' || ! $this->closes_on || $this->pastClosing()) {
            return null;
        }
        $days = (int) now()->startOfDay()->diffInDays($this->closes_on, false);

        return $days <= 7 ? $days : null;
    }

    public function getLevelLabelAttribute(): string
    {
        return $this->level === 'a_level' ? __('Advanced Level') : __('Ordinary Level');
    }

    /** What a candidate owes for a given number of subjects. */
    public function feeFor(int $subjectCount): float
    {
        return round((float) $this->base_fee + ((float) $this->fee_per_subject * $subjectCount), 2);
    }
}
