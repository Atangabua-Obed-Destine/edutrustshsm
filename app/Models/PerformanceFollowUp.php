<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What the school decided to do about a finding of the Performance page: who
 * does it, by when, and what came of it (App\Services\Academic\FollowUps).
 */
class PerformanceFollowUp extends Model
{
    public const OPEN = 'open';

    public const DONE = 'done';

    public const DROPPED = 'dropped';

    /** What can be done, as the school says it. "send_back" returns the sheet to the teacher. */
    public const ACTIONS = [
        'talk' => 'Speak to the student',
        'parents' => 'Meet the parents',
        'support' => 'Extra lessons or support',
        'check' => 'Check the marks with the teacher',
        'send_back' => 'Send the marks back to the teacher',
        'visit' => 'Visit the class',
        'council' => 'Bring to the class council',
        'other' => 'Something else',
    ];

    protected $fillable = [
        'academic_session_id', 'term_id', 'sequence_id', 'about', 'kind',
        'student_id', 'class_section_id', 'subject_id', 'marks_submission_id',
        'action', 'reason', 'note', 'assigned_to', 'due_on',
        'status', 'outcome', 'closed_by', 'closed_at', 'created_by',
    ];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'closed_at' => 'datetime'];
    }

    public function student() { return $this->belongsTo(Student::class); }
    public function classSection() { return $this->belongsTo(ClassSection::class); }
    public function subject() { return $this->belongsTo(Subject::class); }
    public function sequence() { return $this->belongsTo(Sequence::class); }
    public function term() { return $this->belongsTo(Term::class); }
    public function assignee() { return $this->belongsTo(User::class, 'assigned_to'); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function closer() { return $this->belongsTo(User::class, 'closed_by'); }

    public function actionLabel(): string
    {
        return __(self::ACTIONS[$this->action] ?? $this->action);
    }

    /** "Ada Pupil", or "Mathematics, Form 1A, Sequence 2": what it is about. */
    public function aboutLabel(): string
    {
        return match ($this->about) {
            'student' => (string) $this->student?->full_name,
            'class' => (string) $this->classSection?->name,
            default => implode(', ', array_filter([$this->subject?->name, $this->classSection?->name, $this->about === 'sheet' ? $this->sequence?->name : null])),
        };
    }

    public function isLate(): bool
    {
        return $this->status === self::OPEN && $this->due_on && $this->due_on->lt(today());
    }
}
