<?php

namespace Tests\Feature\ParentPortal;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What a parent does in the portal is written in the audit trail under the
 * parent's name. The parent's number was written as that of a member of staff:
 * with more families than staff the database refused it and the receipt could
 * not be sent; with fewer, the trail accused whoever had that number.
 */
class ParentInTheAuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private StudentEnrollment $place;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $b = ['branch_id' => $this->branch->id];
        SchoolSetting::create($b + ['school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both']);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $year = AcademicSession::create($b + ['name' => 'This year', 'start_date' => now()->subMonths(3), 'end_date' => now()->addMonths(6), 'status' => 'active', 'is_current' => true]);
        $term = Term::create($b + ['term_number' => 1, 'name' => 'First Term', 'start_date' => now()->subMonths(3), 'end_date' => now()->addMonth(), 'is_current' => true]);
        $form = Form::create($b + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $class = ClassSection::create($b + ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $pupil = Student::create($b + ['student_id' => 'MAIN0001', 'first_name' => 'Bih', 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => now()->subMonths(3)]);
        $this->place = StudentEnrollment::create($b + ['student_id' => $pupil->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $class->id, 'residence_type' => 'day', 'enrollment_date' => now()->subMonths(3), 'status' => 'active']);
    }

    private function parentNumber(int $id): Guardian
    {
        $parent = (new Guardian)->forceFill(['id' => $id, 'branch_id' => $this->branch->id, 'portal_access' => true, 'guardian_name' => 'Mami Grace', 'guardian_phone' => '677000111', 'emergency_contact_name' => 'Mami Grace', 'emergency_contact_phone' => '677000111']);
        $parent->save();
        $parent->students()->attach($this->place->student_id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);

        return $parent;
    }

    private function sendsAReceipt(Guardian $parent)
    {
        return $this->actingAs($parent, 'guardians')->post(route('parent.payments.store'), ['student_id' => $this->place->student_id, 'fee_id' => '', 'amount' => 25000,
            'payment_method' => 'mtn_momo', 'transaction_ref' => 'MP261220.1010.A12345', 'payment_date' => now()->toDateString(), 'receipt' => UploadedFile::fake()->create('r.pdf', 20, 'application/pdf')]);
    }

    public function test_a_parent_whose_number_no_member_of_staff_has_can_send_a_receipt(): void
    {
        $this->sendsAReceipt($this->parentNumber(4321))->assertSessionHasNoErrors()->assertRedirect(route('parent.payments.index'));

        $line = AuditLog::where('model_type', ParentPaymentSubmission::class)->sole();
        $this->assertSame([null, 4321, 'Mami Grace (parent)'], [$line->user_id, (int) $line->guardian_id, $line->who]);
    }

    public function test_the_trail_does_not_name_the_member_of_staff_with_the_same_number(): void
    {
        $this->sendsAReceipt($this->parentNumber($this->admin->id))->assertSessionHasNoErrors();
        $line = AuditLog::where('model_type', ParentPaymentSubmission::class)->sole();
        $this->assertNull($line->user_id);

        $this->app['auth']->shouldUse('web');
        $this->actingAs($this->admin);
        $this->get(route('admin.audit-log.index', ['model' => 'ParentPaymentSubmission']))->assertOk()->assertSee('Mami Grace (parent)');
        $this->get(route('admin.audit-log.show', $line))->assertOk()->assertSee('Mami Grace (parent)');
        $this->assertStringContainsString('Mami Grace (parent)', $this->get(route('admin.audit-log.export', ['model' => 'ParentPaymentSubmission']))->assertOk()->streamedContent());

        // What a member of staff does still carries their own name.
        $this->place->student->update(['last_name' => 'Ngwa']);
        $this->assertSame([$this->admin->id, null, 'Ada Admin'], (fn ($l) => [$l->user_id, $l->guardian_id, $l->who])(AuditLog::where('model_type', Student::class)->latest('id')->first()));
    }


    public function test_two_records_of_one_parent_made_one_keep_the_name_on_the_trail(): void
    {
        $this->sendsAReceipt($twice = $this->parentNumber(4321))->assertSessionHasNoErrors();
        $keeper = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Grace Pupil', 'guardian_phone' => '677000111', 'emergency_contact_name' => 'Grace Pupil', 'emergency_contact_phone' => '677000111']);
        app(\App\Services\GuardianMergeService::class)->merge($keeper, [$twice->id]);

        $line = AuditLog::where('model_type', ParentPaymentSubmission::class)->sole();
        $this->assertSame([null, $keeper->id, 'Grace Pupil (parent)'], [Guardian::find(4321), (int) $line->guardian_id, $line->who]);
    }
}
