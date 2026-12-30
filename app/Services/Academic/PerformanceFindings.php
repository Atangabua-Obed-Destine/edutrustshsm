<?php

namespace App\Services\Academic;

use Illuminate\Support\Collection;

/**
 * What the figures of Performance say needs a person's attention, in words,
 * worst first: marks that look wrong while they can still be put right,
 * subjects out of line with the same students' other subjects, and students
 * who need help.
 *
 * Each rule is plain and stated with its figures, so whoever reads it can
 * check it. It never changes anything and never judges: it says what was found
 * and leaves the reason and the action to the school. Gaps are given on a mark
 * out of 20 and follow the school's own scale.
 */
class PerformanceFindings
{
    /** A subject this far from the same students' other subjects is out of line. */
    public const OUT_OF_LINE = 2.5;

    /** A class's average in a subject moving this much from one sequence to the next. */
    public const SEQUENCE_GAP = 4;

    /** A student going up or down this much. */
    public const MOVE = 2;

    /** Boys and girls of a class this far apart. */
    public const SEX_GAP = 2;

    /** Boys and girls this far apart in one subject. */
    public const SUBJECT_SEX_GAP = 3;

    /** Just under the pass mark: within this. */
    public const NEAR = 1;

    /**
     * kind => [group, tone, heading, what it means and what to look at].
     * Groups: marks (put right before publishing), subjects, students, good.
     */
    public const KINDS = [
        'empty' => ['marks', 'bad', 'Published without a mark', 'The sheet is published but these students have neither a mark nor an absence. Give the mark through a correction, or record the absence.'],
        'changed' => ['marks', 'bad', 'Marks changed after they were submitted', 'Changed after the sheet was sent on, by a correction or otherwise. Check them against the scripts before they go further.'],
        'copied' => ['marks', 'bad', 'A column that looks copied', 'The same students have the same marks as in another subject or sequence. A column typed in the wrong place looks like this.'],
        'same' => ['marks', 'bad', 'Many students with the same mark', 'A copied or guessed column looks like this. Compare with the scripts.'],
        'missing' => ['marks', 'warn', 'Marks missing', 'Not yet published. These students have no mark and are not marked absent: their average will be made without this subject.'],
        'zero' => ['marks', 'warn', 'Students with 0', 'If they did not sit it, it should be recorded as an absence.'],
        'flat' => ['marks', 'warn', 'All marks nearly the same', 'The marks do not tell a strong student from a weak one.'],
        'help' => ['students', 'bad', 'Students who need help now', 'Several subjects failed, a low average, absences or a fall. Speak to them and their parents before the next sequence.'],
        'low' => ['subjects', 'bad', 'Subjects most of the class failed', 'Find out why before the results go out: the teaching, the paper, the marking, or the class.'],
        'below' => ['subjects', 'warn', 'Far below the same students\' other subjects', 'These students do better elsewhere, so it is not simply a weak class. Look at the teaching, the paper or the marking.'],
        'gap' => ['subjects', 'warn', 'A big gap between sequences', 'The class average moved a lot from one sequence to the next. A very hard or very easy paper, or marks typed for the wrong sequence.'],
        'absent' => ['subjects', 'warn', 'Many absent', 'So many absences usually have one cause: the timetable, fees, or attendance.'],
        'above' => ['subjects', 'warn', 'Far above the same students\' other subjects', 'It may be very good teaching, or marking that is too easy.'],
        'subjectgap' => ['subjects', 'warn', 'Boys and girls far apart in a subject', 'One group is well behind the other in this subject.'],
        'failing' => ['students', 'warn', 'Students failing 3 subjects or more', 'Below the pass mark in three subjects or more.'],
        'down' => ['students', 'warn', 'Students who dropped', 'Compared with the period before.'],
        'near' => ['students', 'warn', 'Averages just under the pass mark', 'Less than a point short. A little support takes them over.'],
        'sexgap' => ['students', 'warn', 'Boys and girls far apart', 'Classes where one group is well behind the other.'],
        'one' => ['students', 'warn', 'Failed one subject only', 'A little support in that subject clears all of it.'],
        'up' => ['good', 'good', 'Students who went up', 'Compared with the period before. Worth a word of praise.'],
    ];

    public const GROUPS = ['marks' => 'Check before publishing', 'students' => 'Students', 'subjects' => 'Subjects', 'good' => 'Good news'];

    /** @var array<string, array<int, array>> */
    private array $found = [];

    private ?Collection $atRisk = null;

    public function __construct(private Performance $of) {}

    /**
     * Each kind found, worst first, with its lines.
     *
     * @return Collection<int, array{kind: string, group: string, tone: string, title: string, about: string, lines: Collection}>
     *     each line: weight, text, link, target (what a follow-up is about)
     */
    public function all(): Collection
    {
        $this->found = [];
        $sheets = $this->of->sheets();
        foreach ($sheets as $sheet) {
            $this->marksOf($sheet, $sheets);
        }
        foreach ($this->of->subjects() as $c) {
            $this->subjectOf($c);
        }
        if (! $this->of->mine) {
            $this->students();
            $this->sexes();
        }
        $order = array_flip(array_keys(self::KINDS));

        return collect($this->found)->map(function ($lines, $kind) {
            [$group, $tone, $title, $about] = self::KINDS[$kind];

            return [
                'kind' => $kind, 'group' => $group, 'tone' => $tone, 'title' => __($title), 'about' => __($about),
                'lines' => collect($lines)->sortByDesc('weight')->values(),
            ];
        })->sortBy(fn ($f) => $order[$f['kind']])->values();
    }

    /** How many lines of each tone, for the headline. */
    public static function count(Collection $findings, string $tone): int
    {
        return $findings->where('tone', $tone)->sum(fn ($f) => $f['lines']->count());
    }

    private function add(string $kind, float $weight, string $text, array $target, ?string $link = null): void
    {
        $this->found[$kind][] = ['weight' => $weight, 'text' => $text, 'target' => $target + ['kind' => $kind], 'link' => $link];
    }

    private function sheetLabel(object $sheet): string
    {
        $c = $this->of->subjects()[$sheet->section.':'.$sheet->subject] ?? null;

        return ($c?->subject_name ?? '?').', '.($c?->section_name ?? '?').', '.$sheet->sequence->name;
    }

    private function subjectLabel(object $c): string
    {
        return $c->subject_name.', '.$c->section_name.($c->teacher ? ' ('.$c->teacher['name'].')' : '');
    }

    private function sheetTarget(object $sheet): array
    {
        return ['about' => 'sheet', 'class_section_id' => $sheet->section, 'subject_id' => $sheet->subject, 'sequence_id' => $sheet->sequence->id];
    }

    private function sheetLink(object $sheet): string
    {
        return route('admin.marks.index', [
            'form_id' => $this->of->sections()->firstWhere('id', $sheet->section)?->form_id, 'class_section_id' => $sheet->section,
            'subject_id' => $sheet->subject, 'term_id' => $this->of->term->id, 'sequence_id' => $sheet->sequence->id,
        ]);
    }

    private function classLink(int $sectionId): string
    {
        return route('admin.analytics.performance', array_filter(['term_id' => $this->of->term->id, 'sequence_id' => $this->of->sequence?->id, 'class_section_id' => $sectionId]));
    }

    /** Marks to look at again, sheet by sheet. */
    private function marksOf(object $sheet, Collection $sheets): void
    {
        $say = fn (string $kind, float $weight, string $text) => $this->add($kind, $weight, $this->sheetLabel($sheet).': '.$text, $this->sheetTarget($sheet), $this->sheetLink($sheet));

        if ($sheet->empty->isNotEmpty()) {
            $say('empty', $sheet->empty->count(), $this->names($sheet->empty));
        }
        if ($sheet->changed > 0) {
            $say('changed', $sheet->changed, $sheet->changed === 1 ? __('1 mark') : __(':count marks', ['count' => $sheet->changed]));
        }
        if ($sheet->status !== 'published') {
            $missing = $sheet->missing->count();
            if ($sheet->n > 0 && $missing > 0) {
                $say('missing', $missing, __(':n of :all missing: :names', ['n' => $missing, 'all' => $sheet->expected, 'names' => $this->names($sheet->missing)]));
            } elseif ($sheet->n === 0 && $sheet->absent === 0 && $sheets->contains(fn ($o) => $o->section === $sheet->section && $o->sequence->id === $sheet->sequence->id && $o->n > 0)) {
                // The class has marks in other subjects of this sequence, none in this one.
                $say('missing', $sheet->expected, __('no marks yet for :all students', ['all' => $sheet->expected]));
            }
        }
        if ($sheet->n < Performance::ENOUGH) {
            return;
        }
        $same = $sheet->scores->countBy(fn ($s) => (string) (float) $s)->sortDesc();
        $high = $sheet->scores->max();
        $low = $sheet->scores->min();
        if ($same->first() >= max(4, $sheet->n * 0.6)) {
            $say('same', $same->first(), __(':n of :all have :mark', ['n' => $same->first(), 'all' => $sheet->n, 'mark' => $same->keys()->first()]));
        } elseif ($high - $low <= $this->of->points(1)) {
            $say('flat', $sheet->n, __('from :low to :high for :n students', ['low' => $low, 'high' => $high, 'n' => $sheet->n]));
        }
        if ($sheet->zeros->isNotEmpty()) {
            $say('zero', $sheet->zeros->count(), $this->names($sheet->zeros));
        }
        // The same students with the same marks in another column of the class.
        foreach ($sheets as $other) {
            if ($other->key >= $sheet->key || $other->section !== $sheet->section || $other->n < Performance::ENOUGH
                || ($other->subject === $sheet->subject && $other->sequence->id === $sheet->sequence->id)) {
                continue;
            }
            $both = $sheet->scores->intersectByKeys($other->scores);
            if ($both->count() < Performance::ENOUGH) {
                continue;
            }
            $equal = $both->filter(fn ($s, $e) => (float) $s === (float) $other->scores[$e])->count();
            if ($equal >= $both->count() * 0.9 && $same->first() < $both->count() * 0.6) {
                $say('copied', $equal, __(':n of :all marks are the same as in :other', ['n' => $equal, 'all' => $both->count(), 'other' => $this->sheetLabel($other)]));
            }
        }
    }

    private function subjectOf(object $c): void
    {
        $target = ['about' => 'subject', 'class_section_id' => $c->section, 'subject_id' => $c->subject];
        $link = $this->classLink($c->section);
        $say = fn (string $kind, float $weight, string $text) => $this->add($kind, $weight, $this->subjectLabel($c).': '.$text, $target, $link);

        if ($c->n >= Performance::ENOUGH) {
            $outOfLine = $this->of->points(self::OUT_OF_LINE);
            if ($c->rate < 50) {
                $fair = match (true) {
                    $c->against === null || ($c->against > -$outOfLine && $c->against < -$this->of->points(1.5)) => '',
                    $c->against <= -$outOfLine => ' '.__('The same students score :n more in their other subjects.', ['n' => abs($c->against)]),
                    default => ' '.__('The same students are weak in their other subjects too.'),
                };
                $say('low', 100 - $c->rate, __(':rate% passed (:failed of :n failed), average :avg.', ['rate' => $c->rate, 'failed' => $c->failed, 'n' => $c->n, 'avg' => $c->avg]).$fair);
            } elseif ($c->against !== null && $c->against <= -$outOfLine) {
                $say('below', -$c->against, __('average :avg, :n below', ['avg' => $c->avg, 'n' => abs($c->against)]));
            } elseif ($c->against !== null && $c->against >= $outOfLine + $this->of->points(0.5)) {
                $say('above', $c->against, __('average :avg, :n above', ['avg' => $c->avg, 'n' => $c->against]));
            }
            if ($c->m['n'] >= 3 && $c->f['n'] >= 3 && abs($c->m['avg'] - $c->f['avg']) >= $this->of->points(self::SUBJECT_SEX_GAP)) {
                $say('subjectgap', abs($c->m['avg'] - $c->f['avg']), $this->sides($c->m['avg'], $c->f['avg']));
            }
        }
        if ($c->absent >= max(3, $c->expected * 0.15)) {
            $say('absent', $c->absent, __(':n of :all students', ['n' => $c->absent, 'all' => $c->expected]));
        }
        // From one sequence to the next, in the whole term.
        if (! $this->of->sequence) {
            $avgs = collect($c->sequence_avgs)->filter(fn ($a) => $a !== null);
            $names = $this->of->termSequences()->keyBy('id');
            $previous = null;
            foreach ($avgs as $id => $avg) {
                if ($previous !== null && abs($avg - $avgs[$previous]) >= $this->of->points(self::SEQUENCE_GAP)) {
                    $say('gap', abs($avg - $avgs[$previous]), __(':from :a, :to :b', ['from' => $names[$previous]?->name, 'a' => $avgs[$previous], 'to' => $names[$id]?->name, 'b' => $avg]));
                }
                $previous = $id;
            }
        }
    }

    private function students(): void
    {
        $move = $this->of->points(self::MOVE);
        foreach ($this->atRisk()->where('risk', 'high') as $s) {
            $this->add('help', $s->points, $s->name.', '.$s->section_name.': '.implode(', ', array_slice($s->reasons, 0, 3)), $this->studentTarget($s), $this->studentLink($s));
        }
        foreach ($this->of->students() as $s) {
            if ($s->avg === null) {
                continue;
            }
            if ($s->failed >= 3) {
                $this->add('failing', $s->failed, $s->name.', '.$s->section_name.': '.implode(', ', $s->failed_names), $this->studentTarget($s), $this->studentLink($s));
            } elseif ($s->failed === 1 && $s->in >= Performance::RANK_SUBJECTS) {
                $this->add('one', $s->avg, $s->name.', '.$s->section_name.': '.$s->failed_names[0], $this->studentTarget($s), $this->studentLink($s));
            }
            if ($s->avg < $this->of->passMark && $s->avg >= $this->of->passMark - $this->of->points(self::NEAR)) {
                $this->add('near', $s->avg, $s->name.', '.$s->section_name.': '.$s->avg, $this->studentTarget($s), $this->studentLink($s));
            }
            if ($s->change !== null && abs($s->change) >= $move) {
                $this->add($s->change < 0 ? 'down' : 'up', abs($s->change), $s->name.', '.$s->section_name.': '.$s->before.' → '.$s->avg, $this->studentTarget($s), $this->studentLink($s));
            }
        }
    }

    private function studentTarget(object $s): array
    {
        return ['about' => 'student', 'student_id' => $s->id, 'class_section_id' => $s->section];
    }

    private function studentLink(object $s): string
    {
        return route('admin.students.show', $s->id);
    }

    private function sexes(): void
    {
        foreach ($this->of->classes() as $c) {
            if ($c->m['students'] >= 3 && $c->f['students'] >= 3 && abs($c->m['avg'] - $c->f['avg']) >= $this->of->points(self::SEX_GAP)) {
                $this->add('sexgap', abs($c->m['avg'] - $c->f['avg']), $c->name.': '.$this->sides($c->m['avg'], $c->f['avg']), ['about' => 'class', 'class_section_id' => $c->id], $this->classLink($c->id));
            }
        }
    }

    private function sides(float $boys, float $girls): string
    {
        return __('boys :m, girls :f', ['m' => $boys, 'f' => $girls]);
    }

    private function names(Collection $names, int $most = 4): string
    {
        return $names->take($most)->implode(', ').($names->count() > $most ? ' '.__('and :n more', ['n' => $names->count() - $most]) : '');
    }

    /**
     * Students who need help, most urgent first, each with the reasons. The
     * points only order them; what counts is the sentence.
     */
    public function atRisk(): Collection
    {
        if ($this->atRisk) {
            return $this->atRisk;
        }

        return $this->atRisk = $this->of->students()->map(function ($s) {
            $points = 0;
            $why = [];
            $say = function (int $p, string $text) use (&$points, &$why) {
                $points += $p;
                $why[] = $text;
            };
            if ($s->in === 0 && $s->absent === 0) {
                return null;
            }
            if ($s->failed > 0) {
                $share = $s->in > 0 ? $s->failed / $s->in : 0;
                $say(min(5, $s->failed) + ($share >= 0.5 ? 3 : ($share >= 0.3 ? 1 : 0)), __('failed :n of :all subjects', ['n' => $s->failed, 'all' => $s->in]));
            }
            if ($s->avg !== null && $s->avg < $this->of->passMark) {
                $say(2, __('average :n', ['n' => $s->avg]));
            }
            if ($s->absent > 0) {
                $say(min(3, $s->absent), $s->absent >= $s->takes ? __('absent in every subject (have they left?)')
                    : ($s->absent === 1 ? __('absent in 1 subject') : __('absent in :count subjects', ['count' => $s->absent])));
            }
            if ($s->change !== null && $s->change <= -$this->of->points(self::MOVE)) {
                $say(2, __('down :n since :before', ['n' => abs($s->change), 'before' => $this->of->beforeLabel()]));
            }
            $risk = $points >= 6 ? 'high' : ($points >= 3 ? 'watch' : null);

            return $risk ? (object) ((array) $s + ['risk' => $risk, 'points' => $points, 'reasons' => $why]) : null;
        })->filter()->sort(fn ($a, $b) => $b->points <=> $a->points ?: ($a->avg ?? 0) <=> ($b->avg ?? 0))->values();
    }

    /** The lists the Students tab can open. */
    public function lists(): array
    {
        $students = $this->of->students()->values();
        $ranked = $students->whereNotNull('rank');

        return [
            'all' => [__('Everybody'), $students],
            'best' => [__('Best students'), $ranked->sortBy([['avg', 'desc']])->take(20)->values()],
            'help' => [__('Need help'), $this->atRisk()],
            'failing' => [__('Failing 3 subjects or more'), $students->filter(fn ($s) => $s->failed >= 3)->sortByDesc('failed')->values()],
            'one' => [__('Failed one subject'), $students->filter(fn ($s) => $s->failed === 1 && $s->in >= Performance::RANK_SUBJECTS)->values()],
            'near' => [__('Just under the pass mark'), $students->filter(fn ($s) => $s->avg !== null && $s->avg < $this->of->passMark && $s->avg >= $this->of->passMark - $this->of->points(self::NEAR))->values()],
            'up' => [__('Went up'), $students->filter(fn ($s) => $s->change !== null && $s->change > 0)->sortByDesc('change')->values()],
            'down' => [__('Went down'), $students->filter(fn ($s) => $s->change !== null && $s->change < 0)->sortBy('change')->values()],
        ];
    }
}
