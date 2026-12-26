<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectTermResult;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\NurseryAssessmentService;
use App\Support\ReportPaper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Schools print report cards on coloured paper: a colour for each part of the
 * school, and for a class that has its own. The card is drawn to read on it.
 */
class ReportPaperTest extends TestCase
{
    use RefreshDatabase;

    private Term $term;

    private AcademicSession $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->school('both');
        $this->actingAs(User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]));
        $this->year = AcademicSession::create(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-01', 'end_date' => '2026-12-15', 'is_current' => true]);
    }

    private function school(string $mode): void
    {
        SchoolSetting::query()->delete();
        SchoolSetting::create(['school_name' => 'Trial School', 'school_code' => 'TS', 'school_level_mode' => $mode, 'pass_mark' => 10]);
    }

    private function form(string $short): Form
    {
        return Form::where('short_name', $short)->sole();
    }

    private function choose(array $colours, array $classes = [])
    {
        return $this->put(route('admin.settings.group.update', 'report-paper'), array_combine(array_map(fn ($l) => 'report_paper_'.$l, array_keys($colours)), $colours) + ['report_paper_classes' => $classes]);
    }

    /** A card with one mark that passes and one that fails, and as many subjects as asked. */
    private function card(string $short, int $subjects = 2): TermResult
    {
        $form = $this->form($short);
        $section = ClassSection::create(['form_id' => $form->id, 'section' => 'A', 'name' => $form->name.' A', 'max_students' => 40, 'is_active' => true]);
        $student = Student::create(['student_id' => 'TS26'.$short, 'batch_id' => Batch::firstOrCreate(['name' => '2026'], ['shortcode' => '26', 'is_active' => true])->id,
            'first_name' => 'Bih', 'last_name' => 'Ngwa', 'date_of_birth' => '2014-04-11', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-05']);
        $place = StudentEnrollment::create(['student_id' => $student->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->term->id, 'class_section_id' => $section->id,
            'residence_type' => 'day', 'enrollment_date' => '2026-09-05', 'status' => 'active']);
        $card = TermResult::create(['student_enrollment_id' => $place->id, 'term_id' => $this->term->id, 'term_average' => 9, 'total_students' => 1, 'class_rank' => 1,
            'total_weighted_score' => 18, 'total_coefficient' => 2, 'is_published' => true, 'class_teacher_remark' => 'Works hard.']);
        foreach (Subject::take($subjects)->get() as $i => $subject) {
            SubjectTermResult::create(['term_result_id' => $card->id, 'subject_id' => $subject->id, 'coefficient' => 1 + $i % 2, 'term_average' => $i % 2 ? 5 : 13, 'sequence_1_score' => 9, 'sequence_2_score' => 12, 'weighted_score' => 13, 'teacher_name' => 'Mr Tabe']);
        }

        return $card;
    }

    /** The file a school downloads to print. */
    private function file(TermResult $card): array
    {
        $response = $this->post(route('admin.report-cards.bulk-download'), ['term_result_ids' => [$card->id]])->assertOk();
        $zip = new \ZipArchive;
        $zip->open($response->getFile()->getPathname());
        $pdf = $zip->getFromIndex(0);
        $zip->close();

        return [$pdf, (string) $response->headers->get('content-disposition')];
    }

    public function test_each_part_of_the_school_has_its_colour_and_a_class_may_have_its_own(): void
    {
        $this->assertSame('white', ReportPaper::of($this->form('N1')));

        $this->choose(['nursery' => 'pink', 'primary' => 'yellow', 'first_cycle' => 'green', 'second_cycle' => 'blue'], [$this->form('F3')->id => 'orange', $this->form('F2')->id => ''])
            ->assertSessionHasNoErrors()->assertRedirect();

        foreach (['N1' => 'pink', 'N3' => 'pink', 'C1' => 'yellow', 'C6' => 'yellow', 'F1' => 'green', 'F2' => 'green', 'F3' => 'orange', 'LS' => 'blue', 'US' => 'blue'] as $short => $colour) {
            $this->assertSame($colour, ReportPaper::of($this->form($short)), $short);
        }
        // White chosen for a class is white, not "as the others".
        $this->choose(['nursery' => 'pink', 'first_cycle' => 'green'], [$this->form('F3')->id => 'white']);
        $this->assertSame('white', ReportPaper::of($this->form('F3')));
        $this->assertSame('white', ReportPaper::of($this->form('C1')));

        $this->choose(['nursery' => 'tartan'])->assertSessionHasErrors('report_paper_nursery');
        $this->choose([], [$this->form('F3')->id => 'tartan'])->assertSessionHasErrors('report_paper_classes.'.$this->form('F3')->id);
    }

    public function test_settings_ask_only_for_the_parts_the_school_runs(): void
    {
        foreach (['nursery_primary' => [['nursery', 'primary'], ['first_cycle', 'second_cycle']], 'secondary' => [['first_cycle', 'second_cycle'], ['nursery', 'primary']], 'both' => [ReportPaper::LEVELS, []]] as $mode => [$asked, $not]) {
            $this->school($mode);
            $page = $this->get(route('admin.settings.index'))->assertOk();
            foreach ($asked as $level) {
                $page->assertSee('name="report_paper_'.$level.'"', false);
            }
            foreach ($not as $level) {
                $page->assertDontSee('name="report_paper_'.$level.'"', false);
            }
        }
    }

    public function test_the_card_is_shown_on_the_colour_and_the_office_is_told_which_paper_to_load(): void
    {
        $card = $this->card('F3');
        $show = route('admin.report-cards.show', $card);
        $list = route('admin.report-cards.index', ['academic_session_id' => $this->year->id, 'form_id' => $this->form('F3')->id, 'class_section_id' => $card->enrollment->class_section_id, 'term_id' => $this->term->id]);
        $this->get($show)->assertOk()->assertDontSee('Put it in the printer')->assertSee('background: #ffffff', false);
        $this->get($list)->assertOk()->assertDontSee('Put it in the printer');

        $this->choose(['first_cycle' => 'pink']);
        $pink = ReportPaper::look('pink');
        $this->get($show)->assertOk()->assertSee('Paper: Pink. Put it in the printer first')->assertSee('background: '.$pink['sheet'], false)
            // No red on pink, and no shading: the line does the work.
            ->assertSee('.fail { color: '.$pink['ink'], false)->assertDontSee('#fee2e2')->assertDontSee('#991b1b')
            // What is printed has no background at all.
            ->assertSee('html, body, .page { background: none !important; }', false);
        $this->get($list)->assertOk()->assertSee('Paper: Pink. Put it in the printer before you print these cards.');

        // A parent sees the card as it is, and is not sent to load paper, nor to the office's list.
        $parent = Guardian::create(['portal_access' => true, 'emergency_contact_name' => 'Mami', 'emergency_contact_phone' => '677000111']);
        $parent->students()->attach($card->enrollment->student_id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);
        $this->actingAs($parent, 'guardians')->get(route('parent.report-cards.show', [$card->enrollment->student_id, $card]))->assertOk()
            ->assertSee('background: '.$pink['sheet'], false)->assertDontSee('Put it in the printer')
            ->assertSee(route('parent.report-cards.index', $card->enrollment->student_id), false)->assertDontSee(route('admin.report-cards.index'), false);
    }

    public function test_the_file_to_print_fits_one_sheet_and_carries_no_colour_of_paper(): void
    {
        $this->choose(['nursery' => 'pink', 'primary' => 'yellow', 'first_cycle' => 'green']);
        app(NurseryAssessmentService::class)->seedDefaults();
        foreach (['N2' => ['pink', 0], 'C5' => ['yellow', 10], 'F3' => ['green', 16]] as $short => [$colour, $subjects]) {
            [$pdf, $name] = $this->file($card = $this->card($short, $subjects));
            $this->assertSame(1, preg_match_all('#/Type\s*/Page\b(?!s)#', $pdf), $short.' runs over a page');
            $this->assertStringContainsString('_'.$colour.'-paper_', $name);

            $html = view($short === 'N2' ? 'admin.report-cards.nursery' : 'admin.report-cards.show', ['termResult' => $card->fresh(), 'school' => SchoolSetting::current(), 'currentSession' => $this->year, 'pdfMode' => true]
                + ($short === 'N2' ? ['card' => app(NurseryAssessmentService::class)->card($card)] : ['sequences' => $card->cardSequences()]))->render();
            $this->assertStringNotContainsString(ReportPaper::look($colour)['sheet'], $html);
            // DomPDF lays out neither: the card ran off the right edge.
            $this->assertDoesNotMatchRegularExpression('/display:\s*(flex|grid)|210mm/', $html);
        }
    }

    public function test_cards_and_id_cards_printed_together_speak_of_their_own_level(): void
    {
        $card = $this->card('C5');
        $this->withSession([\App\Support\LevelContext::SESSION_KEY => 'secondary']);
        $said = null;
        \Illuminate\Support\Facades\View::composer('admin.report-cards.show', function () use (&$said) {
            $said = [\App\Support\LevelContext::ofPage(), __('Student Performance')];
        });
        $this->file($card);
        $this->assertSame(['nursery_primary', 'Pupil Performance'], $said);

        $request = \Illuminate\Http\Request::create('/', 'POST', ['enrollment_ids' => [$card->student_enrollment_id]]);
        $this->assertSame('nursery_primary', \App\Support\LevelOfRecord::onPage($request));
        // Of both levels together: the header decides.
        $request = \Illuminate\Http\Request::create('/', 'POST', ['enrollment_ids' => [$card->student_enrollment_id, $this->card('F3')->student_enrollment_id]]);
        $this->assertNull(\App\Support\LevelOfRecord::onPage($request));
    }

    public function test_every_ink_reads_on_its_paper(): void
    {
        $light = function (string $hex): float {
            $parts = array_map(fn ($h) => ($v = hexdec($h) / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, str_split(ltrim($hex, '#'), 2));

            return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
        };
        foreach (ReportPaper::colours() as $colour) {
            $look = ReportPaper::look($colour);
            foreach (['ink', 'soft', 'fail', 'pass', 'progress'] as $ink) {
                $contrast = ($light($look['sheet']) + 0.05) / ($light($look[$ink]) + 0.05);
                // Above what the smallest print needs (4.5), as real paper may be stronger than the screen.
                $this->assertGreaterThan(5.5, $contrast, "{$ink} on {$colour}");
            }
        }
    }
}
