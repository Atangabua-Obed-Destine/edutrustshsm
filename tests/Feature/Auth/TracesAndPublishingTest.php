<?php

namespace Tests\Feature\Auth;

use App\Models\Announcement;
use App\Models\AnnouncementCategory;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\GradeScale;
use App\Models\Guardian;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the audit log keeps of the most sensitive changes (round 4, P5),
 * publishing only by those who may (P10), and the staff form that ticked
 * "Teacher" by itself (P12).
 */
class TracesAndPublishingTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both']);
        $this->owner = $this->person('owner', ['super_admin'], 'super_admin');
    }

    private function person(string $name, array $roles, string $written = 'staff'): User
    {
        $u = User::create(['first_name' => 'Pat', 'last_name' => ucfirst($name), 'email' => $name.'@example.test', 'password' => 'first-password',
            'role' => User::primaryRoleFor([$written]), 'is_active' => true, 'basic_salary' => 100000, 'salary_type' => 1]);
        $u->roles()->sync(Role::whereIn('name', $roles)->pluck('id'));
        $u->branches()->attach($this->branch->id, ['is_default' => true]);

        return $u->fresh();
    }

    private function ids(array $rights): array
    {
        return Permission::whereIn('name', $rights)->pluck('id')->all();
    }

    private function signIn(string $email, string $password)
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->post('/login', ['email' => $email, 'password' => $password]);
    }

    public function test_passwords_roles_and_rights_leave_a_trace(): void
    {
        $clerk = $this->person('clerk', ['receptionist'], 'receptionist');
        $accountant = Role::where('name', 'accountant')->first();
        $this->actingAs($this->owner)->put(route('admin.users.update', $clerk), ['first_name' => 'Pat', 'last_name' => 'Clerk', 'email' => $clerk->email,
            'roles' => [$accountant->id], 'password' => 'given-by-office', 'password_confirmation' => 'given-by-office']);

        $reset = AuditLog::where('action', 'password_reset')->sole();
        $this->assertSame([$this->owner->id, $clerk->id], [$reset->user_id, $reset->model_id]);
        $this->assertStringNotContainsString('given-by-office', AuditLog::all()->toJson());
        $roles = AuditLog::where('action', 'roles_changed')->sole();
        $this->assertSame(['Receptionist', 'Accountant'], [$roles->old_values['roles'], $roles->new_values['roles']]);

        $this->post(route('admin.roles.store'), ['display_name' => 'Fee Clerk', 'permissions' => $this->ids(['fee-collection.view'])]);
        $own = Role::where('display_name', 'Fee Clerk')->sole();
        $this->put(route('admin.roles.update', $own), ['display_name' => 'Fee Clerk', 'permissions' => $this->ids(['fee-report.view'])]);
        $change = AuditLog::where('action', 'role_rights_changed')->latest('id')->first();
        $this->assertSame(['fee-report.view', 'fee-collection.view'], [$change->new_values['rights_added'], $change->new_values['rights_removed']]);

        $this->get(route('admin.audit-log.index'))->assertOk();
        $this->get(route('admin.audit-log.show', $change))->assertOk()->assertSee('fee-report.view');
    }

    public function test_school_settings_and_the_grade_scale_leave_a_trace(): void
    {
        $this->actingAs($this->owner);
        SchoolSetting::first()->update(['pass_mark' => 12]);
        $this->assertEquals(12, AuditLog::where('model_type', SchoolSetting::class)->where('action', 'updated')->sole()->new_values['pass_mark']);

        Setting::put('late_fine', 5);
        Setting::put('late_fine', 10);
        Setting::put('late_fine', 10);   // nothing changed
        $change = AuditLog::where('model_type', Setting::class)->where('action', 'updated')->sole();
        $this->assertEquals(['setting' => 'late_fine', 'value' => '10'], $change->new_values);
        $this->assertSame('5', $change->old_values['value']);

        Setting::put('sms_key', 'top-secret-key', encrypted: true);
        $this->assertSame('••••', AuditLog::where('model_type', Setting::class)->latest('id')->first()->new_values['value']);

        $grade = GradeScale::first() ?? GradeScale::create(['grade' => 'A', 'min_mark' => 16, 'max_mark' => 20, 'description' => 'Excellent', 'display_order' => 1]);
        $grade->update(['min_mark' => 15]);
        $this->assertTrue(AuditLog::where('model_type', GradeScale::class)->where('action', 'updated')->exists());
    }

    public function test_sign_ins_and_failed_ones_are_recorded_on_every_portal(): void
    {
        $clerk = $this->person('clerk', ['receptionist'], 'receptionist');
        $this->signIn('clerk@example.test', 'typed-wrongly');
        $this->signIn('nobody@example.test', 'typed-wrongly');
        $this->signIn('clerk@example.test', 'first-password');
        $this->post('/logout');

        $failed = AuditLog::where('action', 'sign_in_failed')->orderBy('id')->get();
        $this->assertSame([$clerk->id, null], $failed->pluck('model_id')->all());
        $this->assertSame('nobody@example.test', $failed[1]->new_values['email']);
        $in = AuditLog::where('action', 'signed_in')->sole();
        $this->assertSame([$clerk->id, 'Pat Clerk', 'staff'], [$in->model_id, $in->new_values['account'], $in->new_values['portal']]);
        $this->assertSame(1, AuditLog::where('action', 'signed_out')->count());
        $this->assertStringNotContainsString('typed-wrongly', AuditLog::all()->toJson());

        // Refused though the password is right: not a sign-in.
        $clerk->update(['is_active' => false]);
        $this->signIn('clerk@example.test', 'first-password')->assertSessionHasErrors('email');
        $this->assertStringContainsString('deactivated', session('errors')->first('email'));
        $this->assertGuest();
        $this->assertSame(1, AuditLog::where('action', 'signed_in')->count());

        $mama = new Guardian(['emergency_contact_name' => 'Mama Ngo', 'emergency_contact_relationship' => 'Mother', 'emergency_contact_phone' => '677000111', 'guardian_name' => 'Mama Ngo', 'guardian_phone' => '677000111']);
        $mama->forceFill(['branch_id' => $this->branch->id, 'login_email' => 'mama@example.test', 'password' => 'first-password', 'portal_access' => true])->save();
        $this->flushSession();
        $this->post(route('parent.login.submit'), ['email' => 'mama@example.test', 'password' => 'first-password']);
        $this->assertSame('parents', AuditLog::where('action', 'signed_in')->latest('id')->first()->new_values['portal']);
    }

    public function test_a_notice_is_published_only_by_those_who_may(): void
    {
        $role = Role::create(['name' => 'notice_writer', 'display_name' => 'Notice Writer', 'is_system' => false]);
        $role->permissions()->sync($this->ids(['announcement.view', 'announcement.create', 'announcement.edit', 'event.view', 'event.create', 'pta.view', 'pta.create']));
        // On the front desk as well, whose part of the school the notices are in.
        $writer = $this->person('writer', ['notice_writer', 'receptionist'], 'receptionist');
        $pta = AnnouncementCategory::pta() ?? AnnouncementCategory::create(['name' => 'PTA', 'slug' => AnnouncementCategory::PTA, 'is_active' => true]);
        $category = AnnouncementCategory::create(['name' => 'General', 'slug' => 'general-x', 'is_active' => true]);
        $notice = ['title' => 'Closing day', 'body' => 'School closes on Friday.', 'scope' => 'all', 'audience' => Announcement::AUDIENCE_GUARDIANS, 'category_id' => $category->id, 'publish' => '1'];

        $this->actingAs($writer)->post(route('admin.announcements.store'), $notice)->assertSessionHasNoErrors();
        $draft = Announcement::sole();
        $this->assertNull($draft->published_at);
        $this->assertStringContainsString('draft', session('success'));
        $this->get(route('admin.announcements.create'))->assertOk()->assertDontSee('name="publish"', false)->assertSee('data-draft-only', false)->assertSee('Save draft')->assertDontSee('Post Notice');

        $this->actingAs($this->owner)->post(route('admin.announcements.toggle', $draft));
        $this->assertNotNull($draft->fresh()->published_at);
        // On the board, its words are changed only by those who may publish.
        $this->actingAs($writer->fresh())->put(route('admin.announcements.update', $draft), ['body' => 'School is closed for good.'] + $notice)->assertSessionHas('error');
        $this->assertSame('School closes on Friday.', $draft->fresh()->body);

        $this->post(route('admin.events.store'), ['title' => 'Sports day', 'starts_on' => now()->addWeek()->toDateString(), 'ends_on' => now()->addWeek()->toDateString(),
            'scope' => 'all', 'audience' => 'guardians', 'publish' => '1'])->assertSessionHasNoErrors();
        $this->assertNull(\App\Models\Event::sole()->published_at);
        $this->post(route('admin.pta.announcements.store'), ['title' => 'PTA', 'body' => 'Meeting', 'scope' => 'all', 'publish' => '1'])->assertSessionHasNoErrors();
        $this->assertNull(Announcement::where('category_id', $pta->id)->sole()->published_at);

        // The PTA screen's own rights reach the PTA's notices only.
        $role->permissions()->syncWithoutDetaching($this->ids(['pta.edit', 'pta.delete']));
        $this->actingAs($writer->fresh())->post(route('admin.pta.announcements.toggle', $draft))->assertNotFound();
        $this->assertNotNull($draft->fresh()->published_at);
    }

    public function test_a_new_member_of_staff_has_no_role_until_one_is_ticked(): void
    {
        $page = $this->actingAs($this->owner)->get(route('admin.staff.create'))->assertOk()->getContent();
        $this->assertSame(0, preg_match('/name="roles\[\]"[^>]*\schecked/', $page), 'nothing is ticked beforehand');

        $this->post(route('admin.staff.store'), ['first_name' => 'Comfort', 'last_name' => 'Fon', 'email' => 'comfort@example.test', 'salary_type' => 1, 'basic_salary' => 150000])
            ->assertSessionHasErrors(['roles' => 'Tick what this person does at the school.']);
    }
}
