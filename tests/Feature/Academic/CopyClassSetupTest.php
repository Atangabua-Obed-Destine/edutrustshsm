<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Mark;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Stream;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Round 4 review, section 5 (6): subjects and sequences were set one class at
 * a time, for sixteen classes.
 */
class CopyClassSetupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<string, Form> */
    private array $form;

    private Stream $science;

    private Stream $arts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        SchoolSetting::create(['school_name' => 'Trial College', 'school_code' => 'TC', 'school_level_mode' => 'secondary']);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada@copy.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);
        $this->admin->roles()->sync(Role::where('name', 'admin')->pluck('id'));
        Branch::exists() && $this->admin->branches()->attach(Branch::value('id'), ['is_default' => true]);

        AcademicSession::create(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        foreach ([1 => 'First Term', 2 => 'Second Term'] as $n => $name) {
            Term::create(['term_number' => $n, 'name' => $name, 'start_date' => '2026-09-01', 'end_date' => '2026-12-20', 'is_current' => $n === 1]);
        }
        foreach (range(1, 4) as $n) {
            Sequence::create(['sequence_number' => $n, 'name' => 'Sequence '.$n, 'weight' => 50]);
        }
        foreach ([['Form 1', 'F1', 'first_cycle', false], ['Form 2', 'F2', 'first_cycle', false], ['Form 3', 'F3', 'first_cycle', false], ['Form 4', 'F4', 'first_cycle', true], ['Lower Sixth', 'LS', 'second_cycle', true]] as $i => [$name, $short, $level, $streams]) {
            $this->form[$short] = Form::create(['name' => $name, 'short_name' => $short, 'school_level' => 'secondary', 'level' => $level, 'education_system' => 'english', 'display_order' => $i + 1, 'has_streams' => $streams]);
        }
        $this->science = Stream::create(['name' => 'Science', 'code' => 'SCI']);
        $this->arts = Stream::create(['name' => 'Arts', 'code' => 'ART']);
        $this->form['F4']->streams()->attach([$this->science->id, $this->arts->id]);
        $this->form['LS']->streams()->attach([$this->science->id]);
        foreach (['Mathematics' => 'MAT', 'English' => 'ENG'] as $name => $code) {
            Subject::create(['name' => $name, 'code' => $code]);
        }
    }

    private function subjectRows(string $form): array
    {
        return DB::table('form_subject')->where('form_id', $this->form[$form]->id)->join('subjects', 'subjects.id', '=', 'form_subject.subject_id')
            ->orderBy('stream_id')->orderBy('code')->get()->map(fn ($r) => $r->code.' '.(float) $r->coefficient.' '.$r->type.($r->stream_id ? ' '.($r->stream_id === $this->science->id ? 'SCI' : 'ART') : ''))->all();
    }

    private function teach(string $form, array $subjects, ?int $stream = null): void
    {
        foreach ($subjects as $code => $coefficient) {
            DB::table('form_subject')->insert(['form_id' => $this->form[$form]->id, 'subject_id' => Subject::where('code', $code)->value('id'), 'stream_id' => $stream, 'coefficient' => $coefficient, 'type' => 'core', 'subject_master_id' => $this->admin->id]);
        }
    }

    private function copySubjects(string $from, array $to, array $more = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.subject-enrollments.copy', $this->form[$from]), ['to' => array_map(fn ($f) => $this->form[$f]->id, $to)] + $more);
    }

    public function test_the_subjects_of_one_class_are_given_to_the_others_of_its_cycle(): void
    {
        $this->teach('F1', ['MAT' => 5, 'ENG' => 4.5]);
        $this->teach('F3', ['ENG' => 2]);

        $this->actingAs($this->admin)->get(route('admin.subject-enrollments.configure', $this->form['F1']))->assertOk()
            ->assertSee(route('admin.subject-enrollments.copy', $this->form['F1']), false)->assertSee('Tick all of First Cycle')->assertSee('Lower Sixth');

        $this->copySubjects('F1', ['F2', 'F3', 'F4'])->assertSessionHas('success', 'Copied to Form 2, Form 4.')->assertSessionHas('error', 'Not copied: Form 3 (it has its own already).');
        $this->assertSame(['ENG 4.5 core', 'MAT 5 core'], $this->subjectRows('F2'));
        $this->assertSame(['ENG 2 core'], $this->subjectRows('F3'));
        // Each stream of Form 4 takes the list.
        $this->assertSame(['ENG 4.5 core SCI', 'MAT 5 core SCI', 'ENG 4.5 core ART', 'MAT 5 core ART'], $this->subjectRows('F4'));
        $this->assertNull(DB::table('form_subject')->where('form_id', $this->form['F2']->id)->value('subject_master_id'), 'who heads the subject in one class does not head it in the other');

        $this->copySubjects('F1', ['F3'], ['replace' => 1])->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertSame(['ENG 4.5 core', 'MAT 5 core'], $this->subjectRows('F3'));
    }

    public function test_only_the_streams_both_classes_have_are_copied(): void
    {
        $this->teach('F4', ['MAT' => 5], $this->science->id);
        $this->teach('F4', ['ENG' => 5], $this->arts->id);

        $this->copySubjects('F4', ['LS', 'F2'])->assertSessionHas('success', 'Copied to Lower Sixth.')->assertSessionHas('error', 'Not copied: Form 2 (it has no streams, and Form 4 has).');
        $this->assertSame(['MAT 5 core SCI'], $this->subjectRows('LS'));
        $this->assertSame([], $this->subjectRows('F2'));
    }

    public function test_sequences_are_copied_and_a_class_with_marks_is_left(): void
    {
        [$s1, $s2, $s3, $s4] = Sequence::orderBy('sequence_number')->pluck('id')->all();
        [$t1, $t2] = Term::orderBy('term_number')->pluck('id')->all();
        $set = fn (string $form, array $rows) => DB::table('form_sequence')->insert(array_map(fn ($r) => ['form_id' => $this->form[$form]->id, 'stream_id' => null, 'term_id' => $r[0], 'sequence_id' => $r[1], 'created_at' => now(), 'updated_at' => now()], $rows));
        $of = fn (string $form) => DB::table('form_sequence')->where('form_id', $this->form[$form]->id)->orderBy('term_id')->orderBy('sequence_id')->get()->map(fn ($r) => [$r->term_id, $r->sequence_id])->all();
        $all = [[$t1, $s1], [$t1, $s2], [$t2, $s3], [$t2, $s4]];
        $set('F1', $all);
        $set('F3', [[$t1, $s1]]);

        $class = ClassSection::create(['form_id' => $this->form['F3']->id, 'section' => 'A', 'name' => 'Form 3A', 'max_students' => 40, 'is_active' => true]);
        $pupil = Student::create(['student_id' => 'TC1', 'first_name' => 'Bih', 'last_name' => 'Pupil', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-07']);
        $enrolment = StudentEnrollment::create(['student_id' => $pupil->id, 'academic_session_id' => AcademicSession::current()->id, 'term_id' => $t1, 'class_section_id' => $class->id, 'enrollment_date' => '2026-09-07', 'status' => 'active']);
        Mark::create(['student_enrollment_id' => $enrolment->id, 'subject_id' => Subject::value('id'), 'sequence_id' => $s1, 'score' => 12, 'entered_by' => $this->admin->id]);

        $this->actingAs($this->admin)->get(route('admin.sequence-enrollments.configure', $this->form['F1']))->assertOk()->assertSee(route('admin.sequence-enrollments.copy', $this->form['F1']), false);
        $this->post(route('admin.sequence-enrollments.copy', $this->form['F1']), ['to' => [$this->form['F2']->id, $this->form['F3']->id], 'replace' => 1])
            ->assertSessionHas('success', 'Copied to Form 2.')->assertSessionHas('error', 'Not copied: Form 3 (it has marks in its sequences. Change them on its own page).');
        $this->assertSame($all, $of('F2'));
        $this->assertSame([[$t1, $s1]], $of('F3'));
    }

    public function test_it_takes_the_right_to_set_them_and_a_class(): void
    {
        $this->teach('F1', ['MAT' => 5]);
        $this->copySubjects('F1', [])->assertSessionHasErrors('to');

        $teacher = User::create(['first_name' => 'Tom', 'last_name' => 'Teacher', 'email' => 'tom@copy.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);
        $teacher->roles()->sync(Role::where('name', 'teacher')->pluck('id'));
        $this->actingAs($teacher)->post(route('admin.subject-enrollments.copy', $this->form['F1']), ['to' => [$this->form['F2']->id]])->assertForbidden();
        $this->assertSame([], $this->subjectRows('F2'));
    }
}
