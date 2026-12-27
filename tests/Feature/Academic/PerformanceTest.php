<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Mark;
use App\Models\MarksSubmission;
use App\Models\PerformanceFollowUp;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\TeacherSubjectAssignment;
use App\Models\Term;
use App\Models\User;
use App\Services\Academic\Performance;
use App\Services\Academic\PerformanceFindings;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Performance page (paxhitestbed parity): the figures of a term or a
 * sequence read from the marks, the findings worst first, the follow-ups, the
 * paper and the rights, in a secondary school and in a primary school.
 */
class PerformanceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private AcademicSession $session;
    private Term $term;
    private Batch $batch;
    private array $sequences = [];
    private array $subjects = [];

    private function school(string $mode): void
    {
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => $mode, 'pass_mark' => 10, 'max_mark' => 20]);
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = $this->staff('Ada', 'super_admin');
        $this->actingAs($this->admin);
        $this->session = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-01', 'end_date' => '2026-12-15', 'is_current' => true]);
        $this->batch = Batch::create(['branch_id' => $this->branch->id, 'name' => '2026', 'shortcode' => '26', 'is_active' => true]);
        foreach ([1, 2] as $n) {
            $this->sequences[$n] = Sequence::create(['branch_id' => $this->branch->id, 'term_id' => $this->term->id, 'sequence_number' => $n, 'name' => 'Sequence '.$n, 'weight' => 1, 'status' => 'active']);
        }
    }

    private function staff(string $name, string $role): User
    {
        $user = User::create(['first_name' => $name, 'last_name' => 'Staff', 'email' => strtolower($name).'@example.test', 'password' => 'password', 'role' => $role, 'is_active' => true]);
        $user->branches()->attach($this->branch->id, ['is_default' => true]);
        if ($r = Role::where('name', $role)->first()) {
            $user->roles()->syncWithoutDetaching([$r->id]);
        }

        return $user;
    }

    private function form(string $name, string $level, string $schoolLevel): Form
    {
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => $name, 'short_name' => $name, 'level' => $level, 'school_level' => $schoolLevel, 'education_system' => 'english', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        foreach ($this->sequences as $q) {
            DB::table('form_sequence')->insert(['form_id' => $form->id, 'term_id' => $this->term->id, 'sequence_id' => $q->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $form;
    }

    private function section(Form $form, string $name): ClassSection
    {
        return ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => substr($name, -1), 'name' => $name, 'max_students' => 60, 'is_active' => true]);
    }

    /** @param array<string, float> $coefficients name => coefficient */
    private function subjects(Form $form, array $coefficients): void
    {
        foreach ($coefficients as $name => $coef) {
            $this->subjects[$name] ??= Subject::create(['branch_id' => $this->branch->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3)), 'is_active' => true]);
            DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $this->subjects[$name]->id, 'coefficient' => $coef, 'type' => 'core']);
        }
    }

    private function pupil(string $name, string $sex, ClassSection $section, array $coefficients): StudentEnrollment
    {
        $student = Student::create([
            'branch_id' => $this->branch->id, 'student_id' => 'TS26'.str_pad((string) (Student::count() + 1), 4, '0', STR_PAD_LEFT), 'batch_id' => $this->batch->id,
            'first_name' => $name, 'last_name' => 'Test', 'date_of_birth' => '2013-04-11', 'gender' => $sex, 'status' => 'active', 'admission_date' => '2026-09-05',
        ]);
        $enrollment = StudentEnrollment::create([
            'branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->session->id, 'term_id' => $this->term->id,
            'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-05', 'status' => 'active',
        ]);
        foreach ($coefficients as $subject => $coef) {
            StudentSubject::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'subject_id' => $this->subjects[$subject]->id, 'coefficient' => $coef]);
        }

        return $enrollment;
    }

    private function mark(StudentEnrollment $e, string $subject, int $sequence, ?float $score, string $status = 'published', bool $absent = false): Mark
    {
        return Mark::create([
            'branch_id' => $this->branch->id, 'student_enrollment_id' => $e->id, 'subject_id' => $this->subjects[$subject]->id, 'sequence_id' => $this->sequences[$sequence]->id,
            'score' => $score === null ? null : max(0, min(20, $score)), 'is_absent' => $absent, 'status' => $status, 'submitted_at' => $status === 'draft' ? null : now()->subHour(),
        ]);
    }

    private function sheet(ClassSection $section, string $subject, int $sequence, string $status, ?User $teacher = null): MarksSubmission
    {
        return MarksSubmission::create([
            'branch_id' => $this->branch->id, 'class_section_id' => $section->id, 'academic_session_id' => $this->session->id, 'subject_id' => $this->subjects[$subject]->id,
            'sequence_id' => $this->sequences[$sequence]->id, 'teacher_id' => ($teacher ?? $this->admin)->id, 'status' => $status, 'submitted_at' => now()->subHour(),
        ]);
    }

    /**
     * Form 1A of a secondary school, two sequences. Sequence 1 is published and
     * sound but for one blank; sequence 2 has a failed paper, a guessed column,
     * a copied column, a draft with gaps and a zero, and a mark changed after
     * the sheet was sent.
     *
     * @return array{section: ClassSection, pupils: array<string, StudentEnrollment>, maths: User}
     */
    private function secondary(): array
    {
        $this->school('secondary');
        $form = $this->form('Form 1', 'first_cycle', 'secondary');
        $section = $this->section($form, 'Form 1A');
        $coef = ['Mathematics' => 4, 'English' => 3, 'French' => 2, 'Biology' => 2, 'History' => 1];
        $this->subjects($form, $coef);
        $maths = $this->staff('Tabi', 'teacher');
        TeacherSubjectAssignment::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->session->id, 'user_id' => $maths->id, 'subject_id' => $this->subjects['Mathematics']->id, 'class_section_id' => $section->id]);

        $class = [
            'Ama' => ['female', 15], 'Bih' => ['female', 14], 'Che' => ['male', 13], 'Dang' => ['male', 12], 'Ebai' => ['female', 11], 'Fon' => ['male', 11],
            'Gwan' => ['female', 10], 'Hans' => ['male', 9], 'Ika' => ['female', 8.5], 'Jato' => ['male', 16], 'Kum' => ['female', 12.5], 'Weak' => ['male', 6],
        ];
        $pupils = [];
        foreach ($class as $name => [$sex, $ability]) {
            $e = $pupils[$name] = $this->pupil($name, $sex, $section, $coef);
            // Sequence 1: every column different.
            $this->mark($e, 'Mathematics', 1, $ability);
            $this->mark($e, 'English', 1, $ability + 1.5);
            $this->mark($e, 'French', 1, $ability - 0.5);
            $this->mark($e, 'Biology', 1, $name === 'Ebai' ? null : $ability + 0.5);
            $this->mark($e, 'History', 1, $ability + 0.25);
            // Sequence 2.
            $drop = $name === 'Bih';
            $this->mark($e, 'Mathematics', 2, $drop ? 5 : $ability - 4, 'submitted');
            $this->mark($e, 'English', 2, 12, 'submitted');
            $bio = $drop ? 8 : $ability + 1;
            $this->mark($e, 'Biology', 2, $bio, 'approved');
            $this->mark($e, 'French', 2, $bio, 'approved');
            if (! in_array($name, ['Kum', 'Ika'], true)) {
                $this->mark($e, 'History', 2, $name === 'Weak' ? 0 : ($drop ? 9 : $ability - 0.75), 'draft');
            }
        }
        foreach (array_keys($coef) as $subject) {
            $this->sheet($section, $subject, 1, 'published', $subject === 'Mathematics' ? $maths : null);
        }
        $this->sheet($section, 'Mathematics', 2, 'submitted', $maths);
        $this->sheet($section, 'English', 2, 'submitted');
        $this->sheet($section, 'Biology', 2, 'approved');
        $this->sheet($section, 'French', 2, 'approved');
        $this->sheet($section, 'History', 2, 'draft');

        // Ama's Maths mark is retyped after the sheet was sent.
        Mark::where('student_enrollment_id', $pupils['Ama']->id)->where('sequence_id', $this->sequences[2]->id)->where('subject_id', $this->subjects['Mathematics']->id)->first()->update(['score' => 13]);

        return ['section' => $section, 'pupils' => $pupils, 'maths' => $maths];
    }

    private function kinds(Performance $of): array
    {
        return (new PerformanceFindings($of))->all()->keyBy('kind')->map(fn ($f) => $f['lines']->pluck('text')->all())->all();
    }

    public function test_the_figures_of_a_sequence_and_of_the_term(): void
    {
        ['section' => $section, 'maths' => $maths] = $this->secondary();

        $seq1 = new Performance($this->term, $this->sequences[1], null, null, $this->admin);
        $this->assertSame(12, $seq1->headline()['students']);
        $maths1 = $seq1->subjects()[$section->id.':'.$this->subjects['Mathematics']->id];
        $this->assertEquals(11.5, $maths1->avg); // the abilities' mean
        $this->assertSame('Tabi Staff', $maths1->teacher['name']);
        $this->assertSame(1, $seq1->students()->firstWhere('name', 'Jato Test')->rank);

        $seq2 = new Performance($this->term, $this->sequences[2], null, null, $this->admin);
        $bih = $seq2->students()->firstWhere('name', 'Bih Test');
        $this->assertNotNull($bih->before);
        $this->assertLessThan(-2, $bih->change); // against Sequence 1
        $this->assertSame('Sequence 1', $seq2->beforeLabel());

        // The term averages the two sequences, subject by subject.
        $term = new Performance($this->term, null, null, null, $this->admin);
        $mathsTerm = $term->subjects()[$section->id.':'.$this->subjects['Mathematics']->id];
        $this->assertEqualsWithDelta(($maths1->avg + $seq2->subjects()[$section->id.':'.$this->subjects['Mathematics']->id]->avg) / 2, $mathsTerm->avg, 0.05);
        $this->assertContains('Tabi Staff', $term->teachers()->pluck('name')->all());
        $this->assertNotNull($term->headline()['m']['avg']);
    }

    public function test_the_findings_say_what_is_wrong_worst_first(): void
    {
        $this->secondary();
        $found = $this->kinds(new Performance($this->term, null, null, null, $this->admin));

        $this->assertStringContainsString('Ebai Test', implode(' ', $found['empty']));            // published with no mark
        $this->assertStringContainsString('Mathematics, Form 1A, Sequence 2', $found['changed'][0]); // retyped after sending
        $this->assertStringContainsString('12 of 12 have 12', implode(' ', $found['same']));       // the guessed column
        $this->assertTrue(collect($found['copied'])->contains(fn ($t) => str_contains($t, 'French') && str_contains($t, 'Biology')));
        $this->assertStringContainsString('2 of 12 missing', implode(' ', $found['missing']));     // the draft History sheet
        $this->assertStringContainsString('Weak Test', implode(' ', $found['zero']));
        $this->assertArrayHasKey('low', $found);                                                    // Maths in sequence 2... over the term
        $this->assertStringContainsString('Weak Test', implode(' ', $found['help']));
        $this->assertArrayHasKey('gap', $found);                                                    // Maths fell 4 between the sequences

        $seq2 = $this->kinds(new Performance($this->term, $this->sequences[2], null, null, $this->admin));
        $this->assertStringContainsString('Mathematics, Form 1A', implode(' ', $seq2['low']));
        $this->assertStringContainsString('Bih Test', implode(' ', $seq2['down']));
        $this->assertArrayNotHasKey('empty', $seq2); // the blank was in sequence 1

        // Worst first: the marks to put right before anything else.
        $order = array_keys($found);
        $this->assertLessThan(array_search('help', $order, true), array_search('empty', $order, true));
    }

    public function test_the_page_the_pdf_and_the_csv(): void
    {
        $this->secondary();

        $this->get(route('admin.analytics.performance', ['term_id' => $this->term->id]))->assertOk()
            ->assertSee('Published without a mark')->assertSee('Form 1A')->assertSee('Tabi Staff')->assertSee('Students who need help now');
        $this->get(route('admin.analytics.performance', ['term_id' => $this->term->id, 'sequence_id' => $this->sequences[2]->id]))->assertOk()->assertSee('Students who dropped');

        $pdf = $this->get(route('admin.analytics.performance.pdf', ['term_id' => $this->term->id]));
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $csv = $this->get(route('admin.analytics.performance.csv', ['term_id' => $this->term->id, 'part' => 'students']));
        $csv->assertOk();
        $this->assertStringContainsString('Jato Test', $csv->streamedContent());
        $findings = $this->get(route('admin.analytics.performance.csv', ['term_id' => $this->term->id, 'part' => 'findings']))->streamedContent();
        $this->assertStringContainsString('Published without a mark', $findings);
    }

    public function test_follow_ups_are_recorded_closed_and_can_send_marks_back(): void
    {
        ['section' => $section, 'pupils' => $pupils] = $this->secondary();
        $weak = $pupils['Weak']->student_id;
        $page = ['term_id' => $this->term->id];

        $this->post(route('admin.analytics.performance.follow-ups.store'), $page + [
            'about' => 'student', 'kind' => 'help', 'student_id' => $weak, 'class_section_id' => $section->id,
            'action' => 'parents', 'reason' => 'failed 4 of 5 subjects', 'due_on' => '2026-12-20',
        ])->assertSessionHasNoErrors();
        $f = PerformanceFollowUp::firstOrFail();
        $this->assertSame('open', $f->status);
        $this->assertSame($this->admin->id, $f->assigned_to);
        $this->assertTrue(AuditLog::where('action', 'follow_up_started')->where('model_id', $f->id)->exists());

        // Twice is refused.
        $this->post(route('admin.analytics.performance.follow-ups.store'), $page + ['about' => 'student', 'student_id' => $weak, 'class_section_id' => $section->id, 'action' => 'parents'])
            ->assertSessionHasErrors('follow_up');
        $this->assertSame(1, PerformanceFollowUp::count());

        $this->get(route('admin.analytics.performance', $page + ['tab' => 'follow']))->assertOk()->assertSee('Meet the parents')->assertSee('Followed up');

        // Sending back goes through the marks workflow.
        $mathsSheet = MarksSubmission::where('subject_id', $this->subjects['Mathematics']->id)->where('sequence_id', $this->sequences[2]->id)->first();
        $this->post(route('admin.analytics.performance.follow-ups.store'), $page + [
            'about' => 'sheet', 'kind' => 'low', 'class_section_id' => $section->id, 'subject_id' => $this->subjects['Mathematics']->id,
            'target_sequence_id' => $this->sequences[2]->id, 'action' => 'send_back', 'note' => 'Check the marking of question 3',
        ])->assertSessionHasNoErrors();
        $this->assertSame('returned', $mathsSheet->fresh()->status);
        $this->assertSame('Check the marking of question 3', $mathsSheet->fresh()->admin_comment);
        $this->assertSame($mathsSheet->id, PerformanceFollowUp::where('action', 'send_back')->value('marks_submission_id'));

        // A published sheet is not sent back: it is corrected.
        $this->post(route('admin.analytics.performance.follow-ups.store'), $page + [
            'about' => 'sheet', 'class_section_id' => $section->id, 'subject_id' => $this->subjects['Biology']->id,
            'target_sequence_id' => $this->sequences[1]->id, 'action' => 'send_back', 'note' => 'x',
        ])->assertSessionHasErrors('follow_up');

        $this->post(route('admin.analytics.performance.follow-ups.close', $f), ['done' => 1, 'outcome' => 'Parents came on Friday'])->assertSessionHasNoErrors();
        $this->assertSame('done', $f->fresh()->status);
        $this->assertSame('Parents came on Friday', $f->fresh()->outcome);
        $this->assertTrue(AuditLog::where('action', 'follow_up_closed')->where('model_id', $f->id)->exists());
    }

    public function test_who_may_see_print_and_follow_up(): void
    {
        ['section' => $section, 'pupils' => $pupils] = $this->secondary();
        $page = ['term_id' => $this->term->id];

        $accountant = $this->staff('Bursar', 'accountant');
        $this->actingAs($accountant)->get(route('admin.analytics.performance', $page))->assertForbidden();

        // A role that may read the analytics, but neither print them nor act on them.
        Role::where('name', 'accountant')->first()->permissions()->attach(Permission::where('name', 'academic-analytics.view')->value('id'));
        $accountant = User::find($accountant->id);
        $this->actingAs($accountant)->get(route('admin.analytics.performance', $page))->assertOk()->assertDontSee('Findings (CSV)');
        $this->actingAs($accountant)->get(route('admin.analytics.performance.pdf', $page))->assertForbidden();
        $this->actingAs($accountant)->post(route('admin.analytics.performance.follow-ups.store'), $page + ['about' => 'student', 'student_id' => $pupils['Weak']->student_id, 'class_section_id' => $section->id, 'action' => 'talk'])->assertForbidden();

        // An administrator has the new right from the seeder.
        $admin = $this->staff('Head', 'admin');
        $this->assertTrue($admin->hasPermission('academic-analytics.follow-up'));
        $this->actingAs($admin)->post(route('admin.analytics.performance.follow-ups.store'), $page + ['about' => 'student', 'student_id' => $pupils['Weak']->student_id, 'class_section_id' => $section->id, 'action' => 'talk'])->assertSessionHasNoErrors();
        $this->assertSame(1, PerformanceFollowUp::count());

        // Closing is for the one it is given to, its author, or a holder of the right.
        $f = PerformanceFollowUp::first();
        $this->actingAs($accountant)->post(route('admin.analytics.performance.follow-ups.close', $f), ['done' => 0, 'outcome' => 'no'])->assertForbidden();
    }

    public function test_a_teacher_sees_only_the_subjects_they_teach(): void
    {
        ['section' => $section, 'maths' => $maths] = $this->secondary();
        $of = new Performance($this->term, $this->sequences[2], null, null, $maths);

        $this->assertTrue($of->mine);
        $this->assertSame(['Mathematics'], $of->subjects()->pluck('subject_name')->unique()->values()->all());
        $this->assertArrayNotHasKey('help', $this->kinds($of)); // students' findings stay with the school
    }

    public function test_a_primary_school_with_a_nursery_class(): void
    {
        $this->school('nursery_primary');
        $class3 = $this->form('Class 3', 'primary', 'nursery_primary');
        $nursery = $this->form('Nursery 1', 'nursery', 'nursery_primary');
        $section = $this->section($class3, 'Class 3A');
        $small = $this->section($nursery, 'Nursery 1A');
        $coef = ['English Language' => 2, 'Mathematics' => 2, 'Science' => 1];
        $this->subjects($class3, $coef);
        $teacher = $this->staff('Mbah', 'teacher');
        $section->update(['class_teacher_id' => $teacher->id]);

        // The boys well ahead of the girls; one girl fails everything.
        $class = ['Neba' => ['male', 15], 'Ofon' => ['male', 14.5], 'Pius' => ['male', 16], 'Quan' => ['male', 14], 'Rita' => ['female', 10], 'Sita' => ['female', 9.5], 'Tata' => ['female', 11], 'Uma' => ['female', 4]];
        foreach ($class as $name => [$sex, $ability]) {
            $e = $this->pupil($name, $sex, $section, $coef);
            $this->mark($e, 'English Language', 1, $ability + 0.5);
            $this->mark($e, 'Mathematics', 1, $ability - 0.25);
            $this->mark($e, 'Science', 1, $ability + 1.25);
        }
        $this->pupil('Vivi', 'female', $small, []);
        foreach (array_keys($coef) as $subject) {
            $this->sheet($section, $subject, 1, 'published');
        }

        $of = new Performance($this->term, $this->sequences[1], null, null, $this->admin);
        $this->assertSame(['Nursery 1A'], $of->nurserySections()->pluck('name')->all());
        $this->assertSame(8, $of->headline()['students']); // the nursery child is not in the marks
        $this->assertSame('Mbah Staff', $of->subjects()->first()->teacher['name']); // the class teacher teaches all

        $found = $this->kinds($of);
        $this->assertStringContainsString('Class 3A', implode(' ', $found['sexgap']));
        $this->assertStringContainsString('Uma Test', implode(' ', $found['failing']));
        $this->assertStringContainsString('Uma Test', implode(' ', $found['help']));

        // Pupils, not students, in a primary school; the nursery class is named.
        $this->get(route('admin.analytics.performance', ['term_id' => $this->term->id, 'sequence_id' => $this->sequences[1]->id]))->assertOk()
            ->assertSee('Pupils who need help now')->assertSee('Nursery 1A')->assertDontSee('Students who need help now');
        $this->get(route('admin.analytics.performance.pdf', ['term_id' => $this->term->id]))->assertOk();
    }
}
