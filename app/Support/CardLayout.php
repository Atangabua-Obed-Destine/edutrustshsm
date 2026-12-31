<?php

namespace App\Support;

use App\Models\Form;
use App\Models\Setting;
use App\Services\CompetenceCard;
use App\Services\NurseryAssessmentService;

/**
 * What is on a report card and where: the school arranges it.
 *
 * A card is a list of parts, printed in order. A part has a width: those that
 * fit beside one another share a line. A part may have lines or columns of
 * its own, each printed or not, in the school's order and words.
 *
 * The three cards (marks, competency, nursery) are the layouts a school
 * starts from. What it changes is kept for a part of the school, English or
 * French classes apart (a heading typed in English is not for a bulletin),
 * or for one class.
 */
class CardLayout
{
    public const CARDS = ['marks', 'competence', 'nursery'];

    /** How much of a line a part takes, in hundredths. */
    public const WIDTHS = [100, 75, 67, 60, 50, 40, 33, 25];

    /** Of the whole card: what may be chosen, the usual first. */
    private const PAGE = [
        'size' => ['normal', 'small', 'large'], 'space' => ['normal', 'tight', 'roomy'], 'turn' => ['portrait', 'landscape'],
        'language' => ['screen', 'section'], 'watermark' => ['no', 'yes'],
    ];

    /**
     * Of a transcript (App\Services\Academic\TranscriptPage): its language is
     * the transcript's own, the sheet turns by itself when the years would not
     * fit upright, and the paper is that of its classes' report cards unless
     * the school picks another.
     */
    private static function pageOf(string $card): array
    {
        return $card === 'transcript'
            ? ['size' => self::PAGE['size'], 'space' => self::PAGE['space'], 'turn' => ['auto', 'portrait', 'landscape'], 'watermark' => self::PAGE['watermark'], 'paper' => ['report', ...ReportPaper::colours()]]
            : self::PAGE;
    }

    // ------------------------------------------------------- which one a class has

    /** The card a class is given: a nursery report, the competency card where the school chose it, else the marks card. */
    public static function cardOf(?Form $form): string
    {
        return match (true) {
            $form !== null && NurseryAssessmentService::isNursery($form) => 'nursery',
            CompetenceCard::usedBy($form) => 'competence',
            default => 'marks',
        };
    }

    /** The cards a class may be given. @return array<int, string> */
    public static function cardsFor(Form $form): array
    {
        return match (true) {
            NurseryAssessmentService::isNursery($form) => ['nursery'],
            in_array($form->level, CompetenceCard::LEVELS, true) => ['marks', 'competence'],
            default => ['marks'],
        };
    }

    /** The layout of a class: its own, else that of its part of the school, else the one we start from. */
    public static function of(Form $form, ?string $card = null): array
    {
        $card ??= self::cardOf($form);
        foreach ([self::ofClass($form), self::ofLevel($form)] as $scope) {
            if (is_array($kept = setting(self::setting($card, $scope)))) {
                return self::clean($card, $kept);
            }
        }

        return self::original($card);
    }

    public static function ofClass(Form $form): string
    {
        return 'class.'.$form->id;
    }

    public static function ofLevel(Form $form): string
    {
        return $form->level.'.'.($form->education_system ?: 'english');
    }

    public static function setting(string $card, string $scope): string
    {
        return "report_card.layout.$card.$scope";
    }

    public static function isOwn(string $card, string $scope): bool
    {
        return is_array(setting(self::setting($card, $scope)));
    }

    /** @param array<string, mixed>|null $layout null: as we start from */
    public static function keep(string $card, string $scope, ?array $layout): void
    {
        Setting::put(self::setting($card, $scope), $layout === null ? null : self::clean($card, $layout), 'report-card-layout', 'json');
    }

    /**
     * What a layout may be arranged for: each part of the school (its English
     * and its French classes apart where it has both), then each class.
     *
     * @return array<string, array{label: string, form: Form, class: bool}>
     */
    public static function scopes(): array
    {
        $forms = Form::active()->whereIn('level', ReportPaper::levels())->ordered()->orderBy('name')->get();
        $levels = $classes = [];
        foreach (ReportPaper::levels() as $level) {
            $here = $forms->where('level', $level);
            $systems = $here->groupBy(fn ($f) => $f->education_system ?: 'english');
            foreach ($systems as $system => $of) {
                $label = ReportPaper::levelLabel($level);
                if ($systems->count() > 1) {
                    $label .= ' — '.($system === 'french' ? __('French classes') : __('English classes'));
                }
                $levels[self::ofLevel($of->first())] = ['label' => $label, 'form' => $of->first(), 'class' => false];
            }
            foreach ($here as $form) {
                $classes[self::ofClass($form)] = ['label' => __('Only :class', ['class' => $form->name]), 'form' => $form, 'class' => true];
            }
        }

        return $levels + $classes;
    }

    /** Whether a part, or a line or column of it, is on the card. */
    public static function shows(array $layout, string $part, ?string $item = null): bool
    {
        $found = collect($layout['parts'])->firstWhere('part', $part);

        return $found && $found['on'] && ($item === null || (bool) (collect($found['items'])->firstWhere('item', $item)['on'] ?? false));
    }

    // ------------------------------------------------------- what a card may have

    /** The layout we start from, complete. */
    public static function original(string $card): array
    {
        return self::clean($card, match ($card) {
            'transcript' => self::transcript(),
            'competence' => self::competence(),
            'nursery' => self::nursery(),
            default => self::marks(),
        });
    }

    /**
     * Every part a card may have:
     *  name     what the arranging screen calls it
     *  title    its printed heading, when it has one
     *  items    its lines or columns, with their printed words
     *  needs    those of its items that cannot be taken off
     *  silent   those of its items that print no label
     *  choices  what else may be chosen: choice => [name, [value => label]], the usual first
     *  text     it is words the school writes: those printed when it wrote none
     *  always   it cannot be taken off
     *  wide     it always takes the whole line
     *
     * @return array<string, array<string, mixed>>
     */
    public static function parts(string $card, bool $primary = false): array
    {
        if ($card === 'transcript') {
            return self::transcriptParts($primary);
        }
        $head = $primary || $card === 'nursery';
        $nursery = $card === 'nursery';
        $size = $head ? __('Pupils in the class') : __('Students in the class');
        $side = ['middle' => __('In the middle'), 'left' => __('On the left'), 'right' => __('On the right')];
        $room = ['room' => [__('Room to write'), ['30' => __('Small'), '45' => __('Medium'), '65' => __('Large')]]];

        $common = [
            'letterhead' => ['name' => __('School letterhead'), 'wide' => true, 'choices' => [
                'head' => [__('Print it'), ['print' => __('Yes'), 'space' => __('No, the paper has it already: leave room')]],
                'room' => [__('Room to leave'), ['40' => '40 mm', '30' => '30 mm', '50' => '50 mm', '60' => '60 mm']],
            ]],
            'title' => ['name' => __('Title of the card'), 'title' => match ($card) {
                'marks' => __('Term Report Card'),
                'competence' => __('Report Card'),
                default => __('Nursery Progress Report'),
            }, 'items' => ['term' => __('Term'), 'year' => __('Academic Year')], 'choices' => ['side' => [__('Where'), $side]]],
            'student' => ['name' => __("The student's details"), 'needs' => ['name'], 'silent' => ['photo'], 'items' => [
                'photo' => __('Photo'), 'name' => __('Full Name'), 'matricule' => __('Matricule'), 'class' => __('Class'), 'year' => __('Academic Year'),
                'term' => __('Term'), 'birth_date' => __('Date of Birth'), 'birth_place' => __('Place of Birth'), 'age' => __('Age'), 'sex' => __('Gender'),
                'class_teacher' => __('Class Teacher'), 'repeater' => __('Repeating the class'), 'size' => $size,
            ], 'choices' => [
                'look' => [__('How it is written'), ['above' => __('Small label above'), 'beside' => __('Label, then the answer')]],
                'columns' => [__('Side by side'), ['5' => '5', '1' => '1', '2' => '2', '3' => '3', '4' => '4', '6' => '6']],
                'photo_side' => [__('Photo'), ['left' => $side['left'], 'right' => $side['right']]],
            ]],
        ];

        $results = $nursery ? [
            'rating_key' => ['name' => __('What the ratings mean')],
            'areas' => ['name' => __('The learning areas and ratings'), 'always' => true, 'wide' => true, 'choices' => [
                'columns' => [__('Side by side'), ['2' => '2', '1' => '1']],
            ]],
            'glance' => ['name' => __('This term at a glance'), 'title' => __('This term at a glance')],
            'how_to_read' => ['name' => __('How to read this report'), 'title' => __('How to read this report'),
                'text' => __('Children grow at their own pace. A competence still in progress is a competence being learned, and the class teacher will keep working on it. There is no mark and no position in class at this age.')],
        ] : [
            'subjects' => ['name' => __('The table of marks'), 'always' => true, 'wide' => true, 'needs' => ['subject'], 'columns' => true, 'items' => array_filter([
                'number' => __('S/N'),
                'subject' => __('Subject'),
                'competences' => $card === 'competence' ? __('Competencies assessed') : null,
                'sequences' => __('Mark of each sequence'),
                'coefficient' => __('Coeff'),
                'weighted' => $card === 'competence' ? __('Average × coeff') : __('Total'),
                'average' => __('Average'),
                'rank' => __('Rank'),
                'letter' => __('Letter'),
                'range' => __('Lowest – highest'),
                'teacher' => __("Teacher's Name"),
                'remark' => __('Remark'),
                'acquired' => $card === 'competence' ? __('Remark and signature') : __('Level reached'),
                'visa' => __('Signature'),
            ]), 'choices' => [
                'under' => [__('Under each subject'), ['nothing' => __('Nothing'), 'teacher' => __("The teacher's name")]],
                'order' => [__('Order of the subjects'), ['name' => __('By name'), 'coefficient' => __('Highest coefficient first'), 'best' => __('Best mark first')]],
                'total' => [__('Line of totals'), ['yes' => __('Yes'), 'no' => __('No')]],
            ]],
            'performance' => ['name' => __("The student's results"), 'title' => $card === 'competence' ? __("The student's work") : __('Student Performance'), 'items' => [
                'average' => __('Term Average'), 'grade' => __('Overall Grade'), 'letter' => __('Letter'), 'rank' => __('Class Rank'),
                'weighted' => __('Total Weighted Score'), 'coefficients' => __('Total Coefficient'), 'subjects' => __('Subjects'),
            ]],
            'scale' => ['name' => __('The levels, with the one reached marked'), 'title' => __('Level reached')],
            'class' => ['name' => __('The class'), 'title' => $card === 'competence' ? __('Class profile') : __('Class Statistics'), 'items' => [
                'average' => __('Class Average'), 'highest' => __('Highest Average'), 'lowest' => __('Lowest Average'), 'range' => __('Lowest – highest'),
                'averages' => __('Number of averages'), 'success' => __('Success rate'), 'size' => $size,
                'present' => __('Days Present / Total'), 'absent' => __('Days Absent'),
            ]],
            'discipline' => ['name' => __('Discipline'), 'title' => __('Discipline'), 'items' => self::discipline(), 'choices' => [
                'columns' => [__('Side by side'), ['1' => '1', '2' => '2']],
            ]],
            'decision' => ['name' => __('Pass, or below the pass mark')],
            'council' => ['name' => __("The class council's decision")],
            'letters' => ['name' => __('What the letters stand for')],
        ];

        $end = [
            'attendance' => ['name' => __('Attendance'), 'title' => __('Attendance'), 'items' => [
                'present' => __('Days present'), 'absent' => __('Days absent'), 'days' => __('School days'),
            ]],
            'teacher_remark' => ['silent' => ['typed', 'name'], 'name' => __("Class Teacher's Remark"), 'title' => $card === 'competence' ? __("Remark on the student's work") : __("Class Teacher's Remark"), 'items' => array_filter([
                'typed' => __('What was typed'),
                'strong' => $nursery ? null : __('Strong points'),
                'improve' => $nursery ? null : __('To improve'),
                'name' => __("The teacher's name"),
            ]), 'choices' => $room],
            'conduct' => ['name' => __('Conduct'), 'title' => __('Conduct & Discipline'), 'choices' => $room],
            'head_remark' => ['name' => $head ? __("Head Teacher's Remark") : __("Principal's Remark"), 'title' => $head ? __("Head Teacher's Remark") : __("Principal's Remark"), 'choices' => $room],
            'signatures' => ['name' => __('Signatures'), 'items' => $card === 'marks' ? [
                'class_teacher' => __("Class Teacher's Signature & Date"),
                'head' => $head ? __("Head Teacher's Signature & Stamp") : __("Principal's Signature & Stamp"),
                'parent' => __("Parent's signature"),
            ] : [
                'class_teacher' => __('Class Teacher'),
                'head' => $head ? __('Head Teacher') : __('The Principal'),
                'parent' => $nursery ? __('Parent / Guardian') : __("Parent's signature"),
            ], 'choices' => [
                'room' => [__('Room to sign'), $room['room'][1]],
                'name' => [__("The class teacher's name"), ['no' => __('No'), 'yes' => __('Yes')]],
            ]],
            'next_term' => ['name' => __('When the next term begins'), 'title' => __('Next term begins on')],
            'printed_on' => ['name' => __('The day it is printed'), 'title' => __('Printed on')],
            // On by itself on a card the school arranged before it existed.
            'issued' => ['name' => __('QR code to check the card'), 'fresh' => true],
        ];
        foreach (['note', 'note_2', 'note_3'] as $i => $note) {
            $end[$note] = ['name' => __('Your own words (:n)', ['n' => $i + 1]), 'text' => '', 'choices' => ['side' => [__('Where'), array_replace(['left' => '', 'middle' => ''], $side)]]];
        }

        return $common + $results + $end;
    }

    /**
     * The parts of a transcript: like a card's, with the years side by side
     * in place of the sequences of one term.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function transcriptParts(bool $primary): array
    {
        $side = ['middle' => __('In the middle'), 'left' => __('On the left'), 'right' => __('On the right')];
        $room = [__('Room to write'), ['30' => __('Small'), '45' => __('Medium'), '65' => __('Large')]];
        $head = $primary ? __('Head Teacher') : __('The Principal');
        $parts = [
            'letterhead' => ['name' => __('School letterhead'), 'wide' => true, 'choices' => [
                'head' => [__('Print it'), ['print' => __('Yes'), 'space' => __('No, the paper has it already: leave room')]],
                'room' => [__('Room to leave'), ['40' => '40 mm', '30' => '30 mm', '50' => '50 mm', '60' => '60 mm']],
            ]],
            // Its words are the transcript's own title, set where the transcript is.
            'title' => ['name' => __('Title of the transcript'), 'title' => __('Transcript'), 'items' => ['exam' => __('Prepared for')], 'choices' => ['side' => [__('Where'), $side]]],
            'student' => ['name' => __("The student's details"), 'needs' => ['name'], 'silent' => ['photo'], 'items' => [
                'photo' => __('Photo'), 'name' => __('Full Name'), 'matricule' => __('Matricule'), 'birth_date' => __('Date of Birth'), 'birth_place' => __('Place of Birth'),
                'sex' => __('Gender'), 'nationality' => __('Nationality'), 'admitted' => __('Admitted'), 'series' => __('Stream'), 'years' => __('Years at the school'),
            ], 'choices' => [
                'look' => [__('How it is written'), ['above' => __('Small label above'), 'beside' => __('Label, then the answer')]],
                'columns' => [__('Side by side'), ['3' => '3', '1' => '1', '2' => '2', '4' => '4', '5' => '5', '6' => '6']],
                'photo_side' => [__('Photo'), ['left' => $side['left'], 'right' => $side['right']]],
            ]],
            'subjects' => ['name' => __('The table of marks'), 'always' => true, 'wide' => true, 'needs' => ['subject', 'marks'], 'columns' => true, 'items' => [
                'number' => __('S/N'),
                'subject' => __('Subject'),
                'marks' => __('A column for each year'),
                'coefficient' => __('Coefficient beside each mark'),
                'overall' => __('Overall'),
                'average' => __('Year average'),
                'rank' => __('Rank'),
                'absent' => __('Days absent'),
                'decision' => __('Decision'),
            ], 'choices' => [
                'heading' => [__('Over each year'), ['both' => __('The class and the year'), 'class' => __('The class'), 'year' => __('The year')]],
                'order' => [__('Order of the subjects'), ['name' => __('By name'), 'best' => __('Best mark first')]],
            ]],
            'key' => ['name' => __('How to read the marks'), 'title' => __('How to read the marks'), 'text' => ''],
            'head_remark' => ['name' => $primary ? __("Head Teacher's Remark") : __("Principal's Remark"), 'title' => $primary ? __("Head Teacher's Remark") : __("Principal's Remark"), 'choices' => ['room' => $room]],
            'signatures' => ['name' => __('Signatures'), 'items' => ['prepared' => __('Prepared by'), 'head' => $head], 'choices' => [
                'room' => $room,
            ]],
            'printed_on' => ['name' => __('The day it is issued'), 'title' => __('Issued on')],
            'issued' => ['name' => __('Serial number and check code'), 'always' => true],
        ];
        foreach (['note', 'note_2'] as $i => $note) {
            $parts[$note] = ['name' => __('Your own words (:n)', ['n' => $i + 1]), 'text' => '', 'choices' => ['side' => [__('Where'), array_replace(['left' => '', 'middle' => ''], $side)]]];
        }

        return $parts;
    }

    private static function transcript(): array
    {
        return ['parts' => [
            self::part('letterhead'),
            self::part('title', ['exam']),
            self::part('student', ['name', 'matricule', 'birth_date', 'birth_place', 'sex', 'admitted', 'series'], ['look' => 'beside', 'columns' => '2'], self::box()),
            self::part('subjects', ['subject', 'marks', 'coefficient', 'overall', 'average', 'rank', 'absent', 'decision']),
            self::part('key', [], [], ['heading' => false]),
            self::part('printed_on', [], [], ['width' => 50]),
            self::part('signatures', ['head'], [], ['width' => 50]),
            self::part('issued'),
        ]];
    }

    /** @return array<string, string> what a class teacher writes of a term, beside the remark */
    public static function discipline(): array
    {
        return [
            'unjustified' => __('Absences not justified (h)'), 'justified' => __('Absences justified (h)'), 'late' => __('Times late'), 'detention' => __('Detention (h)'),
            'warning' => __('Warning for conduct'), 'blame' => __('Reprimand'), 'exclusion_days' => __('Suspended (days)'), 'expelled' => __('Expelled for good'),
        ];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> what may be chosen for the whole card */
    public static function page(?string $card = null): array
    {
        if ($card === 'transcript') {
            return [
                'size' => [__('Size of the writing'), ['small' => __('Small'), 'normal' => __('Medium'), 'large' => __('Large')]],
                'space' => [__('Space between things'), ['tight' => __('Little'), 'normal' => __('Medium'), 'roomy' => __('Much')]],
                'turn' => [__('The sheet'), ['auto' => __('On its side when there are many years'), 'portrait' => __('Upright'), 'landscape' => __('On its side')]],
                'watermark' => [__('Logo behind the writing'), ['no' => __('No'), 'yes' => __('Yes')]],
                'paper' => [__('Colour of the paper'), ['report' => __('As the report cards of its classes')]
                    + array_combine(ReportPaper::colours(), array_map(fn ($c) => ReportPaper::label($c), ReportPaper::colours()))],
            ];
        }

        return [
            'size' => [__('Size of the writing'), ['small' => __('Small'), 'normal' => __('Medium'), 'large' => __('Large')]],
            'space' => [__('Space between things'), ['tight' => __('Little'), 'normal' => __('Medium'), 'roomy' => __('Much')]],
            'turn' => [__('The sheet'), ['portrait' => __('Upright'), 'landscape' => __('On its side')]],
            'language' => [__('Language of the card'), ['screen' => __('Of whoever prints it'), 'section' => __('Of the class: English or French')]],
            'watermark' => [__('Logo behind the writing'), ['no' => __('No'), 'yes' => __('Yes')]],
        ];
    }

    // ------------------------------------------------------- what is kept

    /**
     * A layout with every part of the card once, and nothing else: whatever
     * came from the browser, or was kept before a part existed.
     *
     * @param array<string, mixed> $layout
     * @return array{page: array<string, string>, parts: array<int, array<string, mixed>>}
     */
    public static function clean(string $card, array $layout): array
    {
        $page = [];
        foreach (self::pageOf($card) as $what => $may) {
            $page[$what] = self::among($layout['page'][$what] ?? null, $may);
        }

        $all = self::parts($card);
        $given = collect(is_array($layout['parts'] ?? null) ? $layout['parts'] : [])
            ->filter(fn ($p) => is_array($p) && is_string($p['part'] ?? null) && isset($all[$p['part']]))->keyBy('part')->all();
        $parts = [];
        foreach ($given + array_map(fn ($p) => ['on' => ! empty($p['fresh'])], $all) as $id => $part) {
            $parts[] = self::cleanPart((string) $id, $all[$id], $part);
        }

        return ['page' => $page, 'parts' => $parts];
    }

    /** @param array<string, mixed> $part @param array<string, mixed> $given */
    private static function cleanPart(string $id, array $part, array $given): array
    {
        $kept = [
            'part' => $id,
            'on' => ! empty($part['always']) || filter_var($given['on'] ?? true, FILTER_VALIDATE_BOOL),
            'width' => ! empty($part['wide']) ? 100 : (int) self::among($given['width'] ?? null, self::WIDTHS),
            'frame' => filter_var($given['frame'] ?? false, FILTER_VALIDATE_BOOL),
            'heading' => filter_var($given['heading'] ?? true, FILTER_VALIDATE_BOOL),
            'title' => self::words($given['title'] ?? null, 120),
            'text' => isset($part['text']) ? self::words($given['text'] ?? null, 600) : null,
            'choices' => [],
            'items' => [],
        ];
        foreach ($part['choices'] ?? [] as $choice => [, $may]) {
            $kept['choices'][$choice] = self::among($given['choices'][$choice] ?? null, array_keys($may));
        }

        $all = $part['items'] ?? [];
        $items = collect(is_array($given['items'] ?? null) ? $given['items'] : [])
            ->filter(fn ($i) => is_array($i) && is_string($i['item'] ?? null) && isset($all[$i['item']]))->keyBy('item')->all();
        foreach ($items + array_map(fn () => ['on' => false], $all) as $item => $i) {
            $kept['items'][] = [
                'item' => (string) $item,
                'on' => in_array($item, $part['needs'] ?? [], true) || filter_var($i['on'] ?? true, FILTER_VALIDATE_BOOL),
                'label' => self::words($i['label'] ?? null, 80),
                'size' => self::among($i['size'] ?? null, ['normal', 'narrow', 'wide']),
            ];
        }

        return $kept;
    }

    /** The one chosen, else the usual. @param array<int, string|int> $may */
    private static function among(mixed $chosen, array $may): string
    {
        return is_scalar($chosen) && in_array((string) $chosen, array_map('strval', $may), true) ? (string) $chosen : (string) $may[0];
    }

    private static function words(mixed $words, int $most): ?string
    {
        if (! is_string($words)) {
            return null;
        }
        $words = trim((string) preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", $words)));

        return $words === '' ? null : mb_substr($words, 0, $most);
    }

    // ------------------------------------------------------- the layouts to start from

    /** @param array<int, string> $items @param array<string, string> $choices @param array<string, mixed> $more */
    private static function part(string $id, array $items = [], array $choices = [], array $more = []): array
    {
        return ['part' => $id, 'items' => array_map(fn ($i) => ['item' => $i], $items), 'choices' => $choices] + $more;
    }

    /** @return array{width: int, frame: bool} */
    private static function box(int $width = 100): array
    {
        return ['width' => $width, 'frame' => true];
    }

    private static function marks(): array
    {
        return ['parts' => [
            self::part('letterhead'),
            self::part('title'),
            self::part('student', ['name', 'matricule', 'class', 'year', 'term'], ['look' => 'above', 'columns' => '5'], self::box()),
            self::part('subjects', ['number', 'subject', 'sequences', 'coefficient', 'weighted', 'average', 'rank', 'teacher', 'remark']),
            self::part('performance', ['average', 'grade', 'rank', 'weighted', 'coefficients'], [], self::box(50)),
            self::part('class', ['average', 'highest', 'lowest', 'present', 'absent'], [], self::box(50)),
            self::part('decision'),
            self::part('council'),
            self::part('teacher_remark', ['typed', 'name'], [], self::box(50)),
            self::part('conduct', [], [], self::box(50)),
            self::part('head_remark', [], [], self::box()),
            self::part('signatures', ['class_teacher', 'head']),
            self::part('issued'),
        ]];
    }

    private static function competence(): array
    {
        return ['page' => ['size' => 'small', 'language' => 'section', 'watermark' => 'yes'], 'parts' => [
            self::part('letterhead'),
            self::part('title', ['term', 'year']),
            self::part('student', ['photo', 'name', 'birth_date', 'class', 'class_teacher', 'matricule', 'repeater', 'size', 'sex'], ['look' => 'beside', 'columns' => '2']),
            self::part('subjects', ['subject', 'competences', 'average', 'coefficient', 'weighted', 'letter', 'range', 'acquired'], ['under' => 'teacher']),
            self::part('discipline', array_keys(self::discipline()), ['columns' => '2'], self::box(40)),
            self::part('performance', ['weighted', 'rank', 'average', 'letter'], [], self::box(33)),
            self::part('class', ['average', 'range', 'averages', 'success'], [], self::box(25)),
            self::part('scale', [], [], ['heading' => false]),
            self::part('council'),
            self::part('teacher_remark', ['typed', 'strong', 'improve'], [], self::box(60)),
            self::part('head_remark', [], [], self::box(40)),
            self::part('signatures', ['parent', 'class_teacher', 'head'], ['name' => 'yes']),
            self::part('letters', [], [], ['width' => 75]),
            self::part('printed_on', [], [], ['width' => 25]),
            self::part('issued'),
        ]];
    }

    private static function nursery(): array
    {
        return ['parts' => [
            self::part('letterhead'),
            self::part('title'),
            self::part('student', ['name', 'matricule', 'class', 'year', 'term', 'age'], ['look' => 'above', 'columns' => '6'], self::box()),
            self::part('rating_key'),
            self::part('areas'),
            self::part('glance', [], [], self::box(40)),
            self::part('attendance', ['present', 'absent', 'days'], [], self::box(25)),
            self::part('how_to_read', [], [], self::box(33)),
            self::part('teacher_remark', ['typed', 'name'], [], self::box(50)),
            self::part('head_remark', [], [], self::box(50)),
            self::part('signatures', ['class_teacher', 'head', 'parent']),
            self::part('issued'),
        ]];
    }
}
