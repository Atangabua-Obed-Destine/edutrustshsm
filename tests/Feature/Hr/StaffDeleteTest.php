<?php

namespace Tests\Feature\Hr;

use App\Models\Branch;
use App\Models\Payroll;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Deleting a staff member deletes what cascades off their row: payslips,
 * leave, attendance, documents (paxhitestbed round 4, U3). A record with any
 * history is refused, with Deactivate offered instead; so are one's own
 * account and the only super admin.
 */
class StaffDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->admin = $this->person('head@example.test', 'admin');
        $this->admin->branches()->attach($branch->id, ['is_default' => true]);
    }

    private function person(string $email, string $role): User
    {
        $u = User::create(['first_name' => 'Pat', 'last_name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'password',
            'role' => User::primaryRoleFor([$role]), 'is_active' => true, 'basic_salary' => 90000, 'salary_type' => 1]);
        $u->roles()->sync(Role::where('name', $role)->pluck('id'));

        return $u->fresh();
    }

    public function test_a_librarian_with_a_paid_payslip_is_not_deleted(): void
    {
        $librarian = $this->person('lib@example.test', 'librarian');
        $payslip = Payroll::create(['user_id' => $librarian->id, 'basic_salary' => 90000, 'salary_type' => 1, 'salary_month' => '2026-10', 'gross_salary' => 90000,
            'taxable_salary' => 90000, 'total_earning' => 90000, 'total_allowance' => 0, 'total_deduction' => 0, 'tax' => 0, 'employer_tax' => 0, 'net_salary' => 90000,
            'status' => Payroll::STATUS_PAID]);

        $this->actingAs($this->admin)->delete(route('admin.staff.destroy', $librarian))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'payslips') && str_contains($m, 'Deactivate'));

        $this->assertNotNull($librarian->fresh());
        $this->assertNotNull($payslip->fresh(), 'the paid payslip is still there');
    }

    public function test_nobody_deletes_themselves_or_the_only_super_admin(): void
    {
        $this->actingAs($this->admin)->delete(route('admin.staff.destroy', $this->admin))->assertSessionHas('error');
        $this->assertNotNull($this->admin->fresh());

        $owner = $this->person('owner@example.test', 'super_admin');
        $this->actingAs($this->admin)->delete(route('admin.staff.destroy', $owner))->assertSessionHas('error');
        $this->assertNotNull($owner->fresh(), 'an admin cannot delete the super admin');

        $this->actingAs($owner)->delete(route('admin.staff.destroy', $owner))->assertSessionHas('error');
        $this->assertNotNull($owner->fresh(), 'nor can the only super admin delete themselves');
    }

    public function test_a_record_with_no_history_is_deleted(): void
    {
        $mistake = $this->person('typo@example.test', 'librarian');

        $this->actingAs($this->admin)->delete(route('admin.staff.destroy', $mistake))->assertSessionHas('success');
        $this->assertNull($mistake->fresh());
    }

    /** A teacher with a timetable is not deleted before any mark exists: it cascades away (R5). */
    public function test_a_teacher_with_teaching_assigned_is_not_deleted(): void
    {
        $teacher = $this->person('teach@example.test', 'teacher');
        $year = \App\Models\AcademicSession::create(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $form = \App\Models\Form::create(['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $section = \App\Models\ClassSection::create(['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $subject = \App\Models\Subject::create(['name' => 'Maths', 'code' => 'MTH', 'is_active' => true]);
        \Illuminate\Support\Facades\DB::table('teacher_subject_assignments')->insert(['academic_session_id' => $year->id, 'subject_id' => $subject->id,
            'class_section_id' => $section->id, 'user_id' => $teacher->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->admin)->delete(route('admin.staff.destroy', $teacher))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'subjects to teach'));
        $this->assertNotNull($teacher->fresh());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('teacher_subject_assignments')->count());
    }
}
