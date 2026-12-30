<?php

namespace App\Services\Academic;

use App\Models\AcademicSession;
use App\Models\ClassSection;
use App\Models\Mark;
use App\Models\MarkCorrection;
use App\Models\MarksSubmission;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\TeacherSubjectAssignment;
use App\Models\Term;
use App\Models\User;
use App\Services\NurseryAssessmentService;
use App\Services\TeachingScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How the marks of a term, or of one sequence, come out: per student, per
 * subject in each class, per class, per teacher, boys and girls.
 *
 * Read from the marks themselves at every stage, not from published results,
 * so the school sees what is wrong while it can still be put right. A term is
 * averaged as the report card averages it: each sequence by its weight, an
 * absence as 0 once the student sat another sequence, the subjects by their
 * coefficient.
 *
 * Nursery classes are rated by competence and have no marks: they are left out
 * and named, so nobody reads their absence as a gap.
 *
 * Behaviour of paxhitestbed's Performance page, for Forms, classes and
 * sequences instead of programmes, courses and semesters.
 */
class Performance
{
    /** Marks a class needs in a subject before its figures say anything. */
    public const ENOUGH = 5;

    /** Subjects a student needs with a mark before being ranked. */
    public const RANK_SUBJECTS = 3;

    public ?AcademicSession $session;

    public float $passMark;

    /** What a mark is out of: 20 in most schools. */
    public float $max;

    /** A teacher who sees only the classes they teach. */
    public bool $mine;

    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(
        public Term $term,
        public ?Sequence $sequence = null,
        public ?int $formId = null,
        public ?int $classSectionId = null,
        public ?User $user = null,
    ) {
        $this->session = AcademicSession::current();
        $this->passMark = SchoolSetting::passMark();
        $this->max = (float) (SchoolSetting::current()?->max_mark ?: 20);
        $this->mine = app(TeachingScope::class)->restricted($user);
    }

    /** A gap stated on a mark out of 20, on the school's own scale. */
    public function points(float $outOf20): float
    {
        return round($outOf20 * $this->max / 20, 2);
    }

    /** "First Term", or "First Term, Sequence 2", with the class when one is chosen. */
    public function scopeLine(): string
    {
        $parts = [$this->term->name];
        if ($this->sequence) {
            $parts[] = $this->sequence->name;
        }
        if ($this->classSectionId) {
            $parts[] = $this->allSections()->first()?->name;
        } elseif ($this->formId) {
            $parts[] = $this->allSections()->first()?->form?->name;
        }

        return implode(', ', array_filter($parts));
    }

    private function memo(string $key, \Closure $make): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $make();
        }

        return $this->memo[$key];
    }

    /** A whereIn over many ids, in pieces a database accepts. */
    private function inPieces(array $ids, \Closure $query): Collection
    {
        return collect(array_values(array_unique($ids)))->chunk(800)->flatMap(fn ($ids) => $query($ids->values()->all()));
    }

    // ------------------------------------------------------------ what is read

    /** The classes in scope, nursery ones included. */
    public function allSections(): Collection
    {
        return $this->memo('allSections', fn () => app(TeachingScope::class)->scopeSections(
            ClassSection::query()->with('form')->where('class_sections.is_active', true)
                ->whereHas('form', fn ($q) => $q->forCurrentLevel())
                ->when($this->classSectionId, fn ($q) => $q->where('class_sections.id', $this->classSectionId))
                ->when($this->formId && ! $this->classSectionId, fn ($q) => $q->where('class_sections.form_id', $this->formId)),
            $this->user
        )->get()->sortBy(fn ($s) => sprintf('%05d %s', $s->form?->display_order ?? 0, $s->name))->values());
    }

    /** The classes with marks: all but nursery. */
    public function sections(): Collection
    {
        return $this->memo('sections', fn () => $this->allSections()->reject(fn ($s) => NurseryAssessmentService::isNursery($s->form))->values());
    }

    /** Nursery classes in scope, rated by competence, so not in these figures. */
    public function nurserySections(): Collection
    {
        return $this->allSections()->filter(fn ($s) => NurseryAssessmentService::isNursery($s->form))->values();
    }

    /** Every sequence the term runs in these classes. */
    public function termSequences(): Collection
    {
        return $this->memo('termSequences', fn () => Sequence::forTerm($this->term->id, $this->sections()->pluck('form_id')->unique()->values()->all() ?: [0]));
    }

    /** The sequences looked at: the one chosen, or the whole term. */
    public function sequences(): Collection
    {
        return $this->sequence ? collect([$this->sequence]) : $this->termSequences();
    }

    /**
     * What a teacher sees of a class: the subjects they teach in it, and all
     * of them in a primary class they are the class teacher of.
     *
     * @return array<int, int>
     */
    public function mySubjects(int $sectionId): array
    {
        return $this->memo('mine:'.$sectionId, fn () => app(TeachingScope::class)->subjectIdsIn($this->user, $sectionId));
    }

    /** @return Collection<int, StudentEnrollment> keyed by id */
    public function enrollments(): Collection
    {
        return $this->memo('enrollments', fn () => $this->sections()->isEmpty() ? collect() : StudentEnrollment::query()
            ->inTerm($this->term, $this->session?->id)
            ->whereIn('student_enrollments.class_section_id', $this->sections()->pluck('id'))
            ->with('student:id,first_name,other_names,last_name,student_id,gender')
            ->get()->keyBy('id'));
    }

    /** @return array<int, array<int, float>> enrolment => subject => coefficient: what each student takes */
    public function takes(): array
    {
        return $this->memo('takes', function () {
            $takes = [];
            $rows = $this->inPieces($this->enrollments()->keys()->all(), fn ($ids) => DB::table('student_subjects')
                ->whereIn('student_enrollment_id', $ids)->get(['student_enrollment_id', 'subject_id', 'coefficient']));
            foreach ($rows as $r) {
                $takes[(int) $r->student_enrollment_id][(int) $r->subject_id] = (float) ($r->coefficient ?: 1);
            }

            return $takes;
        });
    }

    /** @return Collection<int, object> the marks of the period, plain rows */
    public function marks(): Collection
    {
        return $this->memo('marks', function () {
            $sequenceIds = $this->sequences()->pluck('id')->all();
            if ($sequenceIds === [] || $this->enrollments()->isEmpty()) {
                return collect();
            }

            return $this->inPieces($this->enrollments()->keys()->all(), fn ($ids) => Mark::query()
                ->whereIn('sequence_id', $sequenceIds)->whereIn('student_enrollment_id', $ids)
                ->toBase()->get(['id', 'student_enrollment_id', 'subject_id', 'sequence_id', 'score', 'is_absent', 'status', 'submitted_at']))
                ->map(function ($m) {
                    $m->score = $m->score === null ? null : (float) $m->score;
                    $m->is_absent = (bool) $m->is_absent;

                    return $m;
                })->values();
        });
    }

    /** @return Collection<string, MarksSubmission> keyed "section:subject:sequence" */
    public function submissions(): Collection
    {
        return $this->memo('submissions', fn () => MarksSubmission::query()->forSession($this->session?->id)
            ->whereIn('class_section_id', $this->sections()->pluck('id')->all() ?: [0])
            ->whereIn('sequence_id', $this->sequences()->pluck('id')->all() ?: [0])
            ->get()->keyBy(fn ($s) => $s->class_section_id.':'.$s->subject_id.':'.$s->sequence_id));
    }

    /** @return Collection<int, Subject> keyed by id */
    public function subjectNames(): Collection
    {
        return $this->memo('subjectNames', fn () => Subject::query()->get(['id', 'name', 'code'])->keyBy('id'));
    }

    /**
     * Who teaches each subject in each class: the year's assignment; at
     * primary, the class teacher otherwise; failing both, who sent the sheet.
     *
     * @return array<string, array{id: int, name: string}|null> keyed "section:subject"
     */
    public function teachersOf(): array
    {
        return $this->memo('teachersOf', function () {
            $sections = $this->sections()->keyBy('id');
            $assigned = $this->session ? TeacherSubjectAssignment::query()->where('academic_session_id', $this->session->id)
                ->whereIn('class_section_id', $sections->keys()->all() ?: [0])->get() : collect();
            $sent = $this->submissions()->filter(fn ($s) => $s->teacher_id)->mapWithKeys(fn ($s) => [$s->class_section_id.':'.$s->subject_id => (int) $s->teacher_id]);
            $classTeachers = $sections->filter(fn ($s) => $s->class_teacher_id && $s->form?->school_level === 'nursery_primary')->map(fn ($s) => (int) $s->class_teacher_id);
            $ids = $assigned->pluck('user_id')->merge($sent->values())->merge($classTeachers->values())->unique()->all();
            $users = User::query()->whereIn('id', $ids ?: [0])->get()->keyBy('id');

            $who = [];
            foreach ($assigned as $a) {
                $who[$a->class_section_id.':'.$a->subject_id] = (int) $a->user_id;
            }
            $teachers = [];
            foreach ($this->rows()->groupBy(fn ($r) => $r->section.':'.$r->subject)->keys() as $key) {
                [$section] = explode(':', $key);
                $id = $who[$key] ?? $classTeachers[(int) $section] ?? $sent[$key] ?? null;
                $teachers[$key] = $id && $users->has($id) ? ['id' => $id, 'name' => $users[$id]->full_name] : null;
            }

            return $teachers;
        });
    }

    // ------------------------------------------------------------ the figures

    /**
     * One line per student per subject they take: the mark of the sequence,
     * or the term's average of the sequences.
     *
     * @return Collection<int, object{key: string, enrollment: int, student: int, name: string, sex: ?string, section: int, subject: int, coef: float, mark: ?float, absent: bool, passed: ?bool}>
     */
    public function rows(): Collection
    {
        return $this->memo('rows', function () {
            $byStudent = $this->marks()->groupBy('student_enrollment_id');
            $weights = $this->sequences()->mapWithKeys(fn ($s) => [$s->id => (float) ($s->weight ?: 1)]);
            $rows = collect();

            foreach ($this->enrollments() as $e) {
                $own = ($byStudent[$e->id] ?? collect())->groupBy('subject_id');
                $subjects = array_keys($this->takes()[$e->id] ?? []);
                foreach ($own->keys() as $s) {
                    if (! in_array((int) $s, $subjects, true)) {
                        $subjects[] = (int) $s;
                    }
                }
                foreach ($subjects as $subjectId) {
                    if ($this->mine && ! in_array((int) $subjectId, $this->mySubjects((int) $e->class_section_id), true)) {
                        continue;
                    }
                    $marks = $own[$subjectId] ?? collect();
                    $sum = $weight = 0.0;
                    $sat = $absentSome = false;
                    foreach ($marks as $m) {
                        $w = $weights[$m->sequence_id] ?? 1.0;
                        if ($m->is_absent) {
                            $absentSome = true;
                            $weight += $w;
                        } elseif ($m->score !== null) {
                            $sat = true;
                            $sum += $m->score * $w;
                            $weight += $w;
                        }
                    }
                    $mark = $sat && $weight > 0 ? round($sum / $weight, 2) : null;
                    $rows->push((object) [
                        'key' => $e->id.':'.$subjectId,
                        'enrollment' => $e->id,
                        'student' => (int) $e->student_id,
                        'name' => (string) $e->student?->full_name,
                        'sex' => $e->student?->gender,
                        'section' => (int) $e->class_section_id,
                        'subject' => (int) $subjectId,
                        'coef' => $this->takes()[$e->id][$subjectId] ?? 1.0,
                        'mark' => $mark,
                        'absent' => ! $sat && $absentSome,
                        'passed' => $mark === null ? null : $mark >= $this->passMark,
                    ]);
                }
            }

            return $rows;
        });
    }

    /**
     * Each student: average (by coefficient), subjects failed, place in class,
     * and the change since the sequence or term before.
     *
     * @return Collection<int, object> keyed by enrolment id
     */
    public function students(): Collection
    {
        return $this->memo('students', function () {
            $sections = $this->sections()->keyBy('id');
            $names = $this->subjectNames();
            $students = $this->rows()->groupBy('enrollment')->map(function (Collection $own, $enrollmentId) use ($sections, $names) {
                $e = $this->enrollments()[$enrollmentId];
                $marked = $own->whereNotNull('mark');
                $coef = $marked->sum('coef');
                $failed = $marked->where('passed', false);

                return (object) [
                    'key' => (int) $enrollmentId,
                    'id' => (int) $e->student_id,
                    'name' => (string) $e->student?->full_name,
                    'matricule' => $e->student?->student_id,
                    'sex' => $e->student?->gender,
                    'section' => (int) $e->class_section_id,
                    'section_name' => $sections[$e->class_section_id]?->name,
                    'avg' => $coef > 0 ? round($marked->sum(fn ($r) => $r->mark * $r->coef) / $coef, 2) : null,
                    'in' => $marked->count(),
                    'takes' => $own->count(),
                    'failed' => $failed->count(),
                    'failed_names' => $failed->map(fn ($r) => $names[$r->subject]?->name ?? '?')->values()->all(),
                    'absent' => $own->where('absent', true)->count(),
                    'rank' => null, 'of' => null, 'before' => null, 'change' => null,
                ];
            });

            // A place in the class, among those with enough subjects marked; equal averages share it.
            foreach ($students->groupBy('section') as $class) {
                $ranked = $class->filter(fn ($s) => $s->avg !== null && $s->in >= min(self::RANK_SUBJECTS, max(1, $class->max('in'))))->sortByDesc('avg')->values();
                $place = 0;
                $last = null;
                foreach ($ranked as $i => $s) {
                    $place = $s->avg === $last ? $place : $i + 1;
                    $last = $s->avg;
                    $s->rank = $place;
                    $s->of = $ranked->count();
                }
            }

            $before = $this->averagesBefore($students->pluck('id')->all());
            foreach ($students as $s) {
                if ($s->avg !== null && isset($before[$s->id])) {
                    $s->before = $before[$s->id];
                    $s->change = round($s->avg - $before[$s->id], 2);
                }
            }

            return $students->sortBy(fn ($s) => [$s->section_name, $s->rank ?? PHP_INT_MAX, $s->name])->values()->keyBy('key');
        });
    }

    /** "Sequence 1" or "Second Term": what the change is measured against. */
    public function beforeLabel(): ?string
    {
        return $this->previous()['label'];
    }

    /** @return array{label: ?string, sequences: array<int, int>} */
    private function previous(): array
    {
        return $this->memo('previous', function () {
            $previousTerm = Term::query()->where('term_number', $this->term->term_number - 1)->first();
            if ($this->sequence) {
                $earlier = $this->termSequences()->takeUntil(fn ($s) => $s->id === $this->sequence->id)->last();
                if ($earlier) {
                    return ['label' => $earlier->name, 'sequences' => [$earlier->id]];
                }
                $last = $previousTerm ? Sequence::forTerm($previousTerm->id, $this->sections()->pluck('form_id')->unique()->values()->all() ?: [0])->last() : null;

                return ['label' => $last?->name, 'sequences' => $last ? [$last->id] : []];
            }
            if (! $previousTerm) {
                return ['label' => null, 'sequences' => []];
            }

            return ['label' => $previousTerm->name, 'sequences' => Sequence::forTerm($previousTerm->id, $this->sections()->pluck('form_id')->unique()->values()->all() ?: [0])->pluck('id')->all()];
        });
    }

    /**
     * Each student's average in the period before, worked out the same way.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, float> student id => average
     */
    private function averagesBefore(array $studentIds): array
    {
        $sequenceIds = $this->previous()['sequences'];
        if ($sequenceIds === [] || $studentIds === [] || ! $this->session) {
            return [];
        }
        $weights = Sequence::query()->whereIn('id', $sequenceIds)->pluck('weight', 'id')->map(fn ($w) => (float) ($w ?: 1));
        $marks = $this->inPieces($studentIds, fn ($ids) => DB::table('marks')
            ->join('student_enrollments', 'student_enrollments.id', '=', 'marks.student_enrollment_id')
            ->leftJoin('student_subjects', fn ($j) => $j->on('student_subjects.student_enrollment_id', '=', 'marks.student_enrollment_id')->on('student_subjects.subject_id', '=', 'marks.subject_id'))
            ->where('student_enrollments.academic_session_id', $this->session->id)
            ->whereIn('student_enrollments.student_id', $ids)
            ->whereIn('marks.sequence_id', $sequenceIds)
            ->where('marks.is_absent', false)->whereNotNull('marks.score')
            ->get(['student_enrollments.student_id', 'marks.subject_id', 'marks.sequence_id', 'marks.score', 'student_subjects.coefficient']));

        $averages = [];
        foreach ($marks->groupBy('student_id') as $studentId => $own) {
            $sum = $coef = 0.0;
            foreach ($own->groupBy('subject_id') as $subject) {
                $w = $subject->sum(fn ($m) => $weights[$m->sequence_id] ?? 1);
                $mark = $subject->sum(fn ($m) => (float) $m->score * ($weights[$m->sequence_id] ?? 1)) / max($w, 0.0001);
                $c = (float) ($subject->first()->coefficient ?: 1);
                $sum += $mark * $c;
                $coef += $c;
            }
            if ($coef > 0) {
                $averages[(int) $studentId] = round($sum / $coef, 2);
            }
        }

        return $averages;
    }

    /**
     * Each subject in each class over the period: how many marks, the average,
     * the pass rate, how far it sits from the same students' other subjects,
     * boys and girls, and the average of each sequence.
     *
     * @return Collection<int, object> keyed "section:subject"
     */
    public function subjects(): Collection
    {
        return $this->memo('subjects', function () {
            $sections = $this->sections()->keyBy('id');
            $names = $this->subjectNames();
            $teachers = $this->teachersOf();
            $totals = $this->rows()->whereNotNull('mark')->groupBy('enrollment')
                ->map(fn ($own) => ['sum' => $own->sum(fn ($r) => $r->mark * $r->coef), 'coef' => $own->sum('coef')]);
            $bySequence = $this->marks()->where('is_absent', false)->whereNotNull('score')
                ->groupBy(fn ($m) => $this->enrollments()[$m->student_enrollment_id]->class_section_id.':'.$m->subject_id);

            return $this->rows()->groupBy(fn ($r) => $r->section.':'.$r->subject)->map(function (Collection $rows, $key) use ($sections, $names, $teachers, $totals, $bySequence) {
                [$sectionId, $subjectId] = array_map('intval', explode(':', $key));
                $marked = $rows->whereNotNull('mark');
                $marks = $marked->pluck('mark');
                // Against the same student's other subjects.
                $against = $marked->map(function ($r) use ($totals) {
                    $t = $totals[$r->enrollment] ?? null;
                    $otherCoef = $t ? $t['coef'] - $r->coef : 0;
                    if ($otherCoef <= 0) {
                        return null;
                    }

                    return $r->mark - ($t['sum'] - $r->mark * $r->coef) / $otherCoef;
                })->filter(fn ($d) => $d !== null);
                $sex = fn (string $g) => ['n' => $marked->where('sex', $g)->count(), 'avg' => $marked->where('sex', $g)->isNotEmpty() ? round($marked->where('sex', $g)->avg('mark'), 2) : null];
                $statuses = $this->sequences()->mapWithKeys(fn ($q) => [$q->id => $this->submissions()->get($key.':'.$q->id)?->status ?? 'none'])->all();

                return (object) [
                    'key' => $key,
                    'section' => $sectionId,
                    'section_name' => $sections[$sectionId]?->name,
                    'form_id' => $sections[$sectionId]?->form_id,
                    'subject' => $subjectId,
                    'subject_name' => $names[$subjectId]?->name ?? '?',
                    'code' => $names[$subjectId]?->code,
                    'teacher' => $teachers[$key] ?? null,
                    'expected' => $rows->count(),
                    'n' => $marked->count(),
                    'missing' => $rows->whereNull('mark')->where('absent', false)->values(),
                    'absent' => $rows->where('absent', true)->count(),
                    'avg' => $marks->isNotEmpty() ? round($marks->avg(), 2) : null,
                    'rate' => $marks->isNotEmpty() ? round($marked->where('passed', true)->count() / $marks->count() * 100, 1) : null,
                    'failed' => $marked->where('passed', false)->count(),
                    'high' => $marks->max(),
                    'low' => $marks->min(),
                    'against' => $against->count() >= min(self::ENOUGH, max(1, $marked->count())) && $against->isNotEmpty() ? round($against->avg(), 2) : null,
                    'm' => $sex('male'),
                    'f' => $sex('female'),
                    'statuses' => $statuses,
                    'sequence_avgs' => $this->termSequences()->mapWithKeys(fn ($q) => [$q->id => ($v = ($bySequence[$key] ?? collect())->where('sequence_id', $q->id)->pluck('score'))->isNotEmpty() ? round($v->avg(), 2) : null])->all(),
                ];
            })->sortBy(fn ($c) => [$c->section_name, $c->subject_name]);
        });
    }

    /** Each subject over every class in scope. */
    public function subjectTotals(): Collection
    {
        return $this->subjects()->groupBy('subject')->map(function (Collection $classes) {
            $n = $classes->sum('n');
            $first = $classes->first();
            $withAgainst = $classes->whereNotNull('against');

            return (object) [
                'subject' => $first->subject, 'subject_name' => $first->subject_name, 'code' => $first->code,
                'classes' => $classes->count(), 'n' => $n, 'expected' => $classes->sum('expected'),
                'avg' => $n > 0 ? round($classes->sum(fn ($c) => ($c->avg ?? 0) * $c->n) / $n, 2) : null,
                'rate' => $n > 0 ? round(($n - $classes->sum('failed')) / $n * 100, 1) : null,
                'against' => $withAgainst->sum('n') > 0 ? round($withAgainst->sum(fn ($c) => $c->against * $c->n) / $withAgainst->sum('n'), 2) : null,
            ];
        })->sortBy(fn ($s) => $s->avg ?? PHP_INT_MAX)->values();
    }

    /** Each class: average of its students, pass rate, boys and girls, the best. */
    public function classes(): Collection
    {
        $sections = $this->sections()->keyBy('id');

        return $this->students()->whereNotNull('avg')->groupBy('section')->map(function (Collection $students, $id) use ($sections) {
            return (object) ([
                'id' => (int) $id,
                'name' => $sections[$id]?->name,
                'form' => $sections[$id]?->form?->name,
                'form_id' => $sections[$id]?->form_id,
            ] + $this->figures($students) + [
                'm' => $this->figures($students->where('sex', 'male')),
                'f' => $this->figures($students->where('sex', 'female')),
                'best' => $students->sortByDesc('avg')->first()?->name,
            ]);
        })->sortByDesc('avg')->values();
    }

    /** students, avg, rate, high, low of a group of students. */
    public function figures(Collection $students): array
    {
        $avg = $students->pluck('avg')->filter(fn ($a) => $a !== null);

        return [
            'students' => $avg->count(),
            'avg' => $avg->isNotEmpty() ? round($avg->avg(), 2) : null,
            'rate' => $avg->isNotEmpty() ? round($avg->filter(fn ($a) => $a >= $this->passMark)->count() / $avg->count() * 100, 1) : null,
            'high' => $avg->max(),
            'low' => $avg->min(),
        ];
    }

    /** The whole scope at a glance. */
    public function headline(): array
    {
        $students = $this->students();

        return $this->figures($students) + [
            'enrolled' => $this->enrollments()->count(),
            'marks' => $this->rows()->whereNotNull('mark')->count(),
            'expected' => $this->rows()->count(),
            'm' => $this->figures($students->where('sex', 'male')),
            'f' => $this->figures($students->where('sex', 'female')),
        ];
    }

    /** Each teacher, from who teaches what: their classes' marks and what is still to come. */
    public function teachers(): Collection
    {
        return $this->subjects()->filter(fn ($c) => $c->teacher)->groupBy(fn ($c) => $c->teacher['id'])->map(function (Collection $taught) {
            $n = $taught->sum('n');
            $withAgainst = $taught->whereNotNull('against');

            return (object) [
                'id' => $taught->first()->teacher['id'],
                'name' => $taught->first()->teacher['name'],
                'taught' => $taught->map(fn ($c) => $c->subject_name.' ('.$c->section_name.')')->values()->all(),
                'n' => $n,
                'avg' => $n > 0 ? round($taught->sum(fn ($c) => ($c->avg ?? 0) * $c->n) / $n, 2) : null,
                'rate' => $n > 0 ? round(($n - $taught->sum('failed')) / $n * 100, 1) : null,
                'against' => $withAgainst->sum('n') > 0 ? round($withAgainst->sum(fn ($c) => $c->against * $c->n) / $withAgainst->sum('n'), 2) : null,
                'waiting' => $taught->filter(fn ($c) => $c->missing->isNotEmpty() || in_array('none', $c->statuses, true) || in_array('draft', $c->statuses, true) || in_array('returned', $c->statuses, true))->values(),
            ];
        })->sortByDesc(fn ($t) => $t->avg ?? -1)->values();
    }

    /**
     * Each sheet of the period (a subject of a class in one sequence), with
     * what the mark checks read: who has no mark, zeros, the same mark,
     * marks changed after the sheet was sent.
     *
     * @return Collection<string, object> keyed "section:subject:sequence"
     */
    public function sheets(): Collection
    {
        return $this->memo('sheets', function () {
            $expected = $this->rows()->groupBy(fn ($r) => $r->section.':'.$r->subject);
            $marks = $this->marks()->groupBy(fn ($m) => $this->enrollments()[$m->student_enrollment_id]->class_section_id.':'.$m->subject_id.':'.$m->sequence_id);
            $changed = $this->changedAfterSending();
            $sheets = collect();
            $forms = $this->formSequences();
            foreach ($expected as $key => $rows) {
                $formId = $this->sections()->firstWhere('id', $rows->first()->section)?->form_id;
                $byEnrollment = $rows->keyBy('enrollment');
                foreach ($this->sequences() as $q) {
                    if ($forms !== [] && ! in_array($q->id, $forms[$formId] ?? [], true)) {
                        continue;
                    }
                    $own = ($marks[$key.':'.$q->id] ?? collect())->keyBy('student_enrollment_id');
                    $scored = $own->filter(fn ($m) => ! $m->is_absent && $m->score !== null);
                    $submission = $this->submissions()->get($key.':'.$q->id);
                    $sheets->put($key.':'.$q->id, (object) [
                        'key' => $key.':'.$q->id,
                        'section' => $rows->first()->section,
                        'subject' => $rows->first()->subject,
                        'sequence' => $q,
                        'status' => $submission?->status ?? 'none',
                        'submission' => $submission,
                        'expected' => $rows->count(),
                        'scores' => $scored->map(fn ($m) => $m->score),
                        'n' => $scored->count(),
                        'absent' => $own->where('is_absent', true)->count(),
                        'missing' => $byEnrollment->reject(fn ($r, $e) => isset($own[$e]) && ($own[$e]->is_absent || $own[$e]->score !== null))->pluck('name')->sort()->values(),
                        'empty' => $own->filter(fn ($m) => $m->status === 'published' && ! $m->is_absent && $m->score === null)->map(fn ($m) => $byEnrollment[$m->student_enrollment_id]->name ?? '?')->values(),
                        'zeros' => $scored->filter(fn ($m) => $m->score == 0)->map(fn ($m) => $byEnrollment[$m->student_enrollment_id]->name ?? '?')->values(),
                        'changed' => $own->filter(fn ($m) => isset($changed[$m->id]))->count(),
                    ]);
                }
            }

            return $sheets;
        });
    }

    /** @return array<int, array<int, int>> form => the term's sequences it runs */
    private function formSequences(): array
    {
        return $this->memo('formSequences', function () {
            $map = [];
            foreach (DB::table('form_sequence')->where('term_id', $this->term->id)->whereIn('form_id', $this->sections()->pluck('form_id')->all() ?: [0])->get(['form_id', 'sequence_id']) as $r) {
                $map[(int) $r->form_id][] = (int) $r->sequence_id;
            }

            return $map;
        });
    }

    /**
     * Marks whose score was changed after they were sent on: a recorded
     * correction, or a change in the trail later than the mark's sending. A
     * sheet returned and sent again is sent again, so its retyping is not counted.
     *
     * @return array<int, true> mark id => true
     */
    public function changedAfterSending(): array
    {
        return $this->memo('changed', function () {
            $sent = $this->marks()->filter(fn ($m) => $m->submitted_at && in_array($m->status, ['submitted', 'approved', 'published'], true))->keyBy('id');
            if ($sent->isEmpty()) {
                return [];
            }
            $changed = [];
            foreach ($this->inPieces($sent->keys()->all(), fn ($ids) => MarkCorrection::query()->whereIn('mark_id', $ids)->pluck('mark_id')) as $id) {
                $changed[(int) $id] = true;
            }
            $trail = $this->inPieces($sent->keys()->all(), fn ($ids) => DB::table('audit_logs')->where('model_type', Mark::class)->where('action', 'updated')
                ->whereIn('model_id', $ids)->get(['model_id', 'new_values', 'created_at']));
            foreach ($trail as $t) {
                $new = is_string($t->new_values) ? json_decode($t->new_values, true) : (array) $t->new_values;
                $mark = $sent[(int) $t->model_id] ?? null;
                if ($mark && is_array($new) && (array_key_exists('score', $new) || array_key_exists('is_absent', $new)) && $t->created_at > $mark->submitted_at) {
                    $changed[(int) $t->model_id] = true;
                }
            }

            return $changed;
        });
    }
}
