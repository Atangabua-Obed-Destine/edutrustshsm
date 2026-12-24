<?php

namespace Tests\Feature\Academic;

use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A second "Form 1 A" ended on the server-error page and lost what was typed:
 * class_sections is unique on (form, section) and the form had no rule for it
 * (paxhitestbed round 4, H2). Every other create/edit screen whose table has a
 * unique index already validates it.
 */
class ClassSectionUniqueTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_second_section_with_the_same_letter_is_refused_in_words(): void
    {
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin);
        $form = Form::create(['branch_id' => $branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $other = Form::create(['branch_id' => $branch->id, 'name' => 'Form 2', 'short_name' => 'F2', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 2, 'is_active' => true]);
        ClassSection::create(['branch_id' => $branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);

        $response = $this->post(route('admin.class-sections.store'), ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1 A again', 'max_students' => 40]);
        $this->assertTrue($response->getStatusCode() < 500);
        $response->assertSessionHasErrors(['section' => 'Form 1 A already exists.']);
        $this->assertSame(1, ClassSection::count());

        // Another form may have its own A; and the same form a B.
        $this->post(route('admin.class-sections.store'), ['form_id' => $other->id, 'section' => 'A', 'name' => 'Form 2A', 'max_students' => 40])->assertSessionHasNoErrors();
        $this->post(route('admin.class-sections.store'), ['form_id' => $form->id, 'section' => 'B', 'name' => 'Form 1B', 'max_students' => 40])->assertSessionHasNoErrors();

        // Renaming B to A is refused; saving A unchanged is not.
        $b = ClassSection::where('form_id', $form->id)->where('section', 'B')->firstOrFail();
        $this->put(route('admin.class-sections.update', $b), ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1B', 'max_students' => 40])->assertSessionHasErrors('section');
        $a = ClassSection::where('form_id', $form->id)->where('section', 'A')->firstOrFail();
        $this->put(route('admin.class-sections.update', $a), ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 45])->assertSessionHasNoErrors();
    }
}
