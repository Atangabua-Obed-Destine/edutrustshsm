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
        $this->get(route('admin.students.create'))->assertOk()->assertSee('Is this pupil of the same family?', false);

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

    /** Families joined only by an emergency number before today can be found (R6). */
    public function test_families_joined_only_by_an_emergency_number_are_listed(): void
    {
        $joined = \App\Models\Guardian::create(['branch_id' => $this->branch->id, 'emergency_contact_name' => 'Pastor Ndi', 'emergency_contact_phone' => '699123456']);
        $real = \App\Models\Guardian::create(['branch_id' => $this->branch->id, 'mother_name' => 'Mami', 'mother_phone' => '677000111', 'emergency_contact_name' => 'Mami', 'emergency_contact_phone' => '677000111']);
        foreach ([[$joined, 'Ade', 'A1'], [$joined, 'Bisi', 'A2'], [$real, 'Cho', 'B1'], [$real, 'Dan', 'B2']] as [$g, $first, $id]) {
            $student = \App\Models\Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS'.$id, 'first_name' => $first, 'last_name' => 'Kid', 'date_of_birth' => '2020-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01']);
            $g->students()->attach($student->id, ['relationship' => 'Parent', 'is_primary' => true, 'can_access_portal' => true]);
        }

        $html = $this->get(route('admin.parent-portal.duplicates'))->assertOk()->getContent();
        $this->assertStringContainsString('data-emergency-only', $html);
        $this->assertStringContainsString('Pastor Ndi', $html);
        $this->assertStringContainsString('Ade Kid', $html);
        $this->assertStringNotContainsString('Cho Kid', $html, 'a family with a parent phone is not listed');
    }
}
