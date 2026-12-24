<?php

namespace Tests\Feature\Fees;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A fee category given by Quick Assign has no structure, so it used to pass the
 * delete check and take every pupil's fee of that category, and the receipts'
 * allocations to them, with it (cascade). Refused while any fee uses it
 * (paxhitestbed round 4, U4).
 */
class FeeCategoryDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_category_with_pupils_fees_is_not_deleted(): void
    {
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $year = AcademicSession::create(['branch_id' => $branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create(['branch_id' => $branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $form = Form::create(['branch_id' => $branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $section = ClassSection::create(['branch_id' => $branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $guardian = Guardian::create(['branch_id' => $branch->id, 'guardian_name' => 'Pat Parent', 'guardian_phone' => '677000000', 'emergency_contact_name' => 'Pat', 'emergency_contact_phone' => '677000001']);
        $student = Student::create(['branch_id' => $branch->id, 'student_id' => 'TS260001', 'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2026-09-07']);
        $enrolment = StudentEnrollment::create(['branch_id' => $branch->id, 'student_id' => $student->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);

        // Given by Quick Assign: a fee, but no structure.
        $trip = FeeCategory::create(['branch_id' => $branch->id, 'name' => 'Excursion', 'code' => 'EXC', 'is_active' => true, 'is_mandatory' => false]);
        $fee = StudentFee::create(['branch_id' => $branch->id, 'student_enrollment_id' => $enrolment->id, 'fee_category_id' => $trip->id,
            'original_amount' => 15000, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => 15000, 'paid_amount' => 0, 'balance' => 15000, 'status' => 'unpaid']);

        $this->delete(route('admin.fee-categories.destroy', $trip))->assertSessionHas('error', fn ($m) => str_contains($m, '1 student fee'));
        $this->assertNotNull($trip->fresh());
        $this->assertNotNull($fee->fresh(), 'the pupil\'s fee is still there');

        // One nobody was billed may go.
        $unused = FeeCategory::create(['branch_id' => $branch->id, 'name' => 'Typo', 'code' => 'TYP', 'is_active' => true, 'is_mandatory' => false]);
        $this->delete(route('admin.fee-categories.destroy', $unused))->assertSessionHas('success');
        $this->assertNull($unused->fresh());
    }
}
