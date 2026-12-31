<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\ClassCouncilEntry;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\NurseryAssessment;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectTermResult;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Support\CardLayout;
use App\Support\CompetenceScale;
use App\Support\ReportPaper;
use App\Support\StockName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Draws a report card: which one a child is given (a nursery report, the
 * competency card where the school chose it, else the marks card), arranged
 * as the school has it (CardLayout). One answer for the screen, the file to
 * print, the parents' portal and the sample beside the arranging screen.
 */
class ReportCardPage
{
    /** What a card reads, to load for many at once. */
    public const WITH = ['enrollment.student', 'enrollment.academicSession', 'enrollment.classSection.form', 'enrollment.classSection.classTeacher', 'term', 'subjectResults.subject'];

    /** How wide the columns of the table of marks are, one against another. */
    private const SHARES = [
        'number' => 4, 'subject' => 19, 'competences' => 32, 'sequences' => 8.5, 'coefficient' => 7, 'weighted' => 8, 'average' => 8, 'rank' => 7,
        'letter' => 6.5, 'range' => 11, 'teacher' => 15, 'remark' => 13, 'acquired' => 11, 'visa' => 11,
    ];

    public function __construct(private NurseryAssessmentService $nursery, private CompetenceCard $competences) {}

    /** Whether a class's card is printed on its side, for the file. */
    public static function turn(TermResult $result): string
    {
        return CardLayout::of($result->enrollment->classSection->form)['page']['turn'];
    }

    public function of(TermResult $result, bool $pdfMode = false): string
    {
        $result->loadMissing(self::WITH);
        $form = $result->enrollment->classSection->form;
        $card = CardLayout::cardOf($form);
        $sequences = $card === 'nursery' ? collect() : $result->cardSequences();

        return $this->draw($card, $result, CardLayout::of($form), $sequences, [
            'figures' => fn () => $this->competences->of($result, $sequences),
            'nursery' => fn () => ['nursery' => $this->nursery->card($result)] + $this->competences->about($result),
            'next' => fn () => Term::where('term_number', $result->term->term_number + 1)->where('start_date', '>', $result->term->start_date)->first()?->start_date,
        ], $pdfMode, bar: ! $pdfMode);
    }

    /** @param array{figures: callable, nursery: callable, next: callable} $facts read once the card is in its language */
    private function draw(string $card, TermResult $result, array $layout, Collection $sequences, array $facts, bool $pdf, bool $bar, bool $sample = false): string
    {
        $class = $result->enrollment->classSection;
        $data = [
            'card' => $card, 'termResult' => $result, 'student' => $result->enrollment->student, 'classSection' => $class, 'term' => $result->term,
            'school' => SchoolSetting::current(), 'pdfMode' => $pdf, 'sample' => $sample, 'page' => $layout['page'],
            'paper' => ReportPaper::look(ReportPaper::of($class->form)),
            // A size of writing, or of room that goes with it.
            'z' => fn (float $px) => round($px * ['small' => 0.9, 'normal' => 1, 'large' => 1.15][$layout['page']['size']], 1).'px',
        ];
        // The bar over the card speaks the language of whoever looks at it.
        $data['bar'] = $bar ? view('admin.report-cards._bar', $data)->render() : '';

        $screen = app()->getLocale();
        app()->setLocale($this->language($class->form, $layout));
        try {
            $data['facts'] = $card === 'nursery' ? $facts['nursery']() : $facts['figures']();
            $data['facts']['next'] = CardLayout::shows($layout, 'next_term') ? $facts['next']() : null;
            $data['rows'] = $this->rows($card, $layout, $data, $sequences);
            $data['many'] = $card === 'nursery' ? (int) ceil($data['facts']['nursery']['total'] / 3) : $result->subjectResults->count();

            return view('admin.report-cards.card', $data)->render();
        } finally {
            app()->setLocale($screen);
        }
    }

    /** The language a card is printed in: that of the class, or of whoever prints it. */
    private function language(Form $form, array $layout): string
    {
        return match (true) {
            $layout['page']['language'] !== 'section' => app()->getLocale(),
            $form->education_system === 'french' => 'fr',
            default => 'en',
        };
    }

    // ------------------------------------------------------- what goes where

    /**
     * The lines of the card: parts that fit beside one another share one. A
     * part with nothing to say is left out, and takes no line of its own.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function rows(string $card, array $layout, array $data, Collection $sequences): array
    {
        $all = CardLayout::parts($card, $data['classSection']->form->school_level === 'nursery_primary');
        $rows = [];
        $taken = 100;
        foreach ($layout['parts'] as $part) {
            if (! $part['on']) {
                continue;
            }
            $known = $all[$part['part']];
            $part['title'] ??= $known['title'] ?? null;
            $part['text'] ??= $known['text'] ?? null;
            $part['items'] = array_values(array_map(fn ($i) => $i + ['own' => $i['label'] !== null, 'say' => $i['label'] ?? $known['items'][$i['item']]],
                array_filter($part['items'], fn ($i) => $i['on'])));
            $says = $this->says($card, $part, $data, $sequences);
            if ($says === null) {
                continue;
            }
            $part['says'] = $says;
            if ($taken + $part['width'] > 100) {
                $rows[] = [];
                $taken = 0;
            }
            $rows[array_key_last($rows)][] = $part;
            $taken += $part['width'];
        }

        return $rows;
    }

    /** What one part prints; null when it has nothing to say. */
    private function says(string $card, array $part, array $data, Collection $sequences): ?array
    {
        /** @var TermResult $result */
        $result = $data['termResult'];
        $facts = $data['facts'];
        $pass = $result->passMark();
        $average = $result->term_average;
        $council = $result->councilEntry;
        $conducts = ['excellent' => __('Excellent'), 'very_good' => __('Very good'), 'good' => __('Good'), 'fair' => __('Fair'), 'poor' => __('Poor')];
        $conduct = $result->conduct ?: $council?->conduct;
        $words = fn (?string $text) => $text === null || $text === '' ? null : ['text' => $text];

        return match ($part['part']) {
            'letterhead', 'rating_key', 'areas', 'glance' => [],
            'title' => ['under' => $this->only($part, ['term' => $data['term']->name, 'year' => $this->year($result)], ' ')],
            'student' => $this->student($part, $data),
            'subjects' => $this->subjects($card, $part, $data, $sequences),
            'performance' => $this->performance($part, $data),
            'class' => $this->pairs($part, [
                'average' => $this->number($result->class_average, $data).' / '.$result->outOf(),
                'highest' => $this->number($result->highest_average, $data), 'lowest' => $this->number($result->lowest_average, $data),
                'range' => $this->number($result->lowest_average, $data).' – '.$this->number($result->highest_average, $data),
                'averages' => $facts['averages'] ?? '', 'size' => $facts['size'] ?? '',
                'success' => ($facts['success'] ?? null) === null ? '—' : $this->number($facts['success'], $data).' %',
                'present' => ($result->days_present ?? 0).' / '.($result->total_school_days ?? 0),
                'absent' => [$result->days_absent ?? 0, ($result->days_absent ?? 0) > 5 ? 'failed' : ''],
            ]),
            'discipline' => $this->pairs($part, collect(CardLayout::discipline())->map(fn ($label, $what) => in_array($what, CompetenceCard::SANCTIONS, true)
                ? ($facts['discipline'][$what] ? __('Yes') : '') : (string) $facts['discipline'][$what])->all()),
            'attendance' => $this->pairs($part, ['present' => $result->days_present ?? '—', 'absent' => $result->days_absent ?? '—', 'days' => $result->total_school_days ?? '—']),
            'scale' => ['reached' => $facts['rating'][1], 'levels' => CompetenceScale::levels()],
            'letters' => ['levels' => CompetenceScale::levels()],
            'decision' => $average === null
                ? ['text' => __('No marks this term, so no average and no rank.'), 'class' => '']
                : [
                    'text' => __((float) $average >= $pass ? 'PASS — Average at or above :mark' : 'BELOW PASS MARK — Average below :mark', ['mark' => SchoolSetting::writeMark($pass).'/'.$result->outOf()]),
                    'class' => (float) $average >= $pass ? 'yes' : 'no',
                ],
            'council' => $council && $council->award !== ClassCouncilEntry::NONE ? [
                'text' => __('Class council: :decision', ['decision' => $council->awardLabel()]),
                'class' => in_array($council->award, [ClassCouncilEntry::WORK_WARNING, ClassCouncilEntry::CONDUCT_WARNING], true) ? 'no' : 'yes',
            ] : null,
            'teacher_remark' => ['lines' => array_values(array_filter(array_map(fn ($i) => match ($i['item']) {
                'typed' => $result->class_teacher_remark ? ['', $result->class_teacher_remark, ''] : null,
                'strong' => $facts['strong']->isEmpty() ? null : [$i['say'], $facts['strong']->join(', '), ''],
                'improve' => $facts['improve']->isEmpty() ? null : [$i['say'], $facts['improve']->join(', '), 'failed'],
                'name' => $data['classSection']->classTeacher ? ['', $data['classSection']->classTeacher->full_name, 'by'] : null,
            }, $part['items'])))],
            'conduct' => ['lines' => $conduct ? [['', $conducts[$conduct] ?? $conduct, '']] : []],
            'head_remark' => ['lines' => $result->principal_remark ? [['', $result->principal_remark, '']] : []],
            'signatures' => $part['items'] === [] ? null : ['places' => array_map(fn ($i) => [$i['say'],
                $i['item'] === 'class_teacher' && $part['choices']['name'] === 'yes' ? $data['classSection']->classTeacher?->full_name : null], $part['items'])],
            'next_term' => $facts['next'] ? $words(Carbon::parse($facts['next'])->format('d/m/Y')) : null,
            'printed_on' => $words(now()->format('d/m/Y')),
            'issued' => match (true) {
                $data['sample'] => ['issued' => (new \App\Models\IssuedDocument)->forceFill(['serial' => 'RC-'.now()->year.'-0001', 'verify_code' => 'SAMPLE000000', 'issued_at' => now()])],
                $result->exists => ['issued' => \App\Models\IssuedDocument::forCard($result)],
                default => null,
            },
            default => $words($part['text']),
        };
    }

    /** The label and the answer of each line chosen. @param array<string, mixed> $answers an answer, or [answer, how it is written] */
    private function pairs(array $part, array $answers): ?array
    {
        $pairs = array_map(fn ($i) => [$i['say'], ...array_pad((array) $answers[$i['item']], 2, '')], $part['items']);

        return $pairs === [] ? null : ['pairs' => array_chunk($pairs, max(1, (int) ceil(count($pairs) / (int) ($part['choices']['columns'] ?? 1))))];
    }

    private function only(array $part, array $answers, string $between): array
    {
        return array_values(array_filter(array_map(fn ($i) => $answers[$i['item']] === '' ? null : ($i['own'] ? $i['say'].$between : '').$answers[$i['item']], $part['items'])));
    }

    private function year(TermResult $result): string
    {
        return $result->enrollment->academicSession->name ?? AcademicSession::current()?->name ?? '';
    }

    private function student(array $part, array $data): array
    {
        $student = $data['student'];
        $result = $data['termResult'];
        $facts = $data['facts'];
        $born = $student->date_of_birth ? Carbon::parse($student->date_of_birth) : null;
        $answers = [
            'name' => $student->full_name, 'matricule' => $student->student_id, 'class' => $data['classSection']->name,
            'year' => $this->year($result), 'term' => $data['term']->name,
            'birth_date' => $born?->format('d/m/Y'), 'birth_place' => $student->place_of_birth,
            // Not known: the question is left out, not answered with a line.
            'age' => $born && $data['term']->end_date ? (int) floor($born->diffInYears(Carbon::parse($data['term']->end_date))).' '.__('yrs') : false,
            'sex' => $student->gender ? __(ucfirst($student->gender)) : '',
            'class_teacher' => $data['classSection']->classTeacher?->full_name,
            'repeater' => ($facts['repeater'] ?? null) === null ? '—' : ($facts['repeater'] ? __('Yes') : __('No')),
            'size' => $facts['size'] ?? $result->total_students,
        ];
        $cells = collect($part['items'])->where('item', '!=', 'photo')->reject(fn ($i) => $answers[$i['item']] === false)
            ->map(fn ($i) => [$i['say'], (string) $answers[$i['item']]])->values()->all();
        $columns = (int) $part['choices']['columns'];
        $photo = collect($part['items'])->contains('item', 'photo');

        return [
            'photo' => $photo ? $this->file($student->photo, $data['pdfMode']) : null,
            'photo_place' => $photo && $data['sample'],
            // Small labels are read along the line; label and answer, down the column.
            'cells' => $part['choices']['look'] === 'above' ? array_chunk($cells, $columns) : array_chunk($cells, max(1, (int) ceil(count($cells) / $columns))),
        ];
    }

    private function file(?string $path, bool $pdf): ?string
    {
        return $path && file_exists(public_path('storage/'.$path)) ? ($pdf ? public_path('storage/'.$path) : asset('storage/'.$path)) : null;
    }

    /** Every subject weighted the same: the coefficient says nothing, so it and its totals come off the card. */
    private function weighted(TermResult $result): bool
    {
        return $result->subjectResults->contains(fn ($r) => (float) $r->coefficient !== 1.0);
    }

    private function performance(array $part, array $data): ?array
    {
        $result = $data['termResult'];
        $average = $result->term_average;
        if (! $this->weighted($result)) {
            // A class without coefficients is told how many subjects instead.
            $said = array_filter($part['items'], fn ($i) => ! in_array($i['item'], ['weighted', 'coefficients'], true));
            if (count($said) < count($part['items']) && ! collect($said)->contains('item', 'subjects')) {
                $said[] = ['item' => 'subjects', 'say' => __('Subjects')];
            }
            $part['items'] = array_values($said);
        }

        return $this->pairs($part, [
            'average' => $average === null ? '-' : [$this->number($average, $data).' / '.$result->outOf(), (float) $average < $result->passMark() ? 'fail' : 'pass'],
            'grade' => $result->overall_grade, 'letter' => $data['facts']['rating'][0],
            'rank' => ($result->class_rank ?? '-').' / '.$result->total_students,
            'weighted' => $this->number($result->total_weighted_score, $data), 'coefficients' => $this->number($result->total_coefficient, $data, 1),
            'subjects' => $result->subjectResults->count(),
        ]);
    }

    /** 12.5 as "12.50"; on a card in the language of a French class, "12,50". */
    private function number(float|string|null $number, array $data, int $digits = 2): string
    {
        return $number === null ? '—' : $this->comma(number_format((float) $number, $digits, '.', ''), $data);
    }

    private function comma(string $number, array $data): string
    {
        return $data['page']['language'] === 'section' && app()->getLocale() === 'fr' ? str_replace('.', ',', $number) : $number;
    }

    // ------------------------------------------------------- the table of marks

    /** @return array{columns: array<int, array<string, mixed>>, rows: array<int, array<int, array<string, mixed>>>, total: ?array<int, array{0: string, 1: string}>, before: int} */
    private function subjects(string $card, array $part, array $data, Collection $sequences): array
    {
        $result = $data['termResult'];
        $outOf = $result->outOf();
        $weighted = $this->weighted($result);
        $columns = [];
        foreach ($part['items'] as $i) {
            if (! $weighted && in_array($i['item'], ['coefficient', 'weighted'], true)) {
                continue;
            }
            $column = [
                'item' => $i['item'], 'say' => $i['say'], 'span' => 1, 'left' => in_array($i['item'], ['subject', 'competences', 'teacher', 'remark', 'acquired'], true),
                'share' => self::SHARES[$i['item']] * match ($i['size']) { 'narrow' => 0.7, 'wide' => 1.5, default => 1 },
            ];
            if ($i['item'] === 'sequences') {
                // No sequence yet: the two of any term.
                foreach ($sequences->isEmpty() ? [1, 2] : $sequences->values() as $n => $sequence) {
                    $say = is_int($sequence) ? ($sequence === 1 ? __('Seq 1') : __('Seq 2')) : $sequence->name;
                    $columns[] = ['say' => $i['own'] ? $i['say'].' '.(is_int($sequence) ? $sequence : $sequence->sequence_number) : $say, 'n' => $n + 1, 'sequence' => is_int($sequence) ? null : $sequence] + $column;
                }

                continue;
            }
            if ($i['item'] === 'competences') {
                $columns[] = $column;
                $columns[] = ['item' => 'mark', 'say' => __('Mark'), 'out' => $outOf, 'share' => self::SHARES['sequences'] * 0.85, 'left' => false, 'span' => 1];

                continue;
            }
            if ($i['item'] === 'average' && $card === 'competence') {
                $column['out'] = $outOf;
            }
            $columns[] = $column;
        }
        $whole = array_sum(array_column($columns, 'share'));
        $columns = array_map(fn ($c) => ['width' => round($c['share'] * 100 / $whole, 2)] + $c, $columns);

        $subjects = $data['facts']['subjects'];
        $subjects = match ($part['choices']['order']) {
            'coefficient' => $subjects->sortByDesc(fn ($s) => (float) $s['result']->coefficient),
            'best' => $subjects->sortByDesc(fn ($s) => $s['result']->term_average === null ? -1 : (float) $s['result']->term_average),
            default => $subjects,
        };
        $rows = $subjects->values()->map(fn ($s, $n) => array_map(fn ($c) => $this->cell($c, $s, $n + 1, $part, $data), $columns))->all();

        return ['columns' => $columns, 'rows' => $rows, 'letters' => CompetenceScale::levels()] + $this->totals($part, $columns, $data);
    }

    /** @return array{0: string, 1: string}|array<string, mixed> what a cell says and how it is written */
    private function cell(array $column, array $subject, int $n, array $part, array $data): array
    {
        /** @var SubjectTermResult $r */
        $r = $subject['result'];
        $pass = $data['termResult']->passMark();
        $absent = $r->grade === 'ABS';
        $failed = $absent || ($r->term_average !== null && (float) $r->term_average < $pass);

        return match ($column['item']) {
            'number' => [(string) $n, ''],
            'subject' => [$r->subject->name, 'name', $part['choices']['under'] === 'teacher' ? $r->teacher_name : null],
            'competences' => ['lines' => array_map(fn ($line) => [
                $line['what'] ?? $line['sequence'] ?? '',
                $line['absent'] ? __('ABS') : ($line['mark'] === null ? '-' : $this->number($line['mark'], $data)),
                $line['absent'] || ($line['mark'] !== null && (float) $line['mark'] < $pass) ? 'fail' : '',
            ], $subject['lines'])],
            'mark' => [],
            'sequences' => $this->sequenceMark($column, $r, $absent, $pass, $data),
            'coefficient' => [$this->number($r->coefficient, $data, 1), ''],
            'weighted' => [$r->weighted_score === null ? '-' : $this->number($r->weighted_score, $data), ''],
            'average' => [$absent ? __('ABS') : ($r->term_average === null ? '-' : $this->number($r->term_average, $data)), $failed ? 'fail' : ($r->term_average === null ? '' : 'pass')],
            'rank' => $r->subject_rank ? [(string) $r->subject_rank, 'strong', '/'.$r->subject_total_students] : ['-', ''],
            'letter' => [$subject['rating'][0], 'strong'],
            'range' => [$subject['range'] ? $this->number($subject['range'][0], $data)."\u{a0}–\u{a0}".$this->number($subject['range'][1], $data) : '', ''],
            'teacher' => [$r->teacher_name ?? '-', 'small'],
            'remark' => [match (true) {
                $absent => __('Absent'),
                $r->term_average !== null => StockName::show($r->remark ?? GradeScale::getGrade((float) $r->term_average)?->description) ?? '-',
                default => '-',
            }, $failed ? 'small failed' : 'small'],
            'acquired' => [$subject['rating'][1] ? CompetenceScale::levels()[$subject['rating'][1]][0] : '', 'sign'],
            'visa' => ['', 'sign'],
        };
    }

    private function sequenceMark(array $column, SubjectTermResult $r, bool $absent, float $pass, array $data): array
    {
        // By sequence, not by position: a term may have more than three.
        $kept = (array) $r->sequence_scores;
        $id = $column['sequence']?->id;
        if ($absent || ($id && in_array($id, $r->resolved_weights['absent'] ?? []))) {
            return [__('ABS'), 'fail'];
        }
        $mark = $id && array_key_exists($id, $kept) ? $kept[$id] : ($kept === [] ? $r->{'sequence_'.$column['n'].'_score'} : null);

        return [$mark === null ? '-' : $this->comma(SchoolSetting::writeMark($mark), $data), $mark !== null && (float) $mark < $pass ? 'fail' : ''];
    }

    /** The last line: its word, then the totals under their own columns, wherever the school has put them. */
    private function totals(array $part, array $columns, array $data): array
    {
        $result = $data['termResult'];
        $average = $result->term_average;
        $said = [
            'coefficient' => [$this->number($result->total_coefficient, $data, 1), ''], 'weighted' => [$this->number($result->total_weighted_score, $data), ''],
            'average' => $average === null ? ['-', ''] : [$this->number($average, $data).'/'.$result->outOf(), (float) $average < $result->passMark() ? 'fail' : 'pass'],
        ];
        $total = array_map(fn ($c) => $said[$c['item']] ?? ['', ''], $columns);
        $before = 0;
        while ($before < count($total) && $total[$before][0] === '') {
            $before++;
        }

        // Nothing to add up, or no room before it for the word.
        return $part['choices']['total'] === 'no' || $before === count($total) ? ['total' => null, 'before' => 0] : ['total' => array_slice($total, $before), 'before' => $before];
    }

    // ------------------------------------------------------- the sample

    /**
     * A card of nobody, with the subjects of the class, to show a layout
     * before any marks are in and without opening a child's results.
     */
    public function sample(Form $form, string $card, array $layout): string
    {
        $screen = app()->getLocale();
        app()->setLocale($this->language($form, $layout));
        try {
            return $this->sampleOf($form, $card, $layout);
        } finally {
            app()->setLocale($screen);
        }
    }

    private function sampleOf(Form $form, string $card, array $layout): string
    {
        $scale = (float) (SchoolSetting::current()?->max_mark ?? 20) / 20;
        $term = Term::current() ?? (new Term)->forceFill(['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18']);
        $sequences = $term->exists ? app(TermResultCalculator::class)->sequencesFor($form->id, $term->id)->values() : collect();
        if ($sequences->isEmpty()) {
            $sequences = collect([1, 2])->map(fn ($n) => (new Sequence)->forceFill(['id' => $n, 'sequence_number' => $n, 'name' => 'Sequence '.$n]));
        }
        $teacher = (new User)->forceFill(['first_name' => __('Sample'), 'last_name' => __('Teacher')]);
        $class = (new ClassSection)->forceFill(['name' => $form->name.' A'])->setRelation('form', $form)->setRelation('classTeacher', $teacher);
        $student = (new Student)->forceFill(['first_name' => __('Sample'), 'last_name' => __('Student'), 'student_id' => 'ABC260001', 'gender' => 'female', 'place_of_birth' => 'Bamenda',
            'date_of_birth' => now()->subYears(match ($form->level) { 'nursery' => 4, 'primary' => 8, 'first_cycle' => 13, default => 17 })->startOfYear()]);
        $place = (new StudentEnrollment)->forceFill(['residence_type' => 'day'])->setRelation('student', $student)->setRelation('classSection', $class)
            ->setRelation('academicSession', AcademicSession::current() ?? (new AcademicSession)->forceFill(['name' => '2026/2027']));

        $marks = [14.5, 7.25, 12, 16, 9.5, 11, 13.25, 5.75, 18, 10, 12.5, 15];
        $written = [__('Solve everyday problems with what was taught'), __('Explain a result and defend it')];
        $results = $texts = $ranges = [];
        foreach ($card === 'nursery' ? [] : $this->sampleSubjects($form) as $n => $subject) {
            $mark = $marks[$n % 12] * $scale;
            $scores = $sequences->mapWithKeys(fn ($s, $i) => [$s->id => max(0, $mark + ($i % 2 ? 1 : -1) * $scale)])->all();
            $coefficient = (float) ($subject->pivot->coefficient ?? $subject->getAttribute('sample_coefficient') ?? 1);
            $results[] = (new SubjectTermResult)->forceFill([
                'subject_id' => $subject->id, 'coefficient' => $coefficient, 'term_average' => $mark, 'weighted_score' => $mark * $coefficient, 'sequence_scores' => $scores,
                'grade' => GradeScale::getGrade($mark)?->grade, 'subject_rank' => $n % 9 + 1, 'subject_total_students' => 42, 'teacher_name' => $teacher->full_name,
            ])->setRelation('subject', $subject);
            $ranges[$subject->id] = [max(0, $mark - 5 * $scale), min(20 * $scale, $mark + 2 * $scale)];
            foreach ($sequences as $i => $s) {
                $texts[$subject->id.':'.$s->id] = $written[$i % 2];
            }
        }
        $results = collect($results);
        $coefficients = $results->sum(fn ($r) => (float) $r->coefficient);
        $points = $results->sum(fn ($r) => (float) $r->weighted_score);
        $average = $coefficients > 0 ? round($points / $coefficients, 2) : null;
        $result = (new TermResult)->forceFill([
            'term_average' => $average, 'total_weighted_score' => $points, 'total_coefficient' => $coefficients, 'overall_grade' => $average === null ? null : GradeScale::getGrade($average)?->grade,
            'class_rank' => 9, 'total_students' => 42, 'class_average' => 10.8 * $scale, 'highest_average' => 16.4 * $scale, 'lowest_average' => 6.2 * $scale,
            'days_present' => 61, 'days_absent' => 2, 'total_school_days' => 63, 'conduct' => 'good',
            'class_teacher_remark' => __('The remark of the class teacher is printed here.'), 'principal_remark' => __('The remark of the head of the school is printed here.'),
            'discipline' => ['unjustified' => 2, 'justified' => 4, 'late' => 1, 'detention' => 0, 'exclusion_days' => 0],
        ])->setRelation('enrollment', $place)->setRelation('term', $term)->setRelation('subjectResults', new \Illuminate\Database\Eloquent\Collection($results->all()))
            ->setRelation('councilEntry', (new ClassCouncilEntry)->forceFill(['award' => ClassCouncilEntry::HONOUR_ROLL]));

        return $this->draw($card, $result, $layout, $sequences, [
            'figures' => fn () => $this->competences->of($result, $sequences, [
                'written' => collect($texts), 'ranges' => $ranges, 'averages' => collect([16.4, 13, 12.1, 11, 10.5, 9.2, 6.2])->map(fn ($a) => $a * $scale), 'size' => 42, 'repeater' => false,
            ]),
            'nursery' => fn () => ['nursery' => $this->sampleRatings($form), 'size' => 24, 'repeater' => false],
            'next' => fn () => now()->addWeeks(3),
        ], pdf: false, bar: false, sample: true);
    }

    /** The subjects of the class, or some, for a class whose subjects are not in yet. @return Collection<int, Subject> */
    private function sampleSubjects(Form $form): Collection
    {
        $subjects = $form->subjects()->where('is_active', true)->orderBy('name')->get()->unique('id')->take(16)->values();

        return $subjects->count() > 4 ? $subjects : collect([
            [__('English Language'), 5], [__('French'), 3], [__('Mathematics'), 5], [__('Biology'), 3], [__('Geography'), 2], [__('Chemistry'), 3], [__('Citizenship Education'), 2], [__('Physical Education'), 1],
        ])->map(fn ($s, $n) => (new Subject)->forceFill(['id' => $n + 1, 'name' => $s[0], 'sample_coefficient' => $s[1]]));
    }

    /** @return array{areas: Collection, counts: array<string, int>, total: int, previous: array<int, string>} */
    private function sampleRatings(Form $form): array
    {
        $areas = $this->nursery->competencesFor($form);
        if ($areas->isEmpty()) {
            $areas = collect([1, 2, 3, 4])->map(fn ($a) => (object) ['name' => __('Learning area :n', ['n' => $a]), 'competences' => collect([1, 2, 3, 4])
                ->map(fn ($c) => (object) ['id' => $a * 10 + $c, 'description' => __('What the child is learning to do')])]);
        }
        $counts = array_fill_keys(NurseryAssessment::RATINGS, 0) + ['unrated' => 0];
        $n = 0;
        foreach ($areas as $area) {
            foreach ($area->competences as $competence) {
                $competence->rating = [NurseryAssessment::ACQUIRED, NurseryAssessment::ACQUIRED, NurseryAssessment::DEVELOPING, NurseryAssessment::ACQUIRED, NurseryAssessment::NOT_YET][$n++ % 5];
                $counts[$competence->rating]++;
            }
        }

        return ['areas' => $areas, 'counts' => $counts, 'total' => $n, 'previous' => []];
    }
}
