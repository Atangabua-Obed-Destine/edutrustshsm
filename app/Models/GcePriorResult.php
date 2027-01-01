<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An earlier GCE result: of an outside candidate or of a pupil who sat before. */
class GcePriorResult extends Model
{
    /** Grades that count as a pass. */
    public const PASSES = ['o_level' => ['A', 'B', 'C'], 'a_level' => ['A', 'B', 'C', 'D', 'E']];

    protected $fillable = ['gce_external_candidate_id', 'student_id', 'exam_year', 'level', 'subject', 'grade'];

    public function isPass(): bool
    {
        return in_array(strtoupper(trim($this->grade)), self::PASSES[$this->level] ?? [], true);
    }
}
