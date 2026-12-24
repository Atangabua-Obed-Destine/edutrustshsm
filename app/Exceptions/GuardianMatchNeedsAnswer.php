<?php

namespace App\Exceptions;

use App\Models\Guardian;
use RuntimeException;

/**
 * A new pupil's parent shares a phone number with a family already on file.
 * Two families can give the same number (a shared phone, a relative), so the
 * person registering is asked "same family as …?" rather than the families
 * being merged without a word (paxhitestbed round 4, U6).
 */
class GuardianMatchNeedsAnswer extends RuntimeException
{
    public function __construct(public readonly Guardian $guardian)
    {
        parent::__construct(__('A parent\'s phone number is already on file for another family.'));
    }

    /** What the registration form shows: the family and its children. */
    public function question(): array
    {
        return [
            'id' => $this->guardian->id,
            'name' => $this->guardian->guardian_name ?: ($this->guardian->father_name ?: $this->guardian->mother_name ?: __('Family #:id', ['id' => $this->guardian->id])),
            'children' => $this->guardian->students()->get()->map(fn ($s) => $s->full_name.' ('.$s->student_id.')')->all(),
        ];
    }
}
