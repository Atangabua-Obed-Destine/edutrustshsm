<?php

namespace App\Services;

use App\Models\ClassCouncilEntry;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\MarksSubmission;
use App\Models\Sequence;
use App\Models\StudentEnrollment;
use App\Models\SubjectTermResult;
use App\Models\Term;
use App\Models\TermResult;
use App\Support\CardLayout;
use App\Support\Registers;
use Illuminate\Support\Collection;

/**
 * The secondary report card of the Competency-Based Approach (CBA; in French
 * APC): for each subject the competencies assessed, the marks, the class's
 * lowest and highest, and a letter for how well they are acquired; then
 * discipline, the student's work and the class's profile.
 *
 * A school that wants it chooses it in Settings: for all its secondary
 * classes, for its high school, or only for some classes of either.
 * The marks and averages are those of every other card: only what is printed
 * differs.
 */
class CompetenceCard
{
    /** The parts of a school that may choose it. A primary card is another one. */
    public const LEVELS = ['first_cycle', 'second_cycle'];

    /** What a class teacher writes of a term: numbers, then yes or no. */
    public const COUNTS = ['unjustified', 'justified', 'late', 'detention', 'exclusion_days'];

    public const SANCTIONS = ['warning', 'blame', 'expelled'];

    /** From this mark out of 20 => [letter, how well the competencies are acquired]. */
    private const SCALE = [
        18 => ['A+', 'very_well'], 16 => ['A', 'very_well'], 15 => ['B+', 'well'], 14 => ['B', 'well'],
        12 => ['C+', 'acquired'], 10 => ['C', 'averagely'], 0 => ['D', 'not'],
    ];

    /** @var array<string, array<string, mixed>> a class's own figures, once for all its cards */
    private array $classes = [];

    public static function setting(string $level): string
    {
        return 'report_card.design_'.$level;
    }

    /** The choice of a class that differs from its part of the school, by class. */
    public const CLASSES = 'report_card.design_classes';

    /** Whether a class has this card: its own choice, else that of its part of the school. Off until chosen. */
    public static function usedBy(?Form $form): bool
    {
        if ($form === null || ! in_array($form->level, self::LEVELS, true)) {
            return false;
        }
        $own = ((array) setting(self::CLASSES, []))[$form->id] ?? null;

        return ($own ?: setting(self::setting($form->level))) === 'competence';
    }

    /** Whether teachers are asked what was assessed: the class has this card, and its card prints it. */
    public static function asks(Form $form): bool
    {
        return self::usedBy($form) && CardLayout::shows(CardLayout::of($form, 'competence'), 'subjects', 'competences');
    }

    /** @return array<string, array{0: string, 1: string}> how well => [letters printed, what they stand for] */
    public static function acquired(): array
    {
        return [
            'very_well' => [__('CVWA'), __('Competencies very well acquired')],
            'well' => [__('CWA'), __('Competencies well acquired')],
            'acquired' => [__('CA'), __('Competencies acquired')],
            'averagely' => [__('CAA'), __('Competencies averagely acquired')],
            'not' => [__('CNA'), __('Competencies not acquired')],
        ];
    }

    /** @return array{0: string, 1: ?string} the letter and how well, for a mark out of what the school marks out of */
    public static function rate(float|string|null $mark, float|string $outOf): array
    {
        if ($mark === null || (float) $outOf <= 0) {
            return ['', null];
        }
        $of20 = round((float) $mark * 20 / (float) $outOf, 2);
        foreach (self::SCALE as $from => $rating) {
            if ($of20 >= $from) {
                return $rating;
            }
        }

        return self::SCALE[0];
    }

    /**
     * All that a card may say beyond the results themselves.
     *
     * @param Collection<int, Sequence> $sequences
     * @param array<string, mixed>|null $class the class's own figures, when they are not to be read
     * @return array<string, mixed>
     */
    public function of(TermResult $result, Collection $sequences, ?array $class = null): array
    {
        $place = $result->enrollment;
        $class ??= $this->classFigures($place, $result->term);

        $subjects = $result->subjectResults->sortBy(fn ($r) => $r->subject->name)->map(fn (SubjectTermResult $r) => [
            'result' => $r,
            'lines' => $this->lines($r, $sequences, $class['written']),
            'range' => $class['ranges'][$r->subject_id] ?? null,
            'rating' => self::rate($r->term_average, $result->outOf()),
        ])->values();

        $marked = $result->subjectResults->filter(fn ($r) => $r->term_average !== null);
        $pass = $result->passMark();
        $averages = $class['averages'];

        return [
            'subjects' => $subjects,
            'rating' => self::rate($result->term_average, $result->outOf()),
            'discipline' => $this->discipline($result),
            'size' => $class['size'],
            'averages' => $averages->count(),
            'success' => $averages->isEmpty() ? null : round($averages->filter(fn ($a) => (float) $a >= $pass)->count() * 100 / $averages->count(), 2),
            'repeater' => array_key_exists('repeater', $class) ? $class['repeater'] : $this->repeats($place),
            // What a class teacher wrote by hand under "strong points and points to improve".
            'strong' => $marked->filter(fn ($r) => self::rate($r->term_average, $result->outOf())[1] === 'very_well' || self::rate($r->term_average, $result->outOf())[1] === 'well')
                ->sortByDesc(fn ($r) => (float) $r->term_average)->take(4)->map(fn ($r) => $r->subject->name)->values(),
            'improve' => $marked->filter(fn ($r) => (float) $r->term_average < $pass)
                ->sortBy(fn ($r) => (float) $r->term_average)->take(4)->map(fn ($r) => $r->subject->name)->values(),
        ];
    }

    /** @return array{size: int, repeater: ?bool} how many are in the class, and whether the child is in it again */
    public function about(TermResult $result): array
    {
        return ['size' => $this->classFigures($result->enrollment, $result->term)['size'], 'repeater' => $this->repeats($result->enrollment)];
    }

    /**
     * The sheets of a class this term on which no competency is written yet,
     * said as "Mathematics (Sequence 3)".
     *
     * @return Collection<int, string>
     */
    public function missing(ClassSection $section, Term $term, int $sessionId): Collection
    {
        $sequences = app(TermResultCalculator::class)->sequencesFor($section->form_id, $term->id);

        return MarksSubmission::forSession($sessionId)->with(['subject', 'sequence'])
            ->where('class_section_id', $section->id)->whereIn('sequence_id', $sequences->pluck('id'))
            ->where('marks_entered', '>', 0)->where(fn ($q) => $q->whereNull('competence')->orWhere('competence', ''))
            ->get()->sortBy(fn ($s) => $s->subject?->name.' '.$s->sequence?->sequence_number)
            ->map(fn ($s) => $s->subject?->name.' ('.\App\Support\StockName::show($s->sequence?->name).')')->values();
    }

    /** What was written before for this subject in this class or one beside it, the latest first. */
    public function before(ClassSection $section, int $subjectId): Collection
    {
        return MarksSubmission::where('subject_id', $subjectId)->whereNotNull('competence')->where('competence', '!=', '')
            ->whereIn('class_section_id', ClassSection::where('form_id', $section->form_id)->select('id'))
            ->latest('id')->limit(60)->pluck('competence')->unique()->take(20)->values();
    }

    /**
     * One line for each sequence: what was assessed and the mark. The same
     * competency all term is one line, with the term's mark.
     *
     * @return array<int, array{what: ?string, sequence: ?string, mark: float|string|null, absent: bool}>
     */
    private function lines(SubjectTermResult $r, Collection $sequences, Collection $written): array
    {
        $texts = $sequences->map(fn (Sequence $s) => trim((string) ($written[$r->subject_id.':'.$s->id] ?? '')));
        $absent = (array) ($r->resolved_weights['absent'] ?? []);
        $scores = (array) $r->sequence_scores;
        if ($sequences->isEmpty() || ($texts->unique()->count() === 1 && $texts->first() !== '')) {
            return [['what' => $texts->first() ?: null, 'sequence' => null, 'mark' => $r->term_average, 'absent' => $r->grade === 'ABS']];
        }

        return $sequences->values()->map(fn (Sequence $s, int $i) => [
            'what' => $texts[$i] ?: null,
            'sequence' => \App\Support\StockName::show($s->name),
            'mark' => $scores === [] ? $r->{'sequence_'.($i + 1).'_score'} : ($scores[$s->id] ?? null),
            'absent' => $r->grade === 'ABS' || in_array($s->id, $absent),
        ])->all();
    }

    /** @return array<string, int|float|bool|null> as the class teacher wrote it; lateness else from the register, a warning also from the council */
    private function discipline(TermResult $result): array
    {
        $written = (array) $result->discipline;
        $said = [];
        foreach (self::COUNTS as $what) {
            $said[$what] = $written[$what] ?? null;
        }
        foreach (self::SANCTIONS as $what) {
            $said[$what] = (bool) ($written[$what] ?? false);
        }
        $said['late'] ??= self::late(collect([$result->enrollment]), $result->term)[$result->student_enrollment_id] ?? null;
        $said['warning'] = $said['warning'] || $result->councilEntry?->award === ClassCouncilEntry::CONDUCT_WARNING;

        return $said;
    }

    /** What to keep of the boxes of the remarks screen: an empty box is not "0 hours". */
    public static function keep(array $boxes): ?array
    {
        $kept = [];
        foreach (self::COUNTS as $what) {
            if (isset($boxes[$what]) && $boxes[$what] !== '') {
                $kept[$what] = (int) $boxes[$what];
            }
        }
        foreach (self::SANCTIONS as $what) {
            if (! empty($boxes[$what])) {
                $kept[$what] = true;
            }
        }

        return $kept ?: null;
    }

    /** Times late this term, from the register. @return array<int, int> by enrolment */
    public static function late(Collection $enrollments, Term $term): array
    {
        return Registers::between($enrollments, $term->start_date?->toDateString(), $term->end_date?->toDateString())
            ->map(fn ($days) => $days->where('status', 'late')->count())->filter()->all();
    }

    /** Whether the student was in the same class the year before; null when the system does not know that year. */
    private function repeats(StudentEnrollment $place): ?bool
    {
        $before = StudentEnrollment::where('student_id', $place->student_id)->with('classSection', 'academicSession')
            ->where('academic_session_id', '!=', $place->academic_session_id)->get()
            ->filter(fn ($e) => $e->academicSession?->start_date < $place->academicSession?->start_date)
            ->sortByDesc(fn ($e) => $e->academicSession->start_date)->first();

        return $before === null ? null : $before->classSection?->form_id === $place->classSection?->form_id;
    }

    /** @return array{written: Collection, ranges: array<int, array{0: string, 1: string}>, averages: Collection, size: int} */
    private function classFigures(StudentEnrollment $place, Term $term): array
    {
        $key = $place->class_section_id.':'.$term->id.':'.$place->academic_session_id;

        return $this->classes[$key] ??= (function () use ($place, $term) {
            $places = StudentEnrollment::where('class_section_id', $place->class_section_id)->where('academic_session_id', $place->academic_session_id)
                ->where('term_id', $term->id)->whereIn('status', StudentEnrollment::YEAR_ROLL_STATUSES)->pluck('id');
            $results = TermResult::whereIn('student_enrollment_id', $places)->where('term_id', $term->id)->get(['id', 'term_average']);

            return [
                'written' => MarksSubmission::forSession($place->academic_session_id)->where('class_section_id', $place->class_section_id)
                    ->get(['subject_id', 'sequence_id', 'competence'])->mapWithKeys(fn ($s) => [$s->subject_id.':'.$s->sequence_id => $s->competence]),
                'ranges' => SubjectTermResult::whereIn('term_result_id', $results->pluck('id'))->whereNotNull('term_average')
                    ->groupBy('subject_id')->selectRaw('subject_id, min(term_average) as low, max(term_average) as high')->get()
                    ->mapWithKeys(fn ($r) => [$r->subject_id => [$r->low, $r->high]])->all(),
                'averages' => $results->pluck('term_average')->filter(fn ($a) => $a !== null)->values(),
                'size' => $places->count(),
            ];
        })();
    }
}
