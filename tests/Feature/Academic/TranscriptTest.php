<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\IssuedDocument;
use App\Models\SchoolSetting;
use App\Models\Stream;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectTermResult;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\TranscriptKind;
use App\Models\User;
use App\Services\Academic\Transcript;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Transcripts over a cycle, named as the school names them: every subject,
 * one column per year spent in the classes they cover.
 */
class TranscriptTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private Student $student;
    private ClassSection $form1A;
    private ClassSection $form2A;
    private ClassSection $sixthA;
    private Subject $maths;
    private Subject $english;
    private AcademicSession $year1;
    private AcademicSession $year2;
    private Term $term1;
    private Term $term2;
    private TranscriptKind $kind;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);

        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year1 = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2024/2025', 'start_date' => '2024-09-01', 'end_date' => '2025-07-31', 'status' => 'past']);
        $this->year2 = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term1 = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true]);
        $this->term2 = Term::create(['branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => '2026-01-05', 'end_date' => '2026-03-30']);

        $form = fn (string $name, int $order, string $level) => Form::create(['branch_id' => $this->branch->id, 'name' => $name, 'short_name' => substr($name, 0, 3), 'level' => $level, 'school_level' => 'secondary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => $order, 'is_active' => true]);
        $f1 = $form('Form 1', 1, 'first_cycle');
        $f2 = $form('Form 2', 2, 'first_cycle');
        $ls = $form('Lower Sixth', 6, 'second_cycle');
        $section = fn (Form $f, string $name) => ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $f->id, 'section' => 'A', 'name' => $name, 'max_students' => 40, 'is_active' => true]);
        $this->form1A = $section($f1, 'Form 1A');
        $this->form2A = $section($f2, 'Form 2A');
        $this->sixthA = $section($ls, 'Lower Sixth A');

        $this->maths = Subject::create(['branch_id' => $this->branch->id, 'name' => 'Mathematics', 'code' => 'MTH', 'is_active' => true]);
        $this->english = Subject::create(['branch_id' => $this->branch->id, 'name' => 'English Language', 'code' => 'ENG', 'is_active' => true]);

        $batch = Batch::create(['branch_id' => $this->branch->id, 'name' => '2024', 'shortcode' => '24', 'is_active' => true]);
        $this->student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS240001', 'batch_id' => $batch->id, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'date_of_birth' => '2011-04-11', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2024-09-05']);

        $this->kind = TranscriptKind::create(['name' => 'GCE O Level Transcript', 'exam_name' => 'GCE Ordinary Level', 'series_label' => 'Series', 'language' => 'en', 'form_ids' => [$f1->id, $f2->id]]);
    }

    private function enrol(AcademicSession $session, ClassSection $section, Term $term, string $status = 'active', array $extra = []): StudentEnrollment
    {
        return StudentEnrollment::create(array_merge(['branch_id' => $this->branch->id, 'student_id' => $this->student->id, 'academic_session_id' => $session->id, 'term_id' => $term->id, 'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => $session->start_date, 'status' => $status], $extra));
    }

    /** @param array<string, float> $marks subject code => mark */
    private function marks(StudentEnrollment $enrollment, Term $term, array $marks, bool $published = true): void
    {
        $average = array_sum($marks) / count($marks);
        $result = TermResult::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'term_id' => $term->id, 'total_weighted_score' => $average, 'total_coefficient' => 1, 'term_average' => $average, 'days_absent' => 2, 'is_published' => $published]);
        foreach ($marks as $code => $mark) {
            SubjectTermResult::create(['branch_id' => $this->branch->id, 'term_result_id' => $result->id, 'subject_id' => $code === 'MTH' ? $this->maths->id : $this->english->id, 'coefficient' => $code === 'MTH' ? 4 : 3, 'term_average' => $mark, 'weighted_score' => $mark]);
        }
    }

    /** Form 1 finished and decided, Form 2 under way, then a Sixth Form year the O Level transcript leaves out. */
    private function career(): void
    {
        $a = $this->enrol($this->year1, $this->form1A, $this->term1, 'completed', ['final_average' => 12.5, 'final_rank' => 2]);
        $b = $this->enrol($this->year1, $this->form1A, $this->term2, 'promoted', ['final_average' => 12.5, 'final_rank' => 2]);
        $this->marks($a, $this->term1, ['MTH' => 12, 'ENG' => 11]);
        $this->marks($b, $this->term2, ['MTH' => 14, 'ENG' => 13]);

        $c = $this->enrol($this->year2, $this->form2A, $this->term1);
        $this->marks($c, $this->term1, ['MTH' => 8, 'ENG' => 15]);
        // Not yet let out: it does not count.
        $d = $this->enrol($this->year2, $this->form2A, $this->term2);
        $this->marks($d, $this->term2, ['MTH' => 20, 'ENG' => 20], published: false);
    }

    public function test_each_subject_has_its_mark_for_each_year_of_the_cycle(): void
    {
        $this->career();
        $page = app(Transcript::class)->for($this->student, $this->kind);

        $this->assertSame(['2024/2025', '2025/2026'], array_column($page['years'], 'session'));
        $this->assertSame(['Form 1', 'Form 2'], array_column($page['years'], 'form'));

        $maths = collect($page['subjects'])->firstWhere('name', 'Mathematics');
        $this->assertSame([0 => 13.0, 1 => 8.0], $maths['marks']);   // the mean of the terms; the unpublished one left out
        $this->assertSame(10.5, $maths['overall']);
        $this->assertSame(4.0, $maths['coefficients'][0]);
        $this->assertSame('English Language', $page['subjects'][0]['name']);

        // The year decided carries its decision and rank; the one under way says so.
        $this->assertSame(12.5, $page['years'][0]['average']);
        $this->assertSame(2, $page['years'][0]['rank']);
        $this->assertSame('Promoted', $page['years'][0]['decision']);
        $this->assertFalse($page['years'][0]['so_far']);
        $this->assertSame(11.5, $page['years'][1]['average']);
        $this->assertTrue($page['years'][1]['so_far']);
        $this->assertTrue($page['unfinished']);
    }

    public function test_a_year_outside_the_cycle_is_left_out_and_the_series_is_the_latest(): void
    {
        $science = Stream::create(['branch_id' => $this->branch->id, 'name' => 'Science', 'code' => 'SCI', 'is_active' => true]);
        $this->career();
        $sixth = $this->enrol(AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'planned']), $this->sixthA, $this->term1, 'active', ['stream_id' => $science->id]);
        $this->marks($sixth, $this->term1, ['MTH' => 18]);

        $olevel = app(Transcript::class)->for($this->student, $this->kind);
        $this->assertCount(2, $olevel['years']);
        $this->assertNull($olevel['series']);

        $alevel = TranscriptKind::create(['name' => 'GCE A Level Transcript', 'language' => 'en', 'form_ids' => [$this->sixthA->form_id]]);
        $page = app(Transcript::class)->for($this->student, $alevel);
        $this->assertSame(['Lower Sixth'], array_column($page['years'], 'form'));
        $this->assertSame('Science', $page['series']);
    }

    public function test_a_transcript_prints_and_goes_in_the_register_in_its_own_language(): void
    {
        $this->career();
        $this->kind->update(['language' => 'fr', 'name' => 'Relevé de notes']);

        $pdf = $this->get(route('admin.transcripts.student', [$this->student, $this->kind]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        // TRANSCRIPT_DUMP=<file> keeps the PDF, to look at it.
        if ($dump = getenv('TRANSCRIPT_DUMP')) {
            file_put_contents($dump, $pdf->getContent());
        }

        $issued = IssuedDocument::where('type', IssuedDocument::TRANSCRIPT)->sole();
        $this->assertStringStartsWith('TR-', $issued->serial);
        $this->assertSame('Relevé de notes', $issued->details['Document']);
        $this->assertSame('Form 1 2024/2025, Form 2 2025/2026', collect($issued->details)->last());
        // The screen goes on in its own language.
        $this->assertSame('en', app()->getLocale());

        // The page itself, as DomPDF is given it: in French, with French decimals.
        $html = app(\App\Services\Academic\TranscriptPage::class)->forPdf([$this->student], $this->kind)['html'];
        $this->assertStringContainsString('Relevé de notes', $html);
        $this->assertStringContainsString('13,00', $html);
        $this->assertStringContainsString('Moyenne annuelle', $html);
        $this->assertStringContainsString('Ada', $html);
    }

    public function test_a_whole_class_prints_one_transcript_each(): void
    {
        $this->career();
        $other = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS240002', 'batch_id' => $this->student->batch_id, 'first_name' => 'Ben', 'last_name' => 'Abang', 'date_of_birth' => '2011-02-02', 'gender' => 'male', 'status' => 'active', 'admission_date' => '2025-09-01']);
        StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $other->id, 'academic_session_id' => $this->year2->id, 'term_id' => $this->term1->id, 'class_section_id' => $this->form2A->id, 'residence_type' => 'day', 'enrollment_date' => '2025-09-01', 'status' => 'active']);

        $this->get(route('admin.transcripts.class', ['transcript_kind_id' => $this->kind->id, 'class_section_id' => $this->form2A->id, 'academic_session_id' => $this->year2->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(2, IssuedDocument::where('type', IssuedDocument::TRANSCRIPT)->count());

        $this->from(route('admin.transcripts.print'))
            ->get(route('admin.transcripts.class', ['transcript_kind_id' => $this->kind->id, 'class_section_id' => $this->form1A->id, 'academic_session_id' => $this->year2->id]))
            ->assertRedirect(route('admin.transcripts.print'))->assertSessionHas('warning');

        $this->get(route('admin.transcripts.print'))->assertOk()->assertSee('Form 2A')->assertDontSee('Lower Sixth A');
    }

    public function test_the_school_sets_them_up_in_its_own_words(): void
    {
        $this->get(route('admin.transcripts.index'))->assertOk()->assertSee('GCE O Level Transcript')->assertSee('Baccalauréat technique');

        $this->post(route('admin.transcripts.store'), ['name' => 'CAP Transcript', 'language' => 'fr', '_kind' => 'new'])
            ->assertSessionHasErrors('form_ids');

        $this->post(route('admin.transcripts.store'), ['name' => 'Relevé de notes — CAP', 'exam_name' => 'CAP', 'series_label' => 'Spécialité', 'language' => 'fr', 'form_ids' => [$this->form1A->form_id]])
            ->assertSessionHas('success');
        $cap = TranscriptKind::where('exam_name', 'CAP')->sole();
        $this->assertSame([$this->form1A->form_id], $cap->form_ids);

        $this->put(route('admin.transcripts.update', $cap), ['name' => 'Relevé CAP', 'language' => 'fr', 'form_ids' => [$this->form1A->form_id, $this->form2A->form_id], 'is_active' => '0'])
            ->assertSessionHas('success');
        $this->assertFalse($cap->fresh()->is_active);
        $this->assertCount(2, $cap->fresh()->form_ids);

        $this->delete(route('admin.transcripts.destroy', $cap))->assertSessionHas('success');
        $this->assertNull(TranscriptKind::find($cap->id));
    }

    public function test_the_student_page_offers_the_transcripts_of_classes_they_were_in(): void
    {
        $this->career();
        TranscriptKind::create(['name' => 'GCE A Level Transcript', 'language' => 'en', 'form_ids' => [$this->sixthA->form_id]]);

        $this->get(route('admin.students.show', $this->student))->assertOk()
            ->assertSee(route('admin.transcripts.student', [$this->student, $this->kind]), false)
            ->assertDontSee('GCE A Level Transcript');
    }

    public function test_without_the_right_to_see_report_cards_none_is_printed(): void
    {
        $this->career();
        $clerk = User::create(['first_name' => 'Cal', 'last_name' => 'Clerk', 'email' => 'clerk@example.test', 'password' => 'password', 'role' => 'accountant', 'is_active' => true]);
        $clerk->branches()->attach($this->branch->id, ['is_default' => true]);

        $this->actingAs($clerk)->get(route('admin.transcripts.student', [$this->student, $this->kind]))->assertForbidden();
        $this->actingAs($clerk)->post(route('admin.transcripts.store'), ['name' => 'X', 'language' => 'en', 'form_ids' => [1]])->assertForbidden();
        $this->assertSame(0, IssuedDocument::count());
    }

    public function test_the_school_arranges_it_and_its_paper_with_a_sample_beside_it(): void
    {
        $this->career();
        $this->get(route('admin.transcripts.layout', $this->kind))->assertOk()
            ->assertSee(trim(json_encode(route('admin.transcripts.layout.sample', $this->kind)), '"'), false)->assertSee('As the report cards of its classes');

        // The report cards of Form 2 are printed on pink: so is the transcript, unless it has its own.
        \App\Models\Setting::put('report_paper.first_cycle', 'pink', 'report-paper');
        $layout = \App\Support\CardLayout::original('transcript');
        $sample = $this->postJson(route('admin.transcripts.layout.sample', $this->kind), ['layout' => $layout])->assertOk()->getContent();
        $this->assertStringContainsString('#f8c4d1', $sample);           // the sheet, on the screen
        $this->assertStringContainsString('GCE O Level Transcript', $sample);
        $this->assertStringContainsString('class="page"', $sample);

        // Its own words and colour, the student's details off, the rank row renamed.
        $layout['page']['paper'] = 'blue';
        foreach ($layout['parts'] as &$part) {
            if ($part['part'] === 'student') {
                $part['on'] = false;
            }
            if ($part['part'] === 'title') {
                $part['title'] = 'ACADEMIC TRANSCRIPT';
            }
            if ($part['part'] === 'subjects') {
                foreach ($part['items'] as &$item) {
                    if ($item['item'] === 'rank') {
                        $item['label'] = 'Position in class';
                    }
                }
                unset($item);
            }
        }
        unset($part);
        $this->put(route('admin.transcripts.layout.update', $this->kind), ['layout' => json_encode($layout)])->assertSessionHas('success');
        $kept = $this->kind->fresh()->arrangement();
        $this->assertSame('blue', $kept['page']['paper']);

        $html = app(\App\Services\Academic\TranscriptPage::class)->forPdf([$this->student], $this->kind->fresh())['html'];
        $this->assertStringContainsString('ACADEMIC TRANSCRIPT', $html);
        $this->assertStringContainsString('Position in class', $html);
        $this->assertStringNotContainsString('Date of Birth', $html);
        $this->assertStringContainsString('#bcdaf1', app(\App\Services\Academic\TranscriptPage::class)->sample($this->kind->fresh(), $kept));
        // Printed, the paper brings the colour: none in the file.
        $this->assertStringNotContainsString('#bcdaf1', $html);

        $this->put(route('admin.transcripts.layout.update', $this->kind), ['original' => 1])->assertSessionHas('success');
        $this->assertNull($this->kind->fresh()->layout);
    }

    public function test_many_years_turn_the_sheet_by_itself(): void
    {
        $this->career();
        $page = app(\App\Services\Academic\TranscriptPage::class);
        $this->assertSame('portrait', $page->forPdf([$this->student], $this->kind)['turn']);

        $forms = collect(range(3, 7))->map(fn ($n) => Form::create(['branch_id' => $this->branch->id, 'name' => "Form $n", 'short_name' => "F$n", 'level' => 'first_cycle', 'school_level' => 'secondary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => $n, 'is_active' => true]));
        $this->kind->update(['form_ids' => [...$this->kind->form_ids, ...$forms->pluck('id')]]);
        foreach ($forms as $i => $form) {
            $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => $form->name.'A', 'max_students' => 40, 'is_active' => true]);
            $year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => (2026 + $i).'/'.(2027 + $i), 'start_date' => (2026 + $i).'-09-01', 'end_date' => (2027 + $i).'-07-31', 'status' => 'planned']);
            $this->marks($this->enrol($year, $section, $this->term1), $this->term1, ['MTH' => 11]);
        }
        $this->assertSame('landscape', $page->forPdf([$this->student], $this->kind->fresh())['turn']);
    }
}
