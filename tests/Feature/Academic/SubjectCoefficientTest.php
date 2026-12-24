<?php

namespace Tests\Feature\Academic;

use App\Models\Branch;
use App\Models\Form;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Coefficients 0, -2 and 99 were typed and Save said saved, while 1 was stored:
 * the page ignored a value outside its own range (1 to 9) without a word, and
 * that range was not the server's (paxhitestbed round 4, H3). The page and the
 * server now share 0.5 to 9.9, a box outside it turns red and blocks Save, and
 * the server refuses it whatever the page does.
 */
class SubjectCoefficientTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_coefficient_out_of_range_is_refused_and_nothing_changes(): void
    {
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin);
        $form = Form::create(['branch_id' => $branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $maths = Subject::create(['branch_id' => $branch->id, 'name' => 'Maths', 'code' => 'MTH', 'is_active' => true]);
        DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $maths->id, 'coefficient' => 4, 'type' => 'core']);

        foreach ([0, -2, 99, 2.55, '', null] as $bad) {
            $this->postJson(route('admin.subject-enrollments.save', $form), ['subjects' => [['subject_id' => $maths->id, 'coefficient' => $bad, 'type' => 'core']]])
                ->assertStatus(422)->assertJsonValidationErrors('subjects.0.coefficient');
        }
        $this->assertEquals(4, (float) DB::table('form_subject')->where('subject_id', $maths->id)->value('coefficient'), 'unchanged');

        $this->postJson(route('admin.subject-enrollments.save', $form), ['subjects' => [['subject_id' => $maths->id, 'coefficient' => 2.5, 'type' => 'core']]])->assertOk();
        $this->assertEquals(2.5, (float) DB::table('form_subject')->where('subject_id', $maths->id)->value('coefficient'));

        // The page uses the server's range and blocks Save on a bad box.
        $html = $this->get(route('admin.subject-enrollments.configure', $form))->assertOk()->getContent();
        $this->assertStringContainsString('min="0.5" max="9.9" step="0.1"', $html);
        $this->assertStringContainsString("find(i => !coefficientIsValid(parseFloat(i.value)))", $html, 'an empty box blocks Save too');
        $this->assertStringContainsString('const COEF_MIN = 0.5, COEF_MAX = 9.9;', $html);
        $this->assertStringContainsString('Not saved: every ticked subject needs a coefficient', $html);
    }
}
