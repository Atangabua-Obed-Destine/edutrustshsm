<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The stepped forms (pupil registration, the online application) check each
 * step's required boxes on Next, and on submit open the step holding a missed
 * box: a box on a hidden step cannot be shown by the browser, so Register did
 * nothing at all, with no message (paxhitestbed round 4, H1).
 *
 * The behaviour runs in the browser; this pins that the guard is on both
 * pages and wired to their forms.
 */
class StepFormsTest extends TestCase
{
    use RefreshDatabase;

    public function test_pupil_registration_checks_each_step_and_opens_the_step_with_a_missed_box(): void
    {
        $this->actingAs(\App\Models\User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'role' => 'super_admin', 'is_active' => true]));

        \App\Models\AcademicSession::create(['branch_id' => \App\Models\Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true])->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);

        $html = $this->get(route('admin.students.create'))->assertOk()->getContent();

        $this->assertStringContainsString('function nextTab() { if (currentTab < totalTabs && stepIsValid(currentTab))', $html);
        $this->assertStringContainsString("document.getElementById('registrationForm')", $html);
        $this->assertMatchesRegularExpression("/form\\.addEventListener\\('invalid'[\\s\\S]*closest\\('\\.tab-panel'\\)[\\s\\S]*goToTab/", $html);
    }

    public function test_the_online_application_does_the_same(): void
    {
        // Behind the applicant's own login: read from the template.
        $html = file_get_contents(resource_path('views/apply/create.blade.php'));

        $this->assertStringContainsString('if (dir > 0 && !stepIsValid(currentStep)) return;', $html);
        $this->assertStringContainsString("document.getElementById('applicationForm').addEventListener('invalid'", $html);
        $this->assertMatchesRegularExpression("/closest\\('\\.step-panel'\\)[\\s\\S]*goToStep/", $html);
    }
}
