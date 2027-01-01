<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * A duty on classes that are not one's own: see App\Services\MarkDuties.
 */
class StaffDuty extends Model
{
    use BelongsToBranch;

    public const MARKS = 'marks';

    protected $fillable = ['branch_id', 'user_id', 'duty', 'form_id', 'class_section_id', 'subject_id', 'teacher_keeps_entry', 'created_by'];

    protected function casts(): array
    {
        return ['teacher_keeps_entry' => 'boolean'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function form()
    {
        return $this->belongsTo(Form::class);
    }

    public function classSection()
    {
        return $this->belongsTo(ClassSection::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    /** What it reaches, in words: "Form 2 — every class, every subject". */
    public function reaches(): string
    {
        $where = $this->classSection?->name ?? ($this->form ? __(':form — every class', ['form' => $this->form->name]) : '—');

        return $where.' · '.($this->subject?->name ?? __('every subject'));
    }
}
