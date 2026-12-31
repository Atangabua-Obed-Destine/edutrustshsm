<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\MarksSubmission;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectTermResult;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\CompetenceCard;
use App\Support\CardLayout;
use App\Support\CompetenceScale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The school decides which report card a class has (marks, or competencies as
 * the ministry's approach has it), and what is on it, where, in which words.
 */
class ReportCardLayoutTest extends TestCase
{
    use RefreshDatabase;

    private Term $term;

    private AcademicSession $year;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        SchoolSetting::query()->delete();
        SchoolSetting::create(['school_name' => 'Trial School', 'school_code' => 'TS', 'school_level_mode' => 'both', 'pass_mark' => 10]);
        $this->admin = $this->person('super_admin', 'ada@example.test');
        $this->actingAs($this->admin);
        $this->year = AcademicSession::create(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-01', 'end_date' => '2026-12-15', 'is_current' => true]);
    }

    private function person(string $role, string $email): User
    {
        return User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => $email, 'password' => 'password', 'role' => $role, 'is_active' => true]);
    }

    private function form(string $short): Form
    {
        return Form::where('short_name', $short)->sole();
    }

    private function french(): Form
    {
        return Form::firstOrCreate(['short_name' => '5E'], ['name' => '5ème', 'level' => 'first_cycle', 'school_level' => 'secondary', 'education_system' => 'french', 'display_order' => 90, 'is_active' => true]);
    }

    private function choose(array $levels, array $classes = [])
    {
        return $this->put(route('admin.settings.group.update', 'report-paper'), collect($levels)->mapWithKeys(fn ($card, $level) => ['report_card_design_'.$level => $card])->all() + ['report_card_design_classes' => $classes]);
    }

    /**
     * Two students of a class, with two sequences: Mathematics 14 and 6 (coefficient 4), Physics 9 and 12 (2).
     *
     * @return array<int, TermResult>
     */
    private function cards(Form $form, float $outOf = 20): array
    {
        $by = $outOf / 20;
        $section = ClassSection::create(['form_id' => $form->id, 'section' => 'A', 'name' => $form->name.' A', 'max_students' => 40, 'is_active' => true, 'class_teacher_id' => $this->admin->id]);
        $sequences = collect([1, 2])->map(fn ($n) => Sequence::where('sequence_number', $n)->first()
            ?? Sequence::create(['sequence_number' => $n, 'name' => 'Sequence '.$n, 'start_date' => '2026-09-01', 'end_date' => '2026-12-01']));
        $subjects = [[Subject::where('name', 'Mathematics')->firstOrFail(), 4], [Subject::where('name', 'Physics')->firstOrFail(), 2]];
        $cards = [];
        foreach ([[14, 9], [6, 12]] as $k => $marks) {
            $student = Student::create(['student_id' => 'TS'.$form->id.$k, 'batch_id' => Batch::firstOrCreate(['name' => '2026'], ['shortcode' => '26', 'is_active' => true])->id,
                'first_name' => 'Bih', 'last_name' => 'Ngwa'.$k, 'date_of_birth' => '2014-04-11', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-05']);
            $place = StudentEnrollment::create(['student_id' => $student->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->term->id, 'class_section_id' => $section->id,
                'residence_type' => 'day', 'enrollment_date' => '2026-09-05', 'status' => 'active']);
            $points = $marks[0] * 4 + $marks[1] * 2;
            $card = TermResult::create(['student_enrollment_id' => $place->id, 'term_id' => $this->term->id, 'term_average' => round($points / 6 * $by, 2), 'total_students' => 2, 'class_rank' => $k + 1,
                'total_weighted_score' => $points * $by, 'total_coefficient' => 6, 'is_published' => true, 'max_mark' => $outOf, 'pass_mark' => $outOf / 2, 'principal_remark' => 'Well done indeed.']);
            foreach ($subjects as $i => [$subject, $coefficient]) {
                SubjectTermResult::create(['term_result_id' => $card->id, 'subject_id' => $subject->id, 'coefficient' => $coefficient, 'term_average' => $marks[$i] * $by, 'weighted_score' => $marks[$i] * $coefficient * $by,
                    'sequence_scores' => [$sequences[0]->id => ($marks[$i] - 1) * $by, $sequences[1]->id => ($marks[$i] + 1) * $by], 'teacher_name' => 'Mr Tabe', 'subject_rank' => $k + 1, 'subject_total_students' => 2]);
            }
            $cards[] = $card;
        }
        foreach ($subjects as [$subject]) {
            foreach ($sequences as $sequence) {
                \Illuminate\Support\Facades\DB::table('form_sequence')->updateOrInsert(['form_id' => $form->id, 'sequence_id' => $sequence->id, 'term_id' => $this->term->id]);
                MarksSubmission::create(['class_section_id' => $section->id, 'subject_id' => $subject->id, 'sequence_id' => $sequence->id, 'academic_session_id' => $this->year->id, 'teacher_id' => $this->admin->id,
                    'status' => 'approved', 'total_students' => 2, 'marks_entered' => 2]);
            }
        }

        return $cards;
    }

    private function sheet(Form $form, string $subject, int $sequence): MarksSubmission
    {
        return MarksSubmission::whereHas('classSection', fn ($q) => $q->where('form_id', $form->id))->whereHas('subject', fn ($q) => $q->where('name', $subject))
            ->whereHas('sequence', fn ($q) => $q->where('sequence_number', $sequence))->sole();
    }

    private function shown(TermResult $card): string
    {
        return $this->get(route('admin.report-cards.show', $card))->assertOk()->getContent();
    }

    /** The parts printed, in order. @return array<int, string> */
    private function parts(string $html): array
    {
        preg_match_all('/data-part="(\w+)"/', $html, $found);

        return $found[1];
    }

    /** The headings of the table of marks. @return array<int, string> */
    private function columns(string $html): array
    {
        preg_match('#<table class="marks.*?</thead>#s', $html, $head);
        preg_match_all('#<th[^>]*>(.*?)</th>#s', $head[0], $found);

        return array_map(fn ($c) => trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('<br>', ' ', html_entity_decode($c, ENT_QUOTES))))), $found[1]);
    }

    /** What a line of a box answers. */
    private function answer(string $html, string $label): ?string
    {
        return preg_match('#<td>'.preg_quote($label, '#').'</td><td class="n"><span class="[a-z]*">(.*?)</span>#', $html, $found) ? $found[1] : null;
    }

    private function arrange(string $scope, string $card, callable $change, array $also = [])
    {
        $layout = CardLayout::original($card);
        $change($layout);

        return $this->put(route('admin.report-card-layout.update'), ['scope' => $scope, 'card' => $card, 'layout' => json_encode($layout), 'also' => $also]);
    }

    /** Changes one part of a layout. @param array<string, mixed> $change @param array<int, string>|null $items those of its items to be on */
    private function part(array &$layout, string $part, array $change, ?array $items = null): void
    {
        $at = array_search($part, array_column($layout['parts'], 'part'), true);
        $this->assertNotFalse($at, "no part {$part}");
        $layout['parts'][$at] = $change + $layout['parts'][$at];
        if ($items !== null) {
            $layout['parts'][$at]['items'] = array_map(fn ($i) => ['on' => in_array($i['item'], $items, true)] + $i, $layout['parts'][$at]['items']);
        }
    }

    // ------------------------------------------------------- which card

    public function test_the_competency_card_is_off_until_chosen_for_a_level_or_for_a_class(): void
    {
        foreach (['F1', 'F3', 'LS', 'C5', 'N1'] as $short) {
            $this->assertFalse(CompetenceCard::usedBy($this->form($short)), $short);
        }
        $this->choose(['first_cycle' => 'competence'], [$this->form('F2')->id => 'marks', $this->form('LS')->id => 'competence'])->assertSessionHasNoErrors();
        foreach (['F1' => true, 'F2' => false, 'F3' => true, 'LS' => true, 'US' => false, 'C5' => false, 'N1' => false] as $short => $used) {
            $this->assertSame($used, CompetenceCard::usedBy($this->form($short)), $short);
        }
        $this->choose([]);
        $this->assertFalse(CompetenceCard::usedBy($this->form('F1')));
        $this->choose(['first_cycle' => 'papyrus'])->assertSessionHasErrors('report_card_design_first_cycle');

        // Offered for secondary classes only.
        $this->get(route('admin.settings.index'))->assertOk()->assertSee('name="report_card_design_first_cycle"', false)->assertSee('name="report_card_design_second_cycle"', false)
            ->assertDontSee('name="report_card_design_primary"', false)->assertDontSee('name="report_card_design_nursery"', false);
    }

    public function test_the_competency_card_says_what_was_assessed_and_the_class_profile_to_school_and_parents_alike(): void
    {
        [$strong, $weak] = $this->cards($form = $this->form('F3'));
        $this->assertStringNotContainsString('Competencies assessed', $this->shown($strong));
        $this->choose(['first_cycle' => 'competence']);
        $this->sheet($form, 'Mathematics', 1)->update(['competence' => 'Solve problems on proportion']);
        $this->sheet($form, 'Mathematics', 2)->update(['competence' => 'Use symmetry in a drawing']);
        $strong->update(['discipline' => ['unjustified' => 7, 'warning' => true]]);

        $html = $this->shown($strong);
        $this->assertSame(['Subject', 'Competencies assessed', 'Mark /20', 'Average /20', 'Coeff', 'Average × coeff', 'Letter', 'Lowest – highest', 'Remark and signature'], $this->columns($html));
        foreach (['Solve problems on proportion', 'Use symmetry in a drawing', 'Mr Tabe', '13.00', '15.00', "6.00\u{a0}–\u{a0}14.00", 'CWA'] as $said) {
            $this->assertStringContainsString($said, $html);
        }
        $this->assertSame(['7', '', 'Yes', '', '50.00 %', '2', 'C+'], array_map(fn ($l) => $this->answer($html, $l),
            ['Absences not justified (h)', 'Absences justified (h)', 'Warning for conduct', 'Expelled for good', 'Success rate', 'Number of averages', 'Letter']));
        // 12.33 out of 20: the third of the five levels.
        $this->assertMatchesRegularExpression('#<td class="is"><b>CA</b>#', $html);
        $this->assertStringContainsString('<b>To improve :</b> <span class="failed">Physics</span>', $html);
        $this->assertStringContainsString('<b>To improve :</b> <span class="failed">Mathematics</span>', $this->shown($weak));

        $parent = Guardian::create(['portal_access' => true, 'emergency_contact_name' => 'Mami', 'emergency_contact_phone' => '677000111']);
        $parent->students()->attach($strong->enrollment->student_id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);
        $theirs = $this->actingAs($parent, 'guardians')->get(route('parent.report-cards.show', [$strong->enrollment->student_id, $strong]))->assertOk()->assertDontSee('Arrange this card')->getContent();
        $sheet = fn (string $page) => substr($page, strpos($page, '<div class="page">'));
        $this->assertSame($sheet($html), $sheet($theirs));
    }

    public function test_letters_follow_what_the_school_marks_out_of(): void
    {
        foreach ([[18, 20, 'A+', 'very_well'], [16, 20, 'A', 'very_well'], [15.99, 20, 'B+', 'well'], [14, 20, 'B', 'well'], [12, 20, 'C+', 'acquired'], [11.5, 20, 'C', 'averagely'],
            [9.71, 20, 'D', 'not'], [70, 100, 'B', 'well'], [49.9, 100, 'D', 'not']] as [$mark, $of, $letter, $level]) {
            $this->assertSame([$letter, $level], CompetenceScale::rate($mark, $of), (string) $mark);
        }
        $this->assertSame(['', null], CompetenceScale::rate(null, 20));

        $this->choose(['first_cycle' => 'competence']);
        $html = $this->shown($this->cards($this->form('F1'), 100)[0]);
        $this->assertContains('Mark /100', $this->columns($html));
        $this->assertStringContainsString('70.00', $html);
        $this->assertSame('C+', $this->answer($html, 'Letter'));
    }

    private function grades(array $grades, array $wording = [])
    {
        return $this->put(route('admin.settings.competence-scale'), [
            'cba' => array_map(fn ($g) => array_combine(['grade', 'from', 'level'], $g), $grades), 'wording' => $wording,
        ]);
    }

    public function test_the_school_writes_its_own_grades_and_codes(): void
    {
        $this->choose(['first_cycle' => 'competence']);
        [$strong] = $this->cards($this->form('F1'));
        $french = $this->cards($this->french())[0];
        $this->get(route('admin.settings.index'))->assertOk()->assertSee('Grades of the competency card')->assertSee('value="CVWA"', false)->assertDontSee('As at the start');

        // Typed in any order; four levels only; the average is 12.33.
        $this->grades([['F', 0, 'not'], ['E', 17, 'very_well'], ['G', 12, 'well'], ['P', 9.5, 'acquired']], ['en' => ['well' => ['GOOD', 'Well done']]])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.settings.index').'#competence-scale');
        $html = $this->shown($strong);
        $this->assertSame('G', $this->answer($html, 'Letter'));
        $this->assertMatchesRegularExpression('#<td class="is"><b>GOOD</b><div>Well done</div>#', $html);
        $this->assertStringNotContainsString('CAA', $html);
        $this->assertStringContainsString('CVWA', $html);
        // The French card has the new letters, and still our French words.
        $this->assertMatchesRegularExpression('#<td class="is"><b>CBA</b><div>Compétences bien acquises</div>#', $this->shown($french));
        $this->get(route('admin.settings.index'))->assertSee('value="GOOD"', false)->assertSee('As at the start');

        $this->put(route('admin.settings.competence-scale'), ['original' => 1])->assertSessionHasNoErrors();
        $this->assertSame('C+', $this->answer($this->shown($strong), 'Letter'));
    }

    public function test_grades_that_leave_a_mark_out_or_contradict_each_other_are_refused(): void
    {
        $ok = [['A', 10, 'well'], ['B', 0, 'not']];
        $this->grades([['A', 10, 'well'], ['B', 5, 'not']])->assertSessionHasErrors(['cba' => 'No grade for marks between 0 and 5.']);
        $this->grades([['A', 10, 'well'], ['B', '10.0', 'not'], ['C', 0, 'not']])->assertSessionHasErrors(['cba' => 'A and B start from the same mark.']);
        $this->grades([['A', 10, 'not'], ['B', 0, 'well']])->assertSessionHasErrors('cba');
        $this->grades([['A', 10, 'well'], ['a', 0, 'not']])->assertSessionHasErrors('cba.1.grade');
        $this->grades([['A', 20, 'well'], ['B', 0, 'not']])->assertSessionHasErrors('cba.0.from');
        $this->grades([['A', 10, 'superb'], ['B', 0, 'not']])->assertSessionHasErrors('cba.0.level');
        $this->grades([])->assertSessionHasErrors('cba');
        $this->assertFalse(CompetenceScale::isOwn());

        $this->actingAs($this->person('teacher', 'tea@example.test'));
        $this->grades($ok)->assertForbidden();
        $this->assertFalse(CompetenceScale::isOwn());
    }

    public function test_grades_are_written_out_of_what_the_school_marks_out_of(): void
    {
        SchoolSetting::query()->update(['max_mark' => 30, 'pass_mark' => 15]);
        SchoolSetting::current()?->refresh();
        $this->grades([['A', 25, 'very_well'], ['B', 5, 'acquired'], ['C', 0, 'not']])->assertSessionHasNoErrors();
        $this->assertSame(['B', 'C', 'A'], [CompetenceScale::rate(5, 30)[0], CompetenceScale::rate(4.99, 30)[0], CompetenceScale::rate(25, 30)[0]]);
        $this->get(route('admin.settings.index'))->assertSee('From (out of 30)')->assertSee('name="cba[1][from]" value="5"', false);
    }

    public function test_a_french_class_gets_a_bulletin_whoever_prints_it(): void
    {
        $this->choose(['first_cycle' => 'competence']);
        $french = $this->shown($this->cards($this->french())[0]);
        foreach (['Bulletin de Notes', 'Compétences évaluées', 'Redoublant', '12,33', 'CBA', 'Taux de réussite', '<html lang="fr">'] as $said) {
            $this->assertStringContainsString($said, $french);
        }
        // The bar over it is for whoever sits at the screen.
        $this->assertStringContainsString('Back to List', $french);
        $this->assertSame('en', app()->getLocale());
        $this->assertStringContainsString('Competencies assessed', $this->shown($this->cards($this->form('F4'))[0]));
    }

    // ------------------------------------------------------- what is typed for it

    public function test_teachers_are_asked_for_the_competency_only_where_the_card_prints_it(): void
    {
        $this->cards($form = $this->form('F3'));
        $sheet = $this->sheet($form, 'Mathematics', 1);
        $form->subjects()->syncWithoutDetaching([$sheet->subject_id => ['coefficient' => 4, 'type' => 'core']]);
        $page = fn () => $this->get(route('admin.marks.index', ['academic_session_id' => $this->year->id, 'education_system' => 'english', 'form_id' => $form->id, 'class_section_id' => $sheet->class_section_id,
            'subject_id' => $sheet->subject_id, 'term_id' => $this->term->id, 'sequence_id' => $sheet->sequence_id]))->assertOk();
        $page()->assertDontSee('name="competence"', false);
        $this->choose(['first_cycle' => 'competence']);
        $page()->assertSee('name="competence"', false);
        $this->sheet($form, 'Mathematics', 2)->update(['competence' => 'Written before']);
        $page()->assertSee('<option value="Written before">', false);
        // Written with the marks, while the sheet is still with the teacher.
        $sheet->update(['status' => 'draft']);
        $place = StudentEnrollment::where('class_section_id', $sheet->class_section_id)->firstOrFail();
        $this->post(route('admin.marks.save'), ['class_section_id' => $sheet->class_section_id, 'subject_id' => $sheet->subject_id, 'sequence_id' => $sheet->sequence_id,
            'competence' => 'Solve problems', 'marks' => [$place->id => ['enrollment_id' => $place->id, 'score' => '13']]])->assertSessionHasNoErrors();
        $this->assertSame('Solve problems', $sheet->fresh()->competence);

        // The column taken off the card: nothing to ask.
        $this->arrange('first_cycle.english', 'competence', fn (&$l) => $this->part($l, 'subjects', [], ['subject', 'average']))->assertSessionHasNoErrors();
        $page()->assertDontSee('name="competence"', false);
    }

    public function test_a_competency_is_added_to_a_sheet_already_sent_in_but_not_by_just_anybody(): void
    {
        $this->cards($form = $this->form('F3'));
        $this->choose(['first_cycle' => 'competence']);
        $sheet = $this->sheet($form, 'Mathematics', 1);
        $list = route('admin.report-cards.index', ['academic_session_id' => $this->year->id, 'form_id' => $form->id, 'class_section_id' => $sheet->class_section_id, 'term_id' => $this->term->id]);
        $this->get($list)->assertOk()->assertSee('4 marks sheets have no competency written')->assertSee('Mathematics (Sequence 1)');
        $this->put(route('admin.marks.competence', $sheet), ['competence' => 'Solve problems'])->assertSessionHasNoErrors();
        $this->assertSame(['Solve problems', 'approved'], [$sheet->fresh()->competence, $sheet->fresh()->status]);
        $this->get($list)->assertSee('3 marks sheets have no competency written')->assertDontSee('Mathematics (Sequence 1)');
        $this->put(route('admin.marks.competence', $sheet), ['competence' => str_repeat('x', 301)])->assertSessionHasErrors('competence');

        // A teacher writes it for what they teach, until the results are out.
        $this->actingAs($this->person('teacher', 'other@example.test'))->put(route('admin.marks.competence', $sheet), ['competence' => 'Not mine'])->assertForbidden();
        $teacher = $this->person('teacher', 'own@example.test');
        \App\Models\TeacherSubjectAssignment::create(['user_id' => $teacher->id, 'subject_id' => $sheet->subject_id, 'class_section_id' => $sheet->class_section_id, 'academic_session_id' => $this->year->id]);
        $this->actingAs($teacher)->put(route('admin.marks.competence', $sheet), ['competence' => 'Now mine'])->assertSessionHasNoErrors()->assertRedirect();
        $sheet->update(['status' => 'published']);
        $this->put(route('admin.marks.competence', $sheet), ['competence' => 'Too late'])->assertForbidden();
        $this->assertSame('Now mine', $sheet->fresh()->competence);
    }

    public function test_discipline_is_asked_where_the_card_prints_it_and_an_empty_box_is_not_a_nought(): void
    {
        [$card] = $this->cards($this->form('F3'));
        $where = ['class_section_id' => $card->enrollment->class_section_id, 'term_id' => $this->term->id];
        $box = 'remarks['.$card->student_enrollment_id.'][discipline][unjustified]';
        $this->get(route('admin.report-cards.remarks', $where))->assertOk()->assertDontSee($box, false);

        // On the marks card too, once the school has put it there.
        $this->arrange('first_cycle.english', 'marks', fn (&$l) => $this->part($l, 'discipline', ['on' => true], array_keys(CardLayout::discipline())));
        $this->get(route('admin.report-cards.remarks', $where))->assertSee($box, false);
        $this->post(route('admin.report-cards.remarks.save'), $where + ['remarks' => [$card->student_enrollment_id => ['discipline' => ['unjustified' => '3', 'justified' => '', 'warning' => '1', 'blame' => '0']]]])->assertSessionHasNoErrors();
        $this->assertSame(['unjustified' => 3, 'warning' => true], $card->fresh()->discipline);
        $html = $this->shown($card);
        $this->assertSame(['3', '', 'Yes', ''], array_map(fn ($l) => $this->answer($html, $l), ['Absences not justified (h)', 'Absences justified (h)', 'Warning for conduct', 'Reprimand']));
        $this->post(route('admin.report-cards.remarks.save'), $where + ['remarks' => [$card->student_enrollment_id => ['discipline' => ['unjustified' => '-1']]]])->assertSessionHasErrors();
    }

    // ------------------------------------------------------- what is where

    public function test_the_school_moves_removes_adds_and_rewords_and_only_for_whom_it_says(): void
    {
        [$card] = $this->cards($this->form('F3'));
        [$other] = $this->cards($this->form('LS'));
        $before = $this->parts($this->shown($card));
        $this->assertSame(['letterhead', 'title', 'student', 'subjects', 'performance', 'class', 'decision', 'teacher_remark', 'conduct', 'head_remark', 'signatures', 'issued'], $before);
        $this->assertSame(['S/N', 'Subject', 'Sequence 1', 'Sequence 2', 'Coeff', 'Total', 'Average', 'Rank', "Teacher's Name", 'Remark'], $this->columns($this->shown($card)));

        $this->arrange('first_cycle.english', 'marks', function (&$l) {
            $l['page'] = ['turn' => 'landscape', 'size' => 'large'] + $l['page'];
            $this->part($l, 'decision', ['on' => false]);
            $this->part($l, 'title', ['title' => 'Progress Card <b>']);
            $this->part($l, 'note', ['on' => true, 'text' => "Fees for the second term\nare due on 10 January."]);
            $this->part($l, 'subjects', ['items' => [['item' => 'average'], ['item' => 'subject'], ['item' => 'remark', 'label' => 'Mention', 'size' => 'wide'], ['item' => 'letter']]]);
            // The head's remark first of all.
            usort($l['parts'], fn ($a, $b) => ($b['part'] === 'head_remark') <=> ($a['part'] === 'head_remark'));
        })->assertSessionHasNoErrors()->assertRedirect(route('admin.report-card-layout.edit', ['scope' => 'first_cycle.english', 'card' => 'marks']));

        $html = $this->shown($card);
        $this->assertSame(['head_remark', 'letterhead', 'title', 'student', 'subjects', 'performance', 'class', 'teacher_remark', 'conduct', 'signatures', 'issued', 'note'], $this->parts($html));
        $this->assertSame(['Average', 'Subject', 'Mention', 'Letter'], $this->columns($html));
        foreach (['Progress Card &lt;b&gt;', 'Fees for the second term', 'size: A4 landscape', '12.33/20'] as $said) {
            $this->assertStringContainsString($said, $html);
        }
        // The high school was not asked for.
        $this->assertSame($before, $this->parts($this->shown($other)));

        // The file to print is on its side too.
        $zip = new \ZipArchive;
        $zip->open($this->post(route('admin.report-cards.bulk-download'), ['term_result_ids' => [$card->id]])->assertOk()->getFile()->getPathname());
        $this->assertMatchesRegularExpression('#/MediaBox \[0\.000 0\.000 841\.890 595\.280\]#', $zip->getFromIndex(0));
        $zip->close();
    }

    public function test_a_class_may_differ_and_go_back_and_english_words_do_not_reach_french_classes(): void
    {
        $named = fn (string $title) => fn (&$l) => $this->part($l, 'title', ['title' => $title]);
        $title = fn (Form $form) => collect(CardLayout::of($form, 'marks')['parts'])->firstWhere('part', 'title')['title'];
        $f3 = $this->form('F3');
        $french = $this->french();
        $this->arrange('first_cycle.english', 'marks', $named('For the level'), ['second_cycle.english', 'nursery.english'])->assertSessionHasNoErrors();
        $this->arrange('class.'.$f3->id, 'marks', $named('For Form 3'))->assertSessionHasNoErrors();
        $this->assertSame(['For the level', 'For Form 3', null, 'For the level', null], array_map($title, [$this->form('F1'), $f3, $french, $this->form('LS'), $this->form('C1')]));
        // A nursery report is not arranged as a card with marks.
        $this->assertFalse(CardLayout::isOwn('marks', 'nursery.english'));

        $this->get(route('admin.report-card-layout.edit', ['scope' => 'first_cycle.english']))->assertOk()->assertSee('Arranged apart, so not changed from here: Form 3.')
            ->assertSee('Secondary (First Cycle) — French classes');
        $this->put(route('admin.report-card-layout.update'), ['scope' => 'class.'.$f3->id, 'card' => 'marks', 'original' => 1])->assertSessionHasNoErrors();
        $this->assertSame('For the level', $title($f3));
        $this->put(route('admin.report-card-layout.update'), ['scope' => 'first_cycle.english', 'card' => 'marks', 'original' => 1]);
        $this->assertNull($title($f3));
    }

    public function test_only_what_a_card_knows_is_kept(): void
    {
        $kept = CardLayout::clean('marks', ['page' => ['size' => 'enormous', 'turn' => ['x']], 'parts' => [
            ['part' => 'performance', 'width' => 4000, 'title' => str_repeat('x', 500), 'items' => [['item' => 'rank', 'label' => "A\0B"], ['item' => 'secret'], 'x']],
            ['part' => 'subjects', 'on' => false, 'width' => 25, 'items' => [['item' => 'subject', 'on' => false]]],
            ['part' => 'student', 'items' => []], ['part' => 'hack'], 'text', ['part' => ['a']],
        ]]);
        $this->assertSame(['normal', 'portrait'], [$kept['page']['size'], $kept['page']['turn']]);
        $parts = collect($kept['parts'])->keyBy('part');
        $this->assertSame(count(CardLayout::parts('marks')), count($kept['parts']));
        $this->assertFalse($parts->has('hack'));
        $this->assertSame([100, 120, 'AB'], [$parts['performance']['width'], strlen($parts['performance']['title']), $parts['performance']['items'][0]['label']]);
        // The table and the child's name are always on the card.
        $this->assertSame([true, 100], [$parts['subjects']['on'], $parts['subjects']['width']]);
        $this->assertTrue(CardLayout::shows($kept, 'subjects', 'subject'));
        $this->assertTrue(CardLayout::shows($kept, 'student', 'name'));
        $this->assertFalse(CardLayout::shows($kept, 'note'));
        // Kept and read again, it is the same.
        foreach (CardLayout::CARDS as $card) {
            $this->assertSame(CardLayout::original($card), CardLayout::clean($card, json_decode(json_encode(CardLayout::original($card)), true)));
        }

        $this->put(route('admin.report-card-layout.update'), ['scope' => 'first_cycle.english', 'card' => 'marks', 'layout' => 'no json'])->assertSessionHasErrors('layout');
        $this->put(route('admin.report-card-layout.update'), ['scope' => 'first_cycle.english', 'card' => 'nursery', 'layout' => '{}'])->assertNotFound();
        $this->put(route('admin.report-card-layout.update'), ['scope' => 'class.99999', 'card' => 'marks', 'layout' => '{}'])->assertNotFound();
    }

    public function test_the_sample_shows_every_part_of_every_card_without_a_child_or_a_mark(): void
    {
        foreach (['F3' => ['marks', 'competence'], 'C5' => ['marks'], 'N2' => ['nursery'], 'LS' => ['competence']] as $short => $cards) {
            foreach ($cards as $card) {
                $scope = CardLayout::ofLevel($this->form($short));
                $layout = CardLayout::original($card);
                foreach ($layout['parts'] as $p) {
                    $this->part($layout, $p['part'], ['on' => true, 'text' => str_starts_with($p['part'], 'note') ? 'Our own words' : null], array_column($p['items'], 'item'));
                }
                $html = $this->postJson(route('admin.report-card-layout.sample'), ['scope' => $scope, 'card' => $card, 'layout' => $layout])->assertOk()->getContent();
                $this->assertSame(array_column($layout['parts'], 'part'), $this->parts($html), $short.' '.$card);
                $this->assertStringNotContainsString('print-bar no-print', $html);
                $this->get(route('admin.report-card-layout.edit', ['scope' => $scope, 'card' => $card]))->assertOk()->assertSee('id="cl-frame"', false);
            }
        }
        $this->assertSame(0, TermResult::count() + Student::count());
        // A French class, seen from an English screen: the sample is all in French.
        $this->french();
        $bulletin = $this->postJson(route('admin.report-card-layout.sample'), ['scope' => 'first_cycle.french', 'card' => 'competence', 'layout' => CardLayout::original('competence')])->getContent();
        foreach (['Compétences évaluées', 'Résoudre des problèmes de la vie courante', 'Chimie', 'Tableau d&#039;honneur'] as $said) {
            $this->assertStringContainsString($said, $bulletin);
        }
        $this->assertStringNotContainsString('Sample', $bulletin);
        // It speaks of the level it is of.
        $this->assertStringContainsString('Pupil Performance', $this->postJson(route('admin.report-card-layout.sample'), ['scope' => 'primary.english', 'card' => 'marks', 'layout' => CardLayout::original('marks')])->getContent());
    }

    public function test_every_card_carries_a_qr_code_that_checks_it_against_the_school(): void
    {
        [$bih, $other] = $this->cards($this->form('F3'));
        // A layout the school kept before the code existed gets it all the same.
        $this->arrange('first_cycle.english', 'marks', function (&$l) {
            $l['parts'] = array_values(array_filter($l['parts'], fn ($p) => $p['part'] !== 'issued'));
        });
        $html = $this->shown($bih);
        $this->assertContains('issued', $this->parts($html));
        $entry = \App\Models\IssuedDocument::sole();
        $this->assertSame([\App\Models\IssuedDocument::REPORT_CARD, $bih->id], [$entry->type, $entry->term_result_id]);
        $this->assertStringStartsWith('RC-', $entry->serial);
        $this->assertStringContainsString('data-issued="'.$entry->serial.'"', $html);
        $this->assertStringContainsString($entry->verifyCodeForPrint(), $html);

        // Printed again, on the screen or in the file, it is the same entry.
        $this->shown($bih);
        $this->post(route('admin.report-cards.bulk-download'), ['term_result_ids' => [$bih->id, $other->id]])->assertOk();
        $this->assertSame(2, \App\Models\IssuedDocument::count());
        $this->assertSame(1, \App\Models\IssuedDocument::where('term_result_id', $bih->id)->count());

        // Anyone who scans it sees what the school holds now.
        auth()->logout();
        $this->get($entry->verifyUrl())->assertOk()
            ->assertSee('Report card')->assertSee('Bih Ngwa0')->assertSee('12.33 / 20')->assertSee('1 / 2')->assertSee('Pass');
        // Withheld, or no longer published: the paper is the school's, the marks are not told.
        \App\Models\ResultHold::create(['student_id' => $bih->enrollment->student_id, 'academic_session_id' => $this->year->id, 'term_id' => $this->term->id,
            'reason' => 'Fees', 'held_by' => $this->admin->id, 'held_at' => now()]);
        $this->get($entry->verifyUrl())->assertOk()->assertSee('Genuine document')->assertDontSee('12.33')->assertSee('not published at the moment');
        \App\Models\ResultHold::query()->delete();
        $bih->update(['is_published' => false]);
        $this->get($entry->verifyUrl())->assertOk()->assertDontSee('12.33');

        // The school may take it off its cards.
        $this->actingAs($this->admin);
        $this->arrange('first_cycle.english', 'marks', fn (&$l) => $this->part($l, 'issued', ['on' => false]));
        $this->assertNotContains('issued', $this->parts($this->shown($other)));
    }

    public function test_the_screen_opens_on_the_level_one_works_in(): void
    {
        foreach (['secondary' => ['first_cycle.english', 'Students'], 'nursery_primary' => ['nursery.english', 'Pupils']] as $level => [$scope, $children]) {
            $this->withSession([\App\Support\LevelContext::SESSION_KEY => $level])->get(route('admin.report-card-layout.edit'))->assertOk()
                ->assertSee('<option value="'.$scope.'" selected>', false)->assertSee($children);
        }
    }

    public function test_only_who_changes_the_school_settings_arranges_cards(): void
    {
        $this->actingAs($this->person('teacher', 'teacher@example.test'));
        $this->get(route('admin.report-card-layout.edit'))->assertForbidden();
        $this->put(route('admin.report-card-layout.update'), ['scope' => 'first_cycle.english', 'card' => 'marks', 'layout' => '{}'])->assertForbidden();
        $this->postJson(route('admin.report-card-layout.sample'), ['scope' => 'first_cycle.english', 'card' => 'marks', 'layout' => []])->assertForbidden();
    }

    public function test_the_orders_that_opened_a_school_are_printed_for_their_own_level(): void
    {
        $this->put(route('admin.settings.group.update', 'letterhead'), ['letterhead_orders' => 'Order 123/SEC', 'letterhead_primary_orders' => 'Order 45/PRI'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Order 123/SEC', $this->shown($this->cards($this->form('F3'))[0]));
        $primary = $this->shown($this->cards($this->form('C5'))[0]);
        $this->assertStringContainsString('Order 45/PRI', $primary);
        $this->assertStringNotContainsString('Order 123/SEC', $primary);
    }
}
