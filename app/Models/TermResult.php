<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class TermResult extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'student_enrollment_id', 'term_id', 'total_weighted_score', 'total_coefficient',
        'term_average', 'overall_grade', 'class_rank', 'total_students', 'class_average',
        'highest_average', 'lowest_average', 'days_present', 'days_absent',
        'total_school_days', 'class_teacher_remark', 'principal_remark', 'conduct', 'discipline',
        'is_published', 'source', 'recorded_by', 'calculated_at', 'marks_changed_at', 'marks_changed_reason',
        'published_card', 'max_mark', 'pass_mark',
    ];

    /** Copied from the school's own report cards for a year before this system. */
    public function isRecorded(): bool
    {
        return $this->source === 'recorded';
    }

    /**
     * What this card is out of, and what passes, as it was calculated: a
     * school that changes to marks out of 100 does not rewrite the cards the
     * parents already hold.
     */
    public function outOf(): string
    {
        return SchoolSetting::writeMax($this->max_mark ?? SchoolSetting::current()?->max_mark);
    }

    public function passMark(): float
    {
        return (float) ($this->pass_mark ?? SchoolSetting::passMark());
    }

    protected function casts(): array
    {
        return [
            'max_mark' => 'decimal:1',
            'pass_mark' => 'decimal:1',
            'total_weighted_score' => 'decimal:2',
            'total_coefficient' => 'decimal:1',
            'term_average' => 'decimal:2',
            'class_average' => 'decimal:2',
            'highest_average' => 'decimal:2',
            'lowest_average' => 'decimal:2',
            'is_published' => 'boolean',
            'published_card' => 'array',
            'discipline' => 'array',
            'calculated_at' => 'datetime',
            'marks_changed_at' => 'datetime',
        ];
    }

    public function enrollment() { return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id'); }
    public function term() { return $this->belongsTo(Term::class); }
    public function subjectResults() { return $this->hasMany(SubjectTermResult::class); }

    /** What the class council decided for this result, once the council has concluded. */
    public function councilEntry()
    {
        return $this->hasOne(ClassCouncilEntry::class)
            ->whereHas('council', fn ($q) => $q->where('status', ClassCouncil::CONCLUDED));
    }

    /**
     * The sequences this card was calculated from, in order: a card already
     * printed does not lose a column because the calendar changed since
     * (round 4, A4). Not calculated yet: those of the form this term.
     *
     * @return \Illuminate\Support\Collection<int, Sequence>
     */
    public function cardSequences(): \Illuminate\Support\Collection
    {
        $ids = $this->subjectResults->flatMap(fn ($r) => array_keys((array) $r->sequence_scores))->unique();
        if ($ids->isEmpty()) {
            $ids = \Illuminate\Support\Facades\DB::table('form_sequence')
                ->where('form_id', $this->enrollment->classSection->form_id)->where('term_id', $this->term_id)
                ->distinct()->pluck('sequence_id');
        }

        return Sequence::whereIn('id', $ids)->orderBy('sequence_number')->orderBy('id')->get();
    }
}
