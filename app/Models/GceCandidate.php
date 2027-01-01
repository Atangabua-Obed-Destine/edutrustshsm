<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * One entry for one GCE series: a pupil of the school, or an outside person
 * at a school that is an approved centre. Exactly one of the two, held by the
 * database as well as here.
 */
class GceCandidate extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id', 'gce_registration_session_id', 'student_id', 'gce_external_candidate_id', 'student_enrollment_id',
        'candidate_number', 'fee_amount', 'amount_paid', 'status', 'notes', 'registered_by',
        'o_level_equivalent', 'override_reason', 'override_by', 'withdrawn_reason', 'sent_to_board_at',
        'slip_received_on', 'certificate_received_on', 'collected_by', 'collected_on', 'collected_id_shown', 'handed_over_by',
    ];

    protected function casts(): array
    {
        return [
            'fee_amount' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'sent_to_board_at' => 'datetime',
            'slip_received_on' => 'date',
            'certificate_received_on' => 'date',
            'collected_on' => 'date',
        ];
    }

    public function registrationSession() { return $this->belongsTo(GceRegistrationSession::class, 'gce_registration_session_id'); }
    public function student() { return $this->belongsTo(Student::class); }
    public function external() { return $this->belongsTo(GceExternalCandidate::class, 'gce_external_candidate_id'); }
    public function enrollment() { return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id'); }
    public function registeredBy() { return $this->belongsTo(User::class, 'registered_by'); }
    public function feeLines() { return $this->hasMany(GceCandidateFeeLine::class)->orderBy('id'); }
    public function payments() { return $this->hasMany(GcePayment::class)->orderBy('payment_date')->orderBy('id'); }

    public function subjects()
    {
        return $this->belongsToMany(GceSubject::class, 'gce_candidate_subjects', 'gce_candidate_id', 'gce_subject_id')
            ->orderBy('code');
    }

    public function isExternal(): bool
    {
        return $this->gce_external_candidate_id !== null;
    }

    /** The pupil or the outside person, whichever this entry is for. */
    public function person(): Student|GceExternalCandidate|null
    {
        return $this->isExternal() ? $this->external : $this->student;
    }

    public function getPersonNameAttribute(): string
    {
        return (string) $this->person()?->full_name;
    }

    public function getBalanceAttribute(): float
    {
        return round((float) $this->fee_amount - (float) $this->amount_paid, 2);
    }

    public function isPaid(): bool
    {
        return $this->balance <= 0.005;
    }

    /** What this entry owes the Board, and the school's service charge, from its fee lines. */
    public function boardDue(): float
    {
        return round((float) $this->feeLines->where('for_board', true)->sum('amount'), 2);
    }

    public function serviceDue(): float
    {
        return round((float) $this->feeLines->where('for_board', false)->sum('amount'), 2);
    }
}
