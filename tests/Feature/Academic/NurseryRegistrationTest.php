<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\Term;
use App\Models\User;
use App\Support\LevelContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Registering a nursery or primary pupil, end to end through the controller.
 *
 * The screen was built for secondary intake, where an entry certificate and a
 * cycle exist. A pupil starting Nursery 1 has neither, so the question is
 * whether anything on the way to the database still insists on them.
 */
class NurseryRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private Batch $batch;
    private Term $term;

    protected function setUp(): void
    {
        parent::setUp();
        // The papers uploaded here never land among the school's own.
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::fake('public');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);

        SchoolSetting::create([
            'branch_id' => $this->branch->id, 'school_name' => 'Test School',
            'school_code' => 'TS', 'school_level_mode' => 'both',
        ]);

        $admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin',
            'email' => 'admin@example.test', 'password' => 'password',
            'role' => 'super_admin', 'is_active' => true,
        ]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        AcademicSession::create([
            'branch_id' => $this->branch->id, 'name' => '2025/2026',
            'start_date' => '2025-09-01', 'end_date' => '2026-07-31',
            'status' => 'active', 'is_current' => true,
        ]);
        $this->term = Term::create([
            'branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term',
            'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true,
        ]);
        $this->batch = Batch::create([
            'branch_id' => $this->branch->id, 'name' => '2025', 'shortcode' => '25', 'is_active' => true,
        ]);

        LevelContext::set('nursery_primary');
    }

    private function nurseryForm(): Form
    {
        return Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Nursery 1', 'short_name' => 'N1',
            'level' => 'nursery', 'school_level' => 'nursery_primary',
            'education_system' => 'english', 'has_streams' => false,
            'display_order' => 1, 'is_active' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(ClassSection $section): array
    {
        return [
            'batch_id' => $this->batch->id,
            'admission_date' => '2025-09-05',
            'form_id' => $section->form_id,
            'class_section_id' => $section->id,
            'term_id' => $this->term->id,
            'residence_type' => 'day',
            'cycle' => 'nursery',
            'education_system' => 'english',
            'first_name' => 'Bih', 'last_name' => 'Ngwa',
            // A three-year-old starting Nursery 1.
            'date_of_birth' => '2022-04-11',
            'gender' => 'female',
            'emergency_contact_name' => 'Mami Ngwa',
            'emergency_contact_phone' => '677000111',
            'mother_name' => 'Mami Ngwa',
            'mother_phone' => '677000111',
        ];
    }

    public function test_a_nursery_pupil_registers_without_an_entry_certificate(): void
    {
        $form = $this->nurseryForm();
        $section = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $form->id,
            'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true,
        ]);

        $this->post(route('admin.students.store'), $this->payload($section))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $student = Student::firstOrFail();
        $this->assertSame('TS250001', $student->student_id);

        // The pupil must land in a class, not merely exist.
        $enrollment = $student->enrollments()->firstOrFail();
        $this->assertSame($section->id, $enrollment->class_section_id);
        $this->assertNull($enrollment->stream_id);
        $this->assertSame('active', $enrollment->status);
    }

    public function test_the_gce_certificate_is_not_demanded_of_a_primary_pupil(): void
    {
        $form = Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Class 6', 'short_name' => 'C6',
            'level' => 'primary', 'school_level' => 'nursery_primary',
            'education_system' => 'english', 'has_streams' => false,
            'display_order' => 6, 'is_active' => true,
        ]);
        $section = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $form->id,
            'section' => 'A', 'name' => 'Class 6A', 'max_students' => 40, 'is_active' => true,
        ]);

        $payload = $this->payload($section);
        $payload['cycle'] = 'primary';
        $payload['date_of_birth'] = '2014-04-11';   // a Class 6 pupil, not the three-year-old of the nursery payload

        $this->post(route('admin.students.store'), $payload)->assertSessionHasNoErrors();

        $this->assertSame(1, Student::count());
    }
    public function test_the_screen_says_so_when_the_level_has_no_classes_yet(): void
    {
        // Nursery/Primary mode with no nursery classes created: the Form dropdown
        // can only be empty, so the screen has to say why.
        $this->get(route('admin.students.create'))
            ->assertSuccessful()
            ->assertSee(__('No classes have been set up for :level yet, so nobody can be registered into one.', [
                'level' => __('Nursery / Primary'),
            ]), false);
    }

    public function test_the_education_system_opens_on_one_that_has_classes(): void
    {
        // A French-language nursery. Opening on English would show an empty list.
        Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Maternelle 1', 'short_name' => 'M1',
            'level' => 'nursery', 'school_level' => 'nursery_primary',
            'education_system' => 'french', 'has_streams' => false,
            'display_order' => 1, 'is_active' => true,
        ]);

        $response = $this->get(route('admin.students.create'))->assertSuccessful();

        $this->assertSame('french', $response->viewData('educationSystem'));
        $response->assertSee('value="french" selected', false);
    }
    public function test_a_pupil_cannot_be_admitted_into_another_forms_section(): void
    {
        $nursery = $this->nurseryForm();
        $nurserySection = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $nursery->id,
            'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true,
        ]);

        $secondary = Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1',
            'level' => 'first_cycle', 'school_level' => 'secondary',
            'education_system' => 'english', 'has_streams' => false,
            'display_order' => 1, 'is_active' => true,
        ]);
        $secondarySection = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $secondary->id,
            'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true,
        ]);

        // The screen resets the section whenever the form changes; a replayed
        // POST does not, and a nursery pupil would land in Form 1A.
        $payload = $this->payload($nurserySection);
        $payload['class_section_id'] = $secondarySection->id;

        $this->post(route('admin.students.store'), $payload)
            ->assertSessionHasErrors('class_section_id');

        $this->assertSame(0, Student::count());
    }

    public function test_a_stream_from_another_form_is_rejected(): void
    {
        $nursery = $this->nurseryForm();
        $section = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $nursery->id,
            'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true,
        ]);

        $stream = \App\Models\Stream::create([
            'branch_id' => $this->branch->id, 'name' => 'Science', 'code' => 'SCI', 'is_active' => true,
        ]);

        $payload = $this->payload($section);
        $payload['stream_id'] = $stream->id;

        $this->post(route('admin.students.store'), $payload)
            ->assertSessionHasErrors('stream_id');

        $this->assertSame(0, Student::count());
    }

    /** Two families giving the same neighbour as emergency contact are not one family (paxhitestbed round 4, U6). */
    public function test_a_shared_emergency_contact_does_not_make_one_family(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        $pastor = ['emergency_contact_name' => 'Pastor Ndi', 'emergency_contact_phone' => '699123456'];

        $this->post(route('admin.students.store'), array_merge($this->payload($section), $pastor))->assertSessionHasNoErrors();
        $this->post(route('admin.students.store'), array_merge($this->payload($section), $pastor, ['first_name' => 'Che', 'last_name' => 'Fru',
            'mother_name' => 'Mama Fru', 'mother_phone' => '677999888']))->assertSessionHasNoErrors()->assertSessionMissing('guardian_question');

        $this->assertSame(2, Student::count());
        $this->assertSame(2, \App\Models\Guardian::count(), 'two families');
    }

    /** A parent's phone already on file is a question, not a silent merge (U6). */
    public function test_a_shared_parent_phone_is_asked_about_before_anything_is_saved(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        $this->post(route('admin.students.store'), $this->payload($section))->assertSessionHasNoErrors();
        $family = \App\Models\Guardian::firstOrFail();
        $sibling = array_merge($this->payload($section), ['first_name' => 'Ayuk', 'date_of_birth' => '2021-02-02']);

        $this->post(route('admin.students.store'), $sibling)
            ->assertRedirect()
            ->assertSessionHas('guardian_question', fn ($q) => $q['id'] === $family->id && str_contains(implode(' ', $q['children']), 'Bih'));
        $this->assertSame(1, Student::count(), 'nothing saved until answered');
        $this->get(route('admin.students.create'))->assertOk()->assertSee('Is this student of the same family?', false);

        $this->post(route('admin.students.store'), $sibling + ['same_family' => (string) $family->id])->assertSessionHasNoErrors();
        $this->assertSame(2, Student::count());
        $this->assertSame(1, \App\Models\Guardian::count(), 'the same family, as answered');

        $this->post(route('admin.students.store'), array_merge($sibling, ['first_name' => 'Other', 'same_family' => 'no']))->assertSessionHasNoErrors();
        $this->assertSame(2, \App\Models\Guardian::count(), 'a different family, as answered');
    }

    /** After the family question the form opens where Register is (R6). */
    public function test_after_the_family_question_the_form_opens_on_the_last_step(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        $this->post(route('admin.students.store'), $this->payload($section))->assertSessionHasNoErrors();
        $this->post(route('admin.students.store'), array_merge($this->payload($section), ['first_name' => 'Ayuk', 'date_of_birth' => '2021-02-02']))->assertSessionHas('guardian_question');

        $this->get(route('admin.students.create'))->assertOk()->assertSee('goToTab(totalTabs);', false);
    }

    /** Joy Fon registered twice in a row: the second stops and names the first (paxhitestbed round 4, H4). */
    public function test_the_same_child_registered_twice_is_stopped_with_the_existing_matricule(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        $joy = array_merge($this->payload($section), ['first_name' => 'Joy', 'last_name' => 'Fon', 'date_of_birth' => '2022-05-14']);

        $this->post(route('admin.students.store'), $joy)->assertSessionHasNoErrors();
        $first = Student::sole();

        $this->post(route('admin.students.store'), array_merge($joy, ['first_name' => ' joy ', 'last_name' => 'FON']))
            ->assertSessionHas('pupil_exists', fn ($p) => $p['student_id'] === $first->student_id && $p['id'] === $first->id);
        $this->assertSame(1, Student::count(), 'nothing saved');

        $html = $this->get(route('admin.students.create'))->assertOk()->getContent();
        $this->assertStringContainsString('data-pupil-exists', $html);
        $this->assertStringContainsString('is already registered as '.$first->student_id, html_entity_decode($html, ENT_QUOTES));
        $this->assertStringContainsString(route('admin.students.show', $first), $html, 'open that record');
        $this->assertStringContainsString('name="another_child"', $html);
        $this->assertStringContainsString('goToTab(totalTabs);', $html);
    }

    /** Said deliberately, another child of the same name and birth date is registered; twins are never stopped (H4). */
    public function test_another_child_is_registered_when_said_and_twins_are_not_stopped(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        $joy = array_merge($this->payload($section), ['first_name' => 'Joy', 'last_name' => 'Fon', 'date_of_birth' => '2022-05-14']);
        $this->post(route('admin.students.store'), $joy)->assertSessionHasNoErrors();

        $this->post(route('admin.students.store'), array_merge($joy, ['first_name' => 'Joyce', 'same_family' => (string) \App\Models\Guardian::value('id')]))
            ->assertSessionMissing('pupil_exists');
        $this->assertSame(2, Student::count(), 'a twin with another first name');

        $this->post(route('admin.students.store'), $joy + ['another_child' => '1', 'same_family' => 'no'])->assertSessionMissing('pupil_exists');
        $this->assertSame(3, Student::count(), 'registered as said');
        $this->assertSame(3, Student::pluck('student_id')->unique()->count());
    }

    /** Born yesterday, born 1926, admitted 2036, too young for the class: refused with the reason (round 4, H4). */
    public function test_unbelievable_birth_and_admission_dates_are_refused(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        $cases = [
            ['date_of_birth' => now()->subDay()->toDateString(), 'admission_date' => now()->toDateString(), 'too young for Nursery 1'],
            ['date_of_birth' => '1926-01-01', 'past school age'],
            ['admission_date' => '2036-01-01', 'more than a year ahead'],
            ['admission_date' => '1990-09-01', 'before the birth date'],
        ];
        foreach ($cases as $case) {
            $words = array_pop($case);
            $this->post(route('admin.students.store'), array_merge($this->payload($section), $case))->assertSessionHasErrors('date_of_birth');
            $this->assertStringContainsString($words, implode(' ', session('errors')->get('date_of_birth')));
        }
        $this->assertSame(0, Student::count());
    }

    /** A full class takes nobody more; "call me" is not a phone number (round 4, H4). */
    public function test_a_full_class_and_a_phone_that_is_not_a_number_are_refused(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 1, 'is_active' => true]);

        $this->post(route('admin.students.store'), array_merge($this->payload($section), ['emergency_contact_phone' => 'call me']))
            ->assertSessionHasErrors('emergency_contact_phone');
        $this->post(route('admin.students.store'), array_merge($this->payload($section), ['mother_phone' => '67700']))->assertSessionHasErrors('mother_phone');
        $this->post(route('admin.students.store'), array_merge($this->payload($section), ['mother_phone' => '+237 677-00.01/11']))->assertSessionHasNoErrors();
        $this->assertSame(1, Student::count());

        $this->post(route('admin.students.store'), array_merge($this->payload($section), ['first_name' => 'Second', 'same_family' => 'no']))->assertSessionHasErrors('class_section_id');
        $this->assertStringContainsString('Nursery 1A is full', implode(' ', session('errors')->get('class_section_id')));
        $this->assertSame(1, Student::count());
    }

    private function classOf(string $name, string $level, string $schoolLevel): ClassSection
    {
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => $name, 'short_name' => substr($name, 0, 3), 'level' => $level, 'school_level' => $schoolLevel,
            'education_system' => 'english', 'has_streams' => false, 'display_order' => 9, 'is_active' => true]);

        return ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => $name.' A', 'max_students' => 40, 'is_active' => true]);
    }

    /** Age is judged for the class the pupil is in now, not on the day the school first admitted them (round 4 review, 1). */
    public function test_pupils_admitted_young_years_ago_are_accepted_in_their_class_today(): void
    {
        $now = today();
        $cases = [
            // class, level, school level, born (years ago), admitted (years ago)
            ['Lower Sixth', 'second_cycle', 'secondary', 17, 6],   // joined in Form 1 at 11
            ['Form 1', 'first_cycle', 'secondary', 12, 9],          // joined in Nursery at 3
            ['Class 4', 'primary', 'nursery_primary', 9, 6],        // joined in Nursery at 3
        ];
        foreach ($cases as $n => [$class, $level, $schoolLevel, $bornAgo, $admittedAgo]) {
            $section = $this->classOf($class, $level, $schoolLevel);
            $payload = array_merge($this->payload($section), ['first_name' => 'Pupil'.$n, 'cycle' => $level, 'same_family' => 'no',
                'date_of_birth' => $now->copy()->subYears($bornAgo)->subMonths(2)->toDateString(),
                'admission_date' => $now->copy()->subYears($admittedAgo)->toDateString()]);
            if ($level === 'second_cycle') {
                $payload['gce_ol_certificate_file'] = \Illuminate\Http\UploadedFile::fake()->create('ol.pdf', 10, 'application/pdf');
            }
            $this->post(route('admin.students.store'), $payload)->assertSessionHasNoErrors();
        }
        $this->assertSame(3, Student::count());

        // Correcting the Form 1 pupil's birth date by a day is accepted.
        $form1 = Student::where('first_name', 'Pupil1')->firstOrFail();
        $this->put(route('admin.students.update', $form1), [
            'first_name' => 'Pupil1', 'last_name' => 'Ngwa', 'date_of_birth' => $form1->date_of_birth->copy()->addDay()->toDateString(), 'gender' => 'female', 'status' => 'active',
            'emergency_contact_name' => 'Mami Ngwa', 'emergency_contact_phone' => '677000111',
        ])->assertSessionHasNoErrors();
        $this->assertSame($form1->date_of_birth->copy()->addDay()->toDateString(), $form1->fresh()->date_of_birth->toDateString());
    }

    /** An application in June is judged on the coming September: a child turning 2 in August is accepted (round 4 review, 1). */
    public function test_an_application_is_judged_on_the_start_of_the_year_applied_for(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-06-15');
        try {
            $this->assertSame('2026-09-01', \App\Support\PupilDates::comingYearStart()->toDateString());
            $this->assertSame([], \App\Support\PupilDates::problems('2024-08-01', null, 'nursery', 'Nursery 1', \App\Support\PupilDates::comingYearStart()));
            $this->assertNotSame([], \App\Support\PupilDates::problems('2024-08-01', null, 'nursery', 'Nursery 1', \App\Support\PupilDates::currentYearStart()), 'judged on today it would be refused');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    /** 0000000000, 11111111, a date, or two numbers in one box are not phone numbers (round 4 review, 4). */
    public function test_repeated_digits_dates_and_two_numbers_in_a_box_are_refused(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        foreach (['0000000000', '11111111', '12/05/2018', '677123456/699123456'] as $junk) {
            $this->post(route('admin.students.store'), array_merge($this->payload($section), ['mother_phone' => $junk]))->assertSessionHasErrors('mother_phone');
        }
        $this->assertStringContainsString('one number per box', implode(' ', session('errors')->get('mother_phone')));
        $this->assertSame(0, Student::count());
    }

    /** An old number on file that is not valid does not block an unrelated correction; it is shown as a warning (round 4 review, 4). */
    public function test_an_old_bad_number_does_not_block_correcting_a_name(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        $this->post(route('admin.students.store'), $this->payload($section))->assertSessionHasNoErrors();
        $pupil = Student::sole();
        $pupil->guardian->forceFill(['father_phone' => '677123456/699123456'])->save();

        $this->get(route('admin.students.edit', $pupil))->assertOk()->assertSee('data-odd-phones', false)->assertSee('677123456/699123456');

        $edit = ['first_name' => 'Bihh', 'last_name' => 'Ngwa', 'date_of_birth' => '2022-04-11', 'gender' => 'female', 'status' => 'active',
            'father_phone' => '677123456/699123456', 'mother_phone' => '677000111', 'emergency_contact_name' => 'Mami Ngwa', 'emergency_contact_phone' => '677000111'];
        $this->put(route('admin.students.update', $pupil), $edit)->assertSessionHasNoErrors();
        $this->assertSame('Bihh', $pupil->fresh()->first_name);

        $this->put(route('admin.students.update', $pupil), array_merge($edit, ['father_phone' => 'call me']))->assertSessionHasErrors('father_phone');
    }

    /** Moving a pupil into a full class on the edit page is refused; a pupil staying in an overfull class still saves (round 4 review, 3). */
    public function test_the_edit_page_does_not_move_a_pupil_into_a_full_class(): void
    {
        $form = $this->nurseryForm();
        $full = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 1, 'is_active' => true]);
        $other = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'B', 'name' => 'Nursery 1B', 'max_students' => 25, 'is_active' => true]);
        $this->post(route('admin.students.store'), $this->payload($full))->assertSessionHasNoErrors();
        $this->post(route('admin.students.store'), array_merge($this->payload($other), ['first_name' => 'Che', 'same_family' => 'no']))->assertSessionHasNoErrors();
        $che = Student::where('first_name', 'Che')->firstOrFail();
        $edit = ['first_name' => 'Che', 'last_name' => 'Ngwa', 'date_of_birth' => '2022-04-11', 'gender' => 'female', 'status' => 'active',
            'emergency_contact_name' => 'Mami Ngwa', 'emergency_contact_phone' => '677000111', 'residence_type' => 'day'];

        $this->put(route('admin.students.update', $che), $edit + ['class_section_id' => $full->id])->assertSessionHasErrors('class_section_id');
        $this->assertSame($other->id, $che->fresh()->currentEnrollment->class_section_id);

        // Nursery 1B made overfull: Che, staying there, can still be saved.
        $other->update(['max_students' => 0]);
        \App\Models\StudentEnrollment::query()->update(['class_section_id' => $full->id]);
        $this->put(route('admin.students.update', $che), ['first_name' => 'Chee', 'class_section_id' => $full->id] + $edit)->assertSessionHasNoErrors();
        $this->assertSame('Chee', $che->fresh()->first_name);
    }

    /** "Fon Joy" for "Joy Fon", and "Marie-Claire" for "Marie Claire", are the same child (round 4 review). */
    public function test_names_swapped_or_hyphenated_are_recognised_as_the_same_child(): void
    {
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->nurseryForm()->id, 'section' => 'A', 'name' => 'Nursery 1A', 'max_students' => 25, 'is_active' => true]);
        $this->post(route('admin.students.store'), array_merge($this->payload($section), ['first_name' => 'Marie-Claire', 'last_name' => 'Fon']))->assertSessionHasNoErrors();

        $this->post(route('admin.students.store'), array_merge($this->payload($section), ['first_name' => 'Fon', 'last_name' => 'Marie Claire']))->assertSessionHas('pupil_exists');
        $this->post(route('admin.students.store'), array_merge($this->payload($section), ['first_name' => 'marie claire', 'last_name' => 'FON']))->assertSessionHas('pupil_exists');
        $this->assertSame(1, Student::count());
    }

}
