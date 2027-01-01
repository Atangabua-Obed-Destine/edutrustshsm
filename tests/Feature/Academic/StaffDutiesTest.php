<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Mark;
use App\Models\MarksSubmission;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\TeacherSubjectAssignment;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The office types the marks of paper mark sheets for the teachers, as on
 * paxhitestbed: a staff duty opens those sheets, and nothing else, to someone
 * whose role does not; the sheet stays the teacher's and says who typed it.
 */
class StaffDutiesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private User $teacher;
    private User $clerk;
    private AcademicSession $session;
    private Term $term;
    private Sequence $seq;
    private ClassSection $p3;
    private ClassSection $p4;
    private Subject $maths;
    private Subject $english;
    private StudentEnrollment $p3Pupil;
    private StudentEnrollment $p4Pupil;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both', 'pass_mark' => 10, 'max_mark' => 20]);

        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);

        // Created the way the HR screen creates staff: role name only, no role record attached.
        $this->teacher = User::create(['first_name' => 'Tom', 'last_name' => 'Teacher', 'email' => 'teacher@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);
        $this->teacher->branches()->attach($this->branch->id, ['is_default' => true]);

        $this->session = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true]);
        $this->seq = Sequence::create(['branch_id' => $this->branch->id, 'name' => 'Seq 1', 'sequence_number' => 1, 'weight' => 1]);
        $batch = Batch::create(['branch_id' => $this->branch->id, 'name' => '2025', 'shortcode' => '25', 'is_active' => true]);

        $this->maths = Subject::create(['branch_id' => $this->branch->id, 'name' => 'Mathematics', 'code' => 'MTH', 'is_active' => true]);
        $this->english = Subject::create(['branch_id' => $this->branch->id, 'name' => 'English', 'code' => 'ENG', 'is_active' => true]);

        foreach (['Primary 3' => 3, 'Primary 4' => 4] as $name => $order) {
            $form = Form::create(['branch_id' => $this->branch->id, 'name' => $name, 'short_name' => 'P'.$order, 'level' => 'primary', 'school_level' => 'nursery_primary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => $order, 'is_active' => true]);
            $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'P'.$order.'A', 'max_students' => 40, 'is_active' => true]);
            foreach ([$this->maths, $this->english] as $s) {
                DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $s->id, 'coefficient' => 1, 'type' => 'core']);
            }
            DB::table('form_sequence')->insert(['form_id' => $form->id, 'term_id' => $this->term->id, 'sequence_id' => $this->seq->id]);

            $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS'.$order, 'batch_id' => $batch->id, 'first_name' => 'Pupil', 'last_name' => $name, 'date_of_birth' => '2017-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-05']);
            $enrollment = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->session->id, 'term_id' => $this->term->id, 'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2025-09-05', 'status' => 'active']);
            foreach ([$this->maths, $this->english] as $s) {
                StudentSubject::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'subject_id' => $s->id, 'coefficient' => 1]);
            }

            if ($order === 3) {
                [$this->p3, $this->p3Pupil] = [$section, $enrollment];
            } else {
                [$this->p4, $this->p4Pupil] = [$section, $enrollment];
            }
        }

        // Class teacher of P3; teaches Mathematics in P4.
        $this->p3->update(['class_teacher_id' => $this->teacher->id]);
        TeacherSubjectAssignment::create(['branch_id' => $this->branch->id, 'user_id' => $this->teacher->id, 'class_section_id' => $this->p4->id, 'subject_id' => $this->maths->id, 'academic_session_id' => $this->session->id]);

        $this->clerk = User::create(['first_name' => 'Ola', 'last_name' => 'Office', 'email' => 'office@example.test', 'password' => 'password', 'role' => 'receptionist', 'is_active' => true]);
        $this->clerk->branches()->attach($this->branch->id, ['is_default' => true]);
    }

    private function marks(ClassSection $section, Subject $subject, StudentEnrollment $pupil, float $score)
    {
        return $this->post(route('admin.marks.save'), [
            'class_section_id' => $section->id, 'subject_id' => $subject->id, 'sequence_id' => $this->seq->id,
            'marks' => [['enrollment_id' => $pupil->id, 'score' => $score]],
        ]);
    }

    private function sheet(ClassSection $section, Subject $subject): array
    {
        return ['academic_session_id' => $this->session->id, 'form_id' => $section->form_id, 'class_section_id' => $section->id,
            'subject_id' => $subject->id, 'term_id' => $this->term->id, 'sequence_id' => $this->seq->id];
    }

    /** What a request knew of duties and of who is logged in is forgotten, as between two real requests. */
    private function fresh(): void
    {
        app(\App\Services\MarkDuties::class)->forget();
        app(\App\Services\TeachingScope::class)->forget();
    }

    private function give(User $who, array $more)
    {
        $response = $this->actingAs($this->admin)->post(route('admin.staff-duties.store'), ['user_id' => $who->id] + $more);
        $this->fresh();

        return $response;
    }

    private function as(User $user): static
    {
        $this->fresh();

        return $this->actingAs($user->fresh());
    }

    public function test_the_office_types_the_sheets_its_duty_reaches_and_no_others(): void
    {
        $this->as($this->clerk)->get(route('admin.marks.index'))->assertForbidden();

        $this->give($this->clerk, ['forms' => [$this->p4->form_id], 'teacher_keeps_entry' => '1'])
            ->assertRedirect(route('admin.staff-duties.index'))->assertSessionHas('success');
        $this->assertDatabaseHas('staff_duties', ['user_id' => $this->clerk->id, 'form_id' => $this->p4->form_id, 'subject_id' => null, 'teacher_keeps_entry' => true]);

        $this->as($this->clerk);
        $this->get(route('admin.marks.index'))->assertOk()->assertSee('Primary 4')->assertDontSee('Primary 3');
        $this->get(route('admin.marks.index', $this->sheet($this->p3, $this->maths)))->assertForbidden();
        $this->marks($this->p3, $this->maths, $this->p3Pupil, 11)->assertForbidden();

        $this->marks($this->p4, $this->maths, $this->p4Pupil, 15)->assertSessionHas('success');
        $sheet = MarksSubmission::sole();
        // The sheet is the teacher's; it says who typed it.
        $this->assertSame([$this->teacher->id, $this->clerk->id], [(int) $sheet->teacher_id, (int) $sheet->typed_by]);
        $this->get(route('admin.marks.index', $this->sheet($this->p4, $this->maths)))->assertOk()->assertSee('Typed in by Ola Office for Tom Teacher.');

        // Sent in, but approved by someone else.
        $this->post(route('admin.marks.submit', $sheet), ['without_mark' => 0])->assertSessionHas('success');
        $this->post(route('admin.marks.approve', $sheet))->assertForbidden();

        // It opens the mark sheets and nothing more.
        $this->get(route('admin.report-cards.index'))->assertForbidden();
        $this->get(route('admin.staff-duties.index'))->assertForbidden();

        // Taken away, the sheets close again.
        $this->as($this->admin)->delete(route('admin.staff-duties.destroy', \App\Models\StaffDuty::sole()))->assertSessionHas('success');
        $this->as($this->clerk)->get(route('admin.marks.index'))->assertForbidden();
    }

    public function test_where_the_office_types_alone_the_teacher_reads_the_sheet_only(): void
    {
        $this->give($this->clerk, ['sections' => [$this->p3->id], 'subject_id' => $this->maths->id]);
        $this->assertDatabaseHas('staff_duties', ['class_section_id' => $this->p3->id, 'subject_id' => $this->maths->id, 'teacher_keeps_entry' => false]);

        $this->as($this->teacher);
        $this->get(route('admin.marks.index', $this->sheet($this->p3, $this->maths)))->assertOk()
            ->assertSee('Ola Office types the marks of this subject from the paper mark sheets.')->assertDontSee('name="clear_blanks"', false);
        $this->marks($this->p3, $this->maths, $this->p3Pupil, 12)->assertForbidden();
        // Their other subjects they type as ever.
        $this->marks($this->p3, $this->english, $this->p3Pupil, 12)->assertSessionHas('success');
        $this->marks($this->p4, $this->maths, $this->p4Pupil, 12)->assertSessionHas('success');

        $this->as($this->clerk);
        $this->get(route('admin.marks.index', $this->sheet($this->p3, $this->maths)))->assertOk()->assertSee('name="clear_blanks"', false);
        $this->marks($this->p3, $this->maths, $this->p3Pupil, 13)->assertSessionHas('success');
        // Only that subject of that class.
        $this->marks($this->p3, $this->english, $this->p3Pupil, 13)->assertForbidden();

        // The principal still types any.
        $this->as($this->admin);
        $this->marks($this->p3, $this->maths, $this->p3Pupil, 14)->assertSessionHas('success');
    }

    public function test_a_role_the_school_made_gets_the_sheets_by_a_duty_too(): void
    {
        $librarian = User::create(['first_name' => 'Lia', 'last_name' => 'Books', 'email' => 'lib@example.test', 'password' => 'password', 'role' => 'librarian', 'is_active' => true]);
        $this->give($librarian, ['sections' => [$this->p4->id]]);

        $this->as($librarian);
        $this->get(route('admin.marks.index'))->assertOk();
        $this->marks($this->p4, $this->english, $this->p4Pupil, 9)->assertSessionHas('success');
        $this->marks($this->p3, $this->english, $this->p3Pupil, 9)->assertForbidden();
    }

    public function test_only_who_arranges_classes_gives_duties_and_a_duty_names_classes(): void
    {
        $this->as($this->teacher)->post(route('admin.staff-duties.store'), ['user_id' => $this->clerk->id, 'forms' => [$this->p4->form_id]])->assertForbidden();
        $this->give($this->clerk, [])->assertSessionHas('error');
        $this->assertSame(0, \App\Models\StaffDuty::count());

        $this->as($this->admin)->get(route('admin.staff-duties.index'))->assertOk()->assertSee('Ola Office');
        $this->get(route('admin.teaching-assignments.index'))->assertSee(route('admin.staff-duties.index'));
    }
}
