<?php

namespace Tests\Feature\ParentPortal;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use App\Support\StaffAsParent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Staff see the parent portal as one parent sees it, as paxhitestbed's "Login
 * as student": a banner, a way back, the audit trail told both ways. It only
 * reads, and the parent's own account is left as it was.
 */
class StaffAsParentTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private Guardian $parent;

    private StudentEnrollment $place;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $b = ['branch_id' => $this->branch->id];
        SchoolSetting::create($b + ['school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'secondary']);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $year = AcademicSession::create($b + ['name' => 'This year', 'start_date' => now()->subMonths(3), 'end_date' => now()->addMonths(6), 'status' => 'active', 'is_current' => true]);
        $term = Term::create($b + ['term_number' => 1, 'name' => 'First Term', 'start_date' => now()->subMonths(3), 'end_date' => now()->addMonth(), 'is_current' => true]);
        $form = Form::create($b + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $class = ClassSection::create($b + ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $pupil = Student::create($b + ['student_id' => 'MAIN0001', 'first_name' => 'Bih', 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => now()->subMonths(3)]);
        $this->place = StudentEnrollment::create($b + ['student_id' => $pupil->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $class->id, 'residence_type' => 'day', 'enrollment_date' => now()->subMonths(3), 'status' => 'active']);
        $this->parent = (new Guardian)->forceFill($b + ['portal_access' => true, 'guardian_name' => 'Mami Grace', 'guardian_phone' => '677000111', 'emergency_contact_name' => 'Mami Grace', 'emergency_contact_phone' => '677000111', 'password' => 'secret-of-hers', 'must_change_password' => true]);
        $this->parent->save();
        $this->parent->students()->attach($pupil->id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);
    }

    public function test_staff_see_the_portal_as_the_parent_and_come_back(): void
    {
        $this->actingAs($this->admin)->get(route('admin.parent-portal.show', $this->parent))->assertOk()->assertSee('See the portal as this parent');

        $this->post(route('admin.parent-portal.impersonate', $this->parent))->assertRedirect(route('parent.dashboard'));
        $this->assertSame($this->parent->id, Auth::guard('guardians')->id());
        $this->assertTrue(Auth::guard('web')->check(), 'the staff member stays signed in');

        // Not sent to choose a password: that is the parent's to do.
        $this->get(route('parent.dashboard'))->assertOk()->assertSee('data-staff-as-parent', false)->assertSee('You are seeing the portal as Mami Grace sees it')->assertSee('Bih');
        $this->get(route('parent.fees.index', $this->place->student_id))->assertOk();

        $this->get(route('parent.leave-impersonation'))->assertRedirect(route('admin.parent-portal.show', $this->parent));
        $this->assertFalse(Auth::guard('guardians')->check());
        $this->assertFalse(session()->has(StaffAsParent::KEY));
        // In a test the app lives on between requests and the portal's auth:guardians left its guard as the default.
        Auth::shouldUse('web');
        $this->get(route('admin.parent-portal.show', $this->parent))->assertOk();

        $this->assertSame(['impersonated', 'impersonation_ended'], AuditLog::where('model_type', Guardian::class)->where('model_id', $this->parent->id)->where('action', '!=', 'created')->orderBy('id')->pluck('action')->all(), 'and no sign-in of the parent');
        $this->assertSame([$this->admin->id], AuditLog::where('model_type', Guardian::class)->whereIn('action', ['impersonated', 'impersonation_ended'])->pluck('user_id')->unique()->values()->all());
        $parent = $this->parent->fresh();
        $this->assertNull($parent->last_login_at);
        $this->assertTrue((bool) $parent->must_change_password);
    }

    public function test_nothing_is_sent_or_changed_in_the_parents_name(): void
    {
        $this->actingAs($this->admin)->post(route('admin.parent-portal.impersonate', $this->parent));

        $this->from(route('parent.payments.create'))->post(route('parent.payments.store'), ['student_id' => $this->place->student_id, 'amount' => 25000, 'payment_method' => 'mtn_momo',
            'transaction_ref' => 'MP261220.1010.A12345', 'payment_date' => now()->toDateString(), 'receipt' => UploadedFile::fake()->create('r.pdf', 20, 'application/pdf')])
            ->assertRedirect(route('parent.payments.create'))->assertSessionHas('error');
        $this->put(route('parent.password.update'), ['current_password' => 'x', 'password' => 'Another-1234', 'password_confirmation' => 'Another-1234'])->assertSessionHas('error');
        $this->postJson(route('parent.whatsapp'), ['consent' => 1])->assertForbidden();
        $this->assertSame(0, ParentPaymentSubmission::count());

        // Signing out of the portal is leaving it: the staff member is not signed out.
        $this->post(route('parent.logout'))->assertRedirect(route('parent.leave-impersonation'));
        $this->get(route('parent.leave-impersonation'));
        $this->assertTrue(Auth::guard('web')->check());
    }

    public function test_only_staff_given_the_right_and_still_signed_in(): void
    {
        $role = Role::create(['name' => 'admin', 'display_name' => 'Admin']);
        $role->permissions()->sync([Permission::firstOrCreate(['name' => 'parent-portal.view'], ['display_name' => 'View', 'group_name' => 'Parent Portal'])->id]);
        $clerk = User::create(['first_name' => 'Pat', 'last_name' => 'Clerk', 'email' => 'pat@example.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);
        $clerk->branches()->attach($this->branch->id, ['is_default' => true]);
        $clerk->roles()->sync([$role->id]);

        $this->actingAs($clerk)->get(route('admin.parent-portal.show', $this->parent))->assertOk()->assertDontSee('See the portal as this parent');
        $this->post(route('admin.parent-portal.impersonate', $this->parent))->assertForbidden();
        $this->assertFalse(Auth::guard('guardians')->check());

        // The right taken away while looking: out at the next page.
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'parent-portal.impersonate'], ['display_name' => 'See', 'group_name' => 'Parent Portal'])->id);
        $this->actingAs($clerk->fresh())->post(route('admin.parent-portal.impersonate', $this->parent))->assertRedirect(route('parent.dashboard'));
        $role->permissions()->detach();
        $this->actingAs($clerk->fresh())->get(route('parent.dashboard'))->assertRedirect(route('parent.login'));
        $this->assertFalse(Auth::guard('guardians')->check());
    }

    public function test_a_parent_who_cannot_sign_in_yet_can_still_be_looked_at(): void
    {
        $this->parent->forceFill(['portal_access' => false])->save();
        $this->actingAs($this->admin)->post(route('admin.parent-portal.impersonate', $this->parent));
        $this->get(route('parent.dashboard'))->assertOk()->assertSee('data-staff-as-parent', false);
    }
}
