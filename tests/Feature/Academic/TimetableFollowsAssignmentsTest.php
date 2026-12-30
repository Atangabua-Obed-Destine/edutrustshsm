<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\SchoolSetting;
use App\Models\Subject;
use App\Models\TeacherSubjectAssignment;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The class schedule and Who Teaches What were two lists that never met: the
 * schedule could name one teacher for Form 1B English and Who Teaches What
 * another. Who Teaches What stays the record; the schedule follows it, an
 * empty box can be filled from the schedule, and a difference is shown.
 */
class TimetableFollowsAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $che;
    private User $ayuk;
    private AcademicSession $session;
    private ClassSection $f1b;
    private Subject $english;
    private Subject $maths;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $branch->id, 'school_name' => 'Test College', 'school_code' => 'TC', 'school_level_mode' => 'secondary', 'pass_mark' => 10, 'max_mark' => 20]);

        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->che = User::create(['first_name' => 'John', 'last_name' => 'Che', 'email' => 'che@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);
        $this->ayuk = User::create(['first_name' => 'Judith', 'last_name' => 'Ayuk', 'email' => 'ayuk@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);

        $this->session = AcademicSession::create(['branch_id' => $branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);

        $this->english = Subject::create(['branch_id' => $branch->id, 'name' => 'English Language', 'code' => 'ENG', 'is_active' => true]);
        $this->maths = Subject::create(['branch_id' => $branch->id, 'name' => 'Mathematics', 'code' => 'MAT', 'is_active' => true]);

        $form = Form::create(['branch_id' => $branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'secondary', 'school_level' => 'secondary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        foreach ([$this->english, $this->maths] as $s) {
            DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $s->id, 'coefficient' => 1, 'type' => 'core']);
        }
        $this->f1b = ClassSection::create(['branch_id' => $branch->id, 'form_id' => $form->id, 'section' => 'B', 'name' => 'Form 1B', 'max_students' => 60, 'is_active' => true]);

        $this->actingAs($this->admin);
    }

    private function period(User $teacher, Subject $subject, string $day, string $start): void
    {
        TimetableEntry::create([
            'academic_session_id' => $this->session->id, 'class_section_id' => $this->f1b->id, 'subject_id' => $subject->id,
            'teacher_id' => $teacher->id, 'day_of_week' => $day, 'start_time' => $start, 'end_time' => date('H:i', strtotime($start) + 3600),
        ]);
    }

    public function test_empty_subjects_are_filled_from_the_class_schedule_and_named_ones_stay(): void
    {
        // English: Che has two periods, Ayuk one; Che teaches most of it.
        $this->period($this->che, $this->english, 'monday', '08:00');
        $this->period($this->che, $this->english, 'tuesday', '08:00');
        $this->period($this->ayuk, $this->english, 'wednesday', '08:00');
        // Maths is already Ayuk's on Who Teaches What; the schedule says Che.
        $this->period($this->che, $this->maths, 'monday', '10:00');
        TeacherSubjectAssignment::create(['academic_session_id' => $this->session->id, 'class_section_id' => $this->f1b->id, 'subject_id' => $this->maths->id, 'user_id' => $this->ayuk->id]);

        $this->get(route('admin.teaching-assignments.index'))->assertSuccessful()
            ->assertSee(__('Fill empty subjects from the class schedule'))
            ->assertSee('The class schedule names someone else for 1 subject');

        $this->post(route('admin.teaching-assignments.fill-from-timetable'))->assertRedirect()
            ->assertSessionHas('success', '1 subject filled in from the class schedule.');

        $who = TeacherSubjectAssignment::where('class_section_id', $this->f1b->id)->pluck('user_id', 'subject_id');
        $this->assertSame($this->che->id, (int) $who[$this->english->id]);
        $this->assertSame($this->ayuk->id, (int) $who[$this->maths->id], 'A subject that already names a teacher is not overwritten.');

        // Nothing left to fill: the button goes away.
        $this->get(route('admin.teaching-assignments.index'))->assertDontSee(__('Fill empty subjects from the class schedule'));
    }

    public function test_the_class_schedule_is_given_who_teaches_what_for_its_class(): void
    {
        TeacherSubjectAssignment::create(['academic_session_id' => $this->session->id, 'class_section_id' => $this->f1b->id, 'subject_id' => $this->english->id, 'user_id' => $this->che->id]);

        $this->get(route('admin.timetable.class-schedule', ['academic_session_id' => $this->session->id, 'form_id' => $this->f1b->form_id, 'class_section_id' => $this->f1b->id]))
            ->assertSuccessful()
            ->assertViewHas('assignedTeachers', [$this->english->id => $this->che->id])
            ->assertSee(__('Choosing a subject fills in its teacher from'));
    }
}
