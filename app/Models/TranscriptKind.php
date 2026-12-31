<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * One transcript as a school gives it out (App\Services\Academic\Transcript).
 *
 * Nothing here is fixed by the system: an English-speaking grammar school has
 * an O Level and an A Level one, a French-speaking one a relevé de notes per
 * cycle, a technical or commercial school one for TVEE or the CAP. Only the
 * school knows its exams' names and what it calls a series.
 */
class TranscriptKind extends Model
{
    use Auditable, BelongsToBranch;

    /** Names a school may start from; it can type any other. */
    public const EXAMS = [
        'First School Leaving Certificate (FSLC)', 'CEP',
        'GCE Ordinary Level', 'GCE Advanced Level',
        'GCE TVEE Intermediate Level', 'GCE TVEE Advanced Level',
        'BEPC', 'Probatoire', 'Baccalauréat',
        'CAP', 'Probatoire technique', 'Baccalauréat technique', 'Brevet de Technicien (BT)',
    ];

    public const LANGUAGES = ['en', 'fr'];

    protected $fillable = ['branch_id', 'name', 'exam_name', 'series_label', 'language', 'form_ids', 'footer_note', 'layout', 'is_active'];

    protected function casts(): array
    {
        return ['form_ids' => 'array', 'layout' => 'array', 'is_active' => 'boolean'];
    }

    /** @return Collection<int, Form> the classes that count, in the school's order */
    public function forms(): Collection
    {
        return Form::whereIn('id', $this->form_ids ?? [])->orderBy('display_order')->get();
    }

    /** How it is arranged: its own, else as it starts (App\Support\CardLayout). */
    public function arrangement(): array
    {
        return \App\Support\CardLayout::clean('transcript', is_array($this->layout) ? $this->layout : \App\Support\CardLayout::original('transcript'));
    }

    public function covers(?int $formId): bool
    {
        return $formId !== null && in_array($formId, array_map('intval', $this->form_ids ?? []), true);
    }
}
