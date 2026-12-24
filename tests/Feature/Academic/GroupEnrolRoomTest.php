<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Group Enrol used to mark a pupil's enrolment completed before checking the
 * new class had room: with the class full, the pupil was left in no class at
 * all, under a green message. And a change of class within the same term hit
 * the unique key and showed raw SQL (paxhitestbed round 4, U5).
 */
class GroupEnrolRoomTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private AcademicSession $year;
    private Term $first;
    private Term $second;
    private ClassSection $a;
    private ClassSection $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20, 'school_level_mode' => 'secondary']);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $this->year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->first = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $this->second = Term::create(['branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => '2027-01-05', 'end_date' => '2027-03-30', 'is_current' => false]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $this->a = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $this->b = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'B', 'name' => 'Form 1B', 'max_students' => 2, 'is_active' => true]);
    }

    private function pupil(string $first, ClassSection $section, Term $term): Student
    {
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Parent '.$first, 'guardian_phone' => '67700'.random_int(1000, 9999), 'emergency_contact_name' => 'P', 'emergency_contact_phone' => '677000000']);
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS'.random_int(10000, 99999), 'first_name' => $first, 'last_name' => 'PUPIL',
            'date_of_birth' => '2014-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2026-09-07']);
        StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->year->id, 'term_id' => $term->id,
            'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);

        return $student;
    }

    private function move(array $students, ClassSection $to, Term $term)
    {
        return $this->post(route('admin.group-enrol.enrol'), ['student_ids' => array_map(fn ($s) => $s->id, $students), 'target_session_id' => $this->year->id,
            'target_form_id' => $to->form_id, 'target_section_id' => $to->id, 'target_term_id' => $term->id]);
    }

    public function test_a_pupil_who_does_not_fit_keeps_their_class_and_is_named(): void
    {
        $this->pupil('Full1', $this->b, $this->second);
        $this->pupil('Full2', $this->b, $this->second);
        $bih = $this->pupil('Bih', $this->a, $this->first);

        $this->move([$bih], $this->b, $this->second)
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'Bih PUPIL') && str_contains($m, 'Form 1B is full'))
            ->assertSessionMissing('success');  // nobody moved: no green message (R9)

        $active = StudentEnrollment::where('student_id', $bih->id)->where('status', 'active')->get();
        $this->assertCount(1, $active, 'still in a class');
        $this->assertSame($this->a->id, $active->first()->class_section_id, 'the class they had');
    }

    public function test_the_ones_who_fit_move_and_the_rest_are_named(): void
    {
        $this->pupil('Full1', $this->b, $this->second);
        $one = $this->pupil('One', $this->a, $this->first);
        $two = $this->pupil('Two', $this->a, $this->first);

        $this->move([$one, $two], $this->b, $this->second)
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 student'))
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'Two PUPIL') && ! str_contains($m, 'One PUPIL'));

        $this->assertSame($this->b->id, StudentEnrollment::where('student_id', $one->id)->where('status', 'active')->value('class_section_id'));
        $this->assertSame($this->a->id, StudentEnrollment::where('student_id', $two->id)->where('status', 'active')->value('class_section_id'));
    }

    public function test_a_change_of_class_within_the_same_term_is_said_in_words(): void
    {
        $bih = $this->pupil('Bih', $this->a, $this->first);

        $response = $this->move([$bih], $this->b, $this->first);

        $response->assertSessionHas('warning', fn ($m) => str_contains($m, 'already enrolled for this term in Form 1A'));
        $this->assertStringNotContainsString('SQLSTATE', (string) session('error').(string) session('warning'));
        $this->assertSame($this->a->id, StudentEnrollment::where('student_id', $bih->id)->where('status', 'active')->value('class_section_id'));
    }
}
