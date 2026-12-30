<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Nothing used to say the term was over: a school could go on in the First
 * Term well into January. Now the dashboard says so to whoever may change
 * the term, two weeks before and after, and a checklist says what is left.
 */
class TermChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $head;
    private AcademicSession $year;
    private Term $first;
    private Term $second;
    private Term $third;
    private ClassSection $f1a;
    private Subject $maths;
    private StudentEnrollment $place;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $branch->id, 'school_name' => 'Test College', 'school_code' => 'TC', 'school_level_mode' => 'secondary', 'pass_mark' => 10, 'max_mark' => 20]);

        $this->head = User::create(['first_name' => 'Ada', 'last_name' => 'Head', 'email' => 'head@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->head->branches()->attach($branch->id, ['is_default' => true]);

        $this->year = AcademicSession::create(['branch_id' => $branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->first = Term::create(['branch_id' => $branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $this->second = Term::create(['branch_id' => $branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => '2027-01-05', 'end_date' => '2027-03-26', 'is_current' => false]);
        $this->third = Term::create(['branch_id' => $branch->id, 'term_number' => 3, 'name' => 'Third Term', 'start_date' => '2027-04-06', 'end_date' => '2027-06-25', 'is_current' => false]);

        $this->maths = Subject::create(['branch_id' => $branch->id, 'name' => 'Mathematics', 'code' => 'MAT', 'is_active' => true]);
        $form = Form::create(['branch_id' => $branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'secondary', 'school_level' => 'secondary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $this->maths->id, 'coefficient' => 4, 'type' => 'core']);
        foreach ([1 => $this->first, 2 => $this->first, 3 => $this->second, 4 => $this->second] as $n => $term) {
            $seq = Sequence::create(['branch_id' => $branch->id, 'name' => 'Sequence '.$n, 'sequence_number' => $n, 'weight' => 1]);
            DB::table('form_sequence')->insert(['form_id' => $form->id, 'term_id' => $term->id, 'sequence_id' => $seq->id]);
        }
        $this->f1a = ClassSection::create(['branch_id' => $branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 60, 'is_active' => true]);

        $batch = Batch::create(['branch_id' => $branch->id, 'name' => '2026', 'shortcode' => '26', 'is_active' => true]);
        $student = Student::create(['branch_id' => $branch->id, 'student_id' => 'TC1', 'batch_id' => $batch->id, 'first_name' => 'Ngum', 'last_name' => 'Ade', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-07']);
        $this->place = StudentEnrollment::create(['branch_id' => $branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->first->id, 'class_section_id' => $this->f1a->id, 'residence_type' => 'boarder', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
        StudentSubject::create(['branch_id' => $branch->id, 'student_enrollment_id' => $this->place->id, 'subject_id' => $this->maths->id, 'coefficient' => 4]);

        $this->actingAs($this->head);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_nothing_is_said_in_the_middle_of_a_term(): void
    {
        Carbon::setTestNow('2026-10-15 09:00:00');
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('id="term-reminder"', false);
    }

    public function test_two_weeks_before_the_end_the_head_is_told_what_is_left(): void
    {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('id="term-reminder"', false)
            ->assertSee('First Term ends in 8 days');

        $this->get(route('admin.term-change.index'))->assertOk()
            ->assertSee('Every mark sheet of First Term is approved')
            ->assertSee('2 mark sheets are not yet approved (Form 1A).')
            ->assertSee('Not yet published for: Form 1A.')
            ->assertSee('Make Second Term current');
    }

    public function test_after_the_end_the_term_is_changed_and_every_class_moved_into_it(): void
    {
        Carbon::setTestNow('2027-01-06 09:00:00');
        $this->get(route('admin.dashboard'))->assertSee('First Term ended on 18 Dec 2026, but it is still the current term.');

        $this->post(route('admin.term-change.switch'), ['term_id' => $this->second->id])->assertRedirect(route('admin.term-change.index'));
        $this->assertTrue($this->second->fresh()->is_current);
        $this->assertFalse($this->first->fresh()->is_current);

        // The students follow: until then the dashboard says so.
        $this->get(route('admin.dashboard'))->assertSee('Second Term is current, but 1 student is still on an earlier term.');

        $this->post(route('admin.term-change.move'))->assertSessionHas('success', '1 student moved into Second Term.');
        $now = StudentEnrollment::where('student_id', $this->place->student_id)->where('term_id', $this->second->id)->sole();
        $this->assertSame($this->f1a->id, (int) $now->class_section_id);
        $this->assertSame('boarder', $now->residence_type);
        $this->assertSame([$this->maths->id], $now->studentSubjects()->pluck('subject_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('completed', $this->place->fresh()->status, 'The First Term place stays, with its marks.');

        $this->get(route('admin.dashboard'))->assertDontSee('id="term-reminder"', false);
    }

    public function test_only_the_term_after_the_current_one_can_be_made_current_here(): void
    {
        $this->post(route('admin.term-change.switch'), ['term_id' => $this->third->id])->assertStatus(422);
        $this->assertTrue($this->first->fresh()->is_current);
    }

    public function test_at_the_end_of_the_year_the_year_end_work_is_listed(): void
    {
        Term::query()->update(['is_current' => false]);
        $this->third->update(['is_current' => true]);
        $this->place->update(['term_id' => $this->third->id]);
        Carbon::setTestNow('2027-06-28 09:00:00');

        $this->get(route('admin.dashboard'))->assertSee('The school year 2026/2027 is over');
        $this->get(route('admin.term-change.index'))->assertOk()
            ->assertSee('Before the next school year')
            ->assertSee('1 student has no year-end decision yet.')
            ->assertSee('The next school year is created');
    }

    public function test_a_new_year_with_last_years_term_dates_is_pointed_out(): void
    {
        $next = AcademicSession::create(['branch_id' => $this->year->branch_id, 'name' => '2027/2028', 'start_date' => '2027-09-01', 'end_date' => '2028-07-31', 'status' => 'upcoming', 'is_current' => false]);
        $this->year->update(['is_current' => false]);
        $next->update(['is_current' => true]);
        Carbon::setTestNow('2027-09-06 09:00:00');

        $this->get(route('admin.dashboard'))->assertSee('the terms still carry last year');
        $this->get(route('admin.term-change.index'))->assertOk()->assertSee('Give the terms this year');
    }

    public function test_staff_who_cannot_change_the_term_are_not_told(): void
    {
        Carbon::setTestNow('2027-01-06 09:00:00');
        $bursar = User::create(['first_name' => 'Bea', 'last_name' => 'Bursar', 'email' => 'bursar@example.test', 'password' => 'password', 'role' => 'accountant', 'is_active' => true]);
        $bursar->branches()->attach($this->year->branch_id, ['is_default' => true]);
        $this->assertFalse($bursar->can('term.edit'));

        $this->actingAs($bursar);
        $this->get(route('admin.term-change.index'))->assertForbidden();
        $page = $this->get(route('admin.dashboard'));
        if ($page->isOk()) {
            $page->assertDontSee('id="term-reminder"', false);
        }
    }
}
