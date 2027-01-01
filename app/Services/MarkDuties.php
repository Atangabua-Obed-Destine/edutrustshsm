<?php

namespace App\Services;

use App\Models\ClassSection;
use App\Models\StaffDuty;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Marks typed by someone who does not teach the subject, as on paxhitestbed
 * (StaffDuties): some schools have the office collect the paper mark sheets
 * from the teachers and type them in.
 *
 * A teacher types the marks of what they teach (TeachingScope). A duty ADDS
 * classes for typing marks: a whole class level, one class, all subjects or
 * one. It never takes a teacher's own classes away, and it opens nothing but
 * the mark sheets: someone given it sees the extra classes there and nowhere
 * else.
 *
 * Where the duty says the office types them alone, the subject teacher still
 * sees the sheet but cannot type on it, so two people do not type one sheet.
 * Who may approve, publish or correct is untouched: the typist's marks are
 * theirs for "someone else approves them" (MarksWorkflowService::isOwnSheet).
 */
class MarkDuties
{
    /** The permission the duty stands for on the mark sheets' routes, beside marks-entry.view and .enter. */
    public const ABILITY = 'marks-entry.duty';

    /** @var array<int, Collection<int, StaffDuty>> */
    private array $rows = [];

    private ?Collection $locks = null;

    public function __construct(private TeachingScope $scope) {}

    /** @return Collection<int, StaffDuty> */
    public function of(?User $user): Collection
    {
        if (! $user) {
            return collect();
        }

        return $this->rows[$user->id] ??= StaffDuty::where('user_id', $user->id)->where('duty', StaffDuty::MARKS)->get();
    }

    public function holds(?User $user): bool
    {
        return $this->of($user)->isNotEmpty();
    }

    /**
     * Whether what this person sees on the mark sheets is narrowed: a teacher
     * to their classes, and someone who types marks only by a duty to it.
     */
    public function restricted(?User $user): bool
    {
        return $this->scope->restricted($user) || ($user !== null && ! $user->can('marks-entry.view') && $this->holds($user));
    }

    public function covers(?User $user, int $sectionId, int $subjectId): bool
    {
        $section = $this->section($sectionId);

        return $section !== null && $this->of($user)->contains(fn (StaffDuty $d) => $this->reaches($d, $section, $subjectId));
    }

    /** @return array<int, int> the classes a duty reaches */
    public function dutySectionIds(?User $user): array
    {
        $duties = $this->of($user);
        if ($duties->isEmpty()) {
            return [];
        }

        return ClassSection::where('is_active', true)
            ->where(fn ($q) => $q->whereIn('id', $duties->pluck('class_section_id')->filter()->all() ?: [0])
                ->orWhereIn('form_id', $duties->whereNull('class_section_id')->pluck('form_id')->filter()->all() ?: [0]))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return array<int, int> the classes whose mark sheets this person opens */
    public function sectionIds(?User $user): array
    {
        return array_values(array_unique(array_merge($this->scope->restricted($user) ? $this->scope->sectionIds($user) : [], $this->dutySectionIds($user))));
    }

    /** @return array<int, int> the subjects whose sheets this person opens in a class */
    public function subjectIdsIn(?User $user, int $sectionId): array
    {
        $own = $this->scope->restricted($user) ? $this->scope->subjectIdsIn($user, $sectionId) : [];
        $section = $this->section($sectionId);
        $duty = [];
        foreach ($section ? $this->of($user) : [] as $d) {
            if (! $this->reachesClass($d, $section)) {
                continue;
            }
            $duty = array_merge($duty, $d->subject_id
                ? [(int) $d->subject_id]
                : DB::table('form_subject')->where('form_id', $section->form_id)->pluck('subject_id')->map(fn ($v) => (int) $v)->all());
        }

        return array_values(array_unique(array_merge($own, $duty)));
    }

    /** @return array<int, int> */
    public function subjectIdsAnywhere(?User $user): array
    {
        return collect($this->sectionIds($user))->flatMap(fn ($id) => $this->subjectIdsIn($user, $id))->unique()->values()->all();
    }

    public function scopeSections($query, ?User $user)
    {
        return $this->restricted($user) ? $query->whereIn('class_sections.id', $this->sectionIds($user) ?: [0]) : $query;
    }

    public function scopeForms($query, ?User $user)
    {
        if (! $this->restricted($user)) {
            return $query;
        }
        $formIds = ClassSection::whereIn('id', $this->sectionIds($user) ?: [0])->pluck('form_id')->unique()->all();

        return $query->whereIn('forms.id', $formIds ?: [0]);
    }

    /** May this person open this sheet? */
    public function mayOpen(?User $user, int $sectionId, int $subjectId): bool
    {
        return ! $this->restricted($user) || in_array($subjectId, $this->subjectIdsIn($user, $sectionId), true);
    }

    /**
     * May this person type on it? Not the subject teacher where the office
     * types the marks alone; whoever the duty names, or who may mark every
     * class, may.
     */
    public function mayType(?User $user, int $sectionId, int $subjectId): bool
    {
        if (! $this->mayOpen($user, $sectionId, $subjectId)) {
            return false;
        }
        $lock = $this->lockedBy($sectionId, $subjectId);

        return ! $lock || ! $this->restricted($user) || $this->covers($user, $sectionId, $subjectId);
    }

    /** Who types this sheet alone, when the subject teacher may not; else null. */
    public function lockedBy(int $sectionId, int $subjectId): ?User
    {
        $section = $this->section($sectionId);
        if (! $section) {
            return null;
        }
        $this->locks ??= StaffDuty::with('user')->where('duty', StaffDuty::MARKS)->where('teacher_keeps_entry', false)->get();

        return $this->locks->first(fn (StaffDuty $d) => $this->reaches($d, $section, $subjectId))?->user;
    }

    /** The one who teaches a subject in a class this year, for a sheet the office opens. */
    public function teacherOf(int $sectionId, int $subjectId): ?int
    {
        $session = \App\Models\AcademicSession::current();
        $id = $session ? \App\Models\TeacherSubjectAssignment::where('academic_session_id', $session->id)
            ->where('class_section_id', $sectionId)->where('subject_id', $subjectId)->value('user_id') : null;
        if (! $id) {
            $section = $this->section($sectionId);
            $id = $section && $section->form?->school_level === 'nursery_primary' ? $section->class_teacher_id : null;
        }

        return $id ? (int) $id : null;
    }

    public function forget(): void
    {
        $this->rows = [];
        $this->locks = null;
        $this->sections = [];
    }

    /** @var array<int, ClassSection|null> */
    private array $sections = [];

    private function section(int $id): ?ClassSection
    {
        return array_key_exists($id, $this->sections) ? $this->sections[$id] : ($this->sections[$id] = ClassSection::with('form')->find($id));
    }

    private function reachesClass(StaffDuty $d, ClassSection $section): bool
    {
        return $d->class_section_id ? (int) $d->class_section_id === (int) $section->id : (int) $d->form_id === (int) $section->form_id;
    }

    private function reaches(StaffDuty $d, ClassSection $section, int $subjectId): bool
    {
        return $this->reachesClass($d, $section) && (! $d->subject_id || (int) $d->subject_id === $subjectId);
    }
}
