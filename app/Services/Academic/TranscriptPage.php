<?php

namespace App\Services\Academic;

use App\Models\IssuedDocument;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\TranscriptKind;
use App\Support\CardLayout;
use App\Support\ReportPaper;
use Illuminate\Support\Collection;

/**
 * A transcript drawn as the school arranged it (CardLayout, card "transcript"),
 * on the paper it prints on: the same lines, frames, headings and inks as its
 * report cards (admin.report-cards._style), with the years side by side in
 * place of the sequences of one term.
 *
 * The paper is that of the report cards of the class the student was last in
 * (ReportPaper::of), unless the transcript has a colour of its own. As on a
 * card, the colour is the paper's: on the screen it is shown, printed it is
 * not; the ink is chosen to read on it.
 */
class TranscriptPage
{
    /** Shares of the width of the table. */
    private const SHARES = ['number' => 4, 'subject' => 24, 'overall' => 9];

    public function __construct(private Transcript $transcripts) {}

    /**
     * Every transcript of these students, ready for DomPDF, each entered in
     * the register as it is drawn.
     *
     * @param  iterable<Student>  $students
     * @return array{html: string, turn: string}
     */
    public function forPdf(iterable $students, TranscriptKind $kind): array
    {
        return $this->inItsLanguage($kind, function () use ($students, $kind) {
            $pages = collect($students)->map(function (Student $student) use ($kind) {
                $page = $this->transcripts->for($student, $kind);
                $page['issued'] = IssuedDocument::issue(IssuedDocument::TRANSCRIPT, $student, [
                    __('Document') => $kind->name,
                    __('Student') => $student->full_name,
                    __('Matricule') => $student->student_id,
                    __('Date of birth') => $student->date_of_birth?->format('d/m/Y'),
                    __('Years') => collect($page['years'])->map(fn ($y) => trim($y['form'].' '.$y['session']))->implode(', '),
                ]);

                return $page;
            });

            return $this->draw($pages, $kind, $kind->arrangement(), pdf: true);
        });
    }

    /** A transcript of nobody, arranged as on the screen and not kept yet. */
    public function sample(TranscriptKind $kind, array $layout): string
    {
        return $this->inItsLanguage($kind, function () use ($kind, $layout) {
            $page = $this->transcripts->sample($kind);
            $page['issued'] = (new IssuedDocument)->forceFill(['serial' => 'TR-'.now()->year.'-0001', 'verify_code' => 'SAMPLE0000', 'issued_at' => now()]);

            return $this->draw(collect([$page]), $kind, $layout, pdf: false, sample: true)['html'];
        });
    }

    /** @template T @param callable(): T $then @return T */
    private function inItsLanguage(TranscriptKind $kind, callable $then): mixed
    {
        $was = app()->getLocale();
        app()->setLocale($kind->language);
        try {
            return $then();
        } finally {
            app()->setLocale($was);
        }
    }

    /** @param Collection<int, array<string, mixed>> $pages @return array{html: string, turn: string} */
    private function draw(Collection $pages, TranscriptKind $kind, array $layout, bool $pdf, bool $sample = false): array
    {
        $page = $layout['page'];
        $years = (int) $pages->max(fn ($p) => count($p['years']));
        $page['turn'] = $page['turn'] === 'auto' ? ($years > 4 ? 'landscape' : 'portrait') : $page['turn'];

        $first = $pages->first();
        $colour = $page['paper'] === 'report' ? ReportPaper::of(collect($first['years'] ?? [])->pluck('form_model')->filter()->last()) : $page['paper'];
        $z = fn (float $px) => round($px * ['small' => 0.9, 'normal' => 1, 'large' => 1.15][$page['size']], 1).'px';
        $data = [
            'card' => 'transcript', 'kind' => $kind, 'school' => SchoolSetting::current(), 'pdfMode' => $pdf, 'sample' => $sample,
            'page' => $page, 'paper' => ReportPaper::look($colour), 'z' => $z,
            'many' => (int) $pages->max(fn ($p) => count($p['subjects'])) + 4,
        ];
        $data['sheets'] = $pages->map(fn ($p) => ['student' => $p['student'], 'rows' => $this->rows($layout, $p, $kind, $data)])->all();

        return ['html' => view('admin.transcripts.document', $data)->render(), 'turn' => $page['turn']];
    }

    /** The lines of one transcript: parts that fit beside one another share one. */
    private function rows(array $layout, array $page, TranscriptKind $kind, array $data): array
    {
        $all = CardLayout::parts('transcript', $this->isPrimary($page));
        $rows = [];
        $taken = 100;
        foreach ($layout['parts'] as $part) {
            if (! $part['on']) {
                continue;
            }
            $known = $all[$part['part']];
            $part['title'] ??= $part['part'] === 'title' ? $kind->name : ($known['title'] ?? null);
            $part['text'] ??= $known['text'] ?? null;
            $part['items'] = array_values(array_map(fn ($i) => $i + ['own' => $i['label'] !== null, 'say' => $i['label'] ?? $known['items'][$i['item']]],
                array_filter($part['items'], fn ($i) => $i['on'])));
            $says = $this->says($part, $page, $kind, $data);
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

    private function isPrimary(array $page): bool
    {
        return collect($page['years'])->pluck('form_model')->filter()->last()?->school_level === 'nursery_primary';
    }

    /** What one part prints; null when it has nothing to say. */
    private function says(array $part, array $page, TranscriptKind $kind, array $data): ?array
    {
        $words = fn (?string $text) => $text === null || $text === '' ? null : ['text' => $text];

        return match ($part['part']) {
            'letterhead' => [],
            'title' => ['under' => $kind->exam_name && $part['items'] !== []
                ? [$part['items'][0]['own'] ? $part['items'][0]['say'].' '.$kind->exam_name : __('Prepared for: :exam', ['exam' => $kind->exam_name])] : []],
            'student' => $this->student($part, $page, $data),
            'subjects' => $page['years'] === [] ? ['none' => __('This student has no year in the classes this transcript covers.')] : $this->table($part, $page, $data),
            'key' => ['text' => implode("\n", array_filter([
                ($part['text'] ?? '') !== '' ? $part['text'] : __('Marks are out of :max. A subject\'s mark for a year is the mean of its term marks; underlined marks are below the pass mark of :pass. ×2 is the subject\'s coefficient that year.', [
                    'max' => $page['out_of'], 'pass' => SchoolSetting::writeMark($page['pass_mark']),
                ]),
                $page['unfinished'] ? '* '.__('The year is not over: the average of the terms so far.') : null,
                $kind->footer_note,
            ]))],
            'head_remark' => ['lines' => []],
            'signatures' => $part['items'] === [] ? null : ['places' => array_map(fn ($i) => [$i['say'], null], $part['items'])],
            'printed_on' => $words(now()->translatedFormat('j F Y')),
            'issued' => isset($page['issued']) ? ['issued' => $page['issued']] : null,
            default => $words($part['text']),
        };
    }

    private function student(array $part, array $page, array $data): array
    {
        /** @var Student $student */
        $student = $page['student'];
        $sessions = collect($page['years'])->pluck('session')->filter();
        $answers = [
            'name' => $student->full_name, 'matricule' => $student->student_id,
            'birth_date' => $student->date_of_birth?->translatedFormat('j F Y'), 'birth_place' => $student->place_of_birth,
            'sex' => $student->gender ? __(ucfirst($student->gender)) : '', 'nationality' => $student->nationality,
            'admitted' => $student->admission_date?->translatedFormat('j F Y'),
            'series' => $page['series'] ?? '—',
            'years' => $sessions->isEmpty() ? '' : $sessions->first().($sessions->count() > 1 ? ' – '.$sessions->last() : ''),
        ];
        // The series is called as the school calls it there.
        $items = array_map(fn ($i) => $i['item'] === 'series' && ! $i['own'] && $data['kind']->series_label ? ['say' => $data['kind']->series_label] + $i : $i, $part['items']);
        // Not known: the line is left out, not answered with nothing.
        $cells = collect($items)->where('item', '!=', 'photo')->reject(fn ($i) => ($answers[$i['item']] ?? '') === '' && $i['item'] !== 'name')
            ->map(fn ($i) => [$i['say'], (string) $answers[$i['item']]])->values()->all();
        $columns = (int) $part['choices']['columns'];
        $photo = collect($items)->contains('item', 'photo');
        $file = $student->photo && file_exists(public_path('storage/'.$student->photo)) ? ($data['pdfMode'] ? public_path('storage/'.$student->photo) : asset('storage/'.$student->photo)) : null;

        return [
            'photo' => $photo ? $file : null,
            'photo_place' => $photo && $data['sample'],
            'cells' => $part['choices']['look'] === 'above' ? array_chunk($cells, $columns) : array_chunk($cells, max(1, (int) ceil(count($cells) / $columns))),
        ];
    }

    /** @return array{columns: list<array<string, mixed>>, rows: list<list<array{0: string, 1: string, 2?: string}>>, foot: list<list<array{0: string, 1: string}>>} */
    private function table(array $part, array $page, array $data): array
    {
        $kind = $data['kind'];
        $on = collect($part['items'])->keyBy('item');
        $years = $page['years'];
        $heading = $part['choices']['heading'];

        $columns = [];
        foreach ($part['items'] as $i) {
            $size = match ($i['size']) { 'narrow' => 0.7, 'wide' => 1.5, default => 1 };
            if ($i['item'] === 'marks') {
                foreach ($years as $n => $year) {
                    $columns[] = ['item' => 'year', 'n' => $n, 'share' => 12 * $size, 'left' => false, 'say' => match ($heading) {
                        'class' => $year['form'] ?? $year['class'], 'year' => $year['session'], default => ($year['form'] ?? $year['class']),
                    }, 'under' => $heading === 'both' ? $year['session'] : null];
                }
            } elseif (isset(self::SHARES[$i['item']])) {
                $columns[] = ['item' => $i['item'], 'share' => self::SHARES[$i['item']] * $size, 'left' => $i['item'] === 'subject', 'say' => $i['say'], 'under' => null];
            }
        }
        $whole = array_sum(array_column($columns, 'share'));
        $columns = array_map(fn ($c) => ['width' => round($c['share'] * 100 / $whole, 2)] + $c, $columns);

        $subjects = collect($page['subjects']);
        if ($part['choices']['order'] === 'best') {
            $subjects = $subjects->sortByDesc(fn ($s) => $s['overall'] ?? -1);
        }
        $coefficient = $on->has('coefficient');
        $rows = $subjects->values()->map(fn ($s, $n) => array_map(fn ($c) => match ($c['item']) {
            'number' => [(string) ($n + 1), ''],
            'subject' => [$s['name'], 'name'],
            'overall' => [$this->number($s['overall'], $kind), 'strong'],
            'year' => ($m = $s['marks'][$c['n']] ?? null) === null ? ['—', ''] : [
                $this->number($m, $kind), $m < $page['pass_mark'] ? 'fail' : '',
                $coefficient && ($s['coefficients'][$c['n']] ?? null) ? ' ×'.rtrim(rtrim(number_format((float) $s['coefficients'][$c['n']], 1, '.', ''), '0'), '.') : '',
            ],
        }, $columns))->all();

        // The year's own lines under the subjects, in the school's order and words,
        // each figure under its year wherever the school has put the columns.
        $foot = [];
        foreach ($part['items'] as $i) {
            $values = match ($i['item']) {
                'average' => array_map(fn ($y) => $y['average'] === null ? ['—', ''] : [$this->number($y['average'], $kind).($y['so_far'] ? '*' : ''), $y['average'] < $page['pass_mark'] ? 'fail' : ''], $years),
                'rank' => array_map(fn ($y) => [$y['rank'] ? $y['rank'].($y['of'] ? ' / '.$y['of'] : '') : '—', ''], $years),
                'absent' => array_map(fn ($y) => [(string) ($y['absent'] ?? '—'), ''], $years),
                'decision' => array_map(fn ($y) => [$y['decision'] ?? '—', ''], $years),
                default => null,
            };
            if ($values !== null) {
                $foot[] = array_map(fn ($c) => match ($c['item']) {
                    'year' => $values[$c['n']],
                    'subject' => [$i['say'], 'name'],
                    default => ['', ''],
                }, $columns);
            }
        }

        return ['columns' => $columns, 'rows' => $rows, 'foot' => $foot];
    }

    /** 12.5 as "12.50"; on a French transcript, "12,50". */
    private function number(float|string|null $number, TranscriptKind $kind): string
    {
        if ($number === null) {
            return '—';
        }
        $written = number_format((float) $number, 2, '.', '');

        return $kind->language === 'fr' ? str_replace('.', ',', $written) : $written;
    }
}
