<?php

namespace Tests\Feature\Auth;

use App\Models\Announcement;
use App\Models\AnnouncementCategory;
use App\Models\Applicant;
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
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Getting in and staying within one's rights (round 4, P2, P5, P6, P10, P12):
 * one's own password on every portal, a given one that opens one page, the
 * roles a school makes itself, the traces left in the audit log, and
 * publishing only by those who may.
 */
class AccessTest extends TestCase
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

    /** A role the school makes on the Roles screen. */
    private function schoolsOwnRole(string $title, array $rights): Role
    {
        $this->actingAs($this->owner)->post(route('admin.roles.store'), ['display_name' => $title,
            'permissions' => Permission::whereIn('name', $rights)->pluck('id')->all()])->assertSessionHas('success');
        $role = Role::where('display_name', $title)->firstOrFail();
        $this->assertCount(count($rights), $role->permissions);

        return $role;
    }

    private function signIn(string $email, string $password)
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->post('/login', ['email' => $email, 'password' => $password]);
    }

    private function mama(array $more = []): Guardian
    {
        $g = new Guardian(['emergency_contact_name' => 'Mama Ngo', 'emergency_contact_relationship' => 'Mother', 'emergency_contact_phone' => '677000111', 'guardian_name' => 'Mama Ngo', 'guardian_phone' => '677000111', 'guardian_email' => 'mama@example.test']);
        $g->forceFill($more + ['branch_id' => $this->branch->id, 'login_email' => 'mama@example.test', 'password' => 'first-password', 'portal_access' => true])->save();

        return $g;
    }

    // ── P2: one's own password ─────────────────────────────────────────────

    public function test_staff_change_their_own_password(): void
    {
        $clerk = $this->person('clerk', ['receptionist'], 'receptionist');
        $this->signIn('clerk@example.test', 'first-password')->assertRedirect(route('admin.dashboard'));
        $this->get(route('admin.dashboard'))->assertOk()->assertSee(route('account.show'), false);
        $this->get(route('account.show'))->assertOk()->assertSee('Receptionist')->assertSee('clerk@example.test');

        $new = ['password' => 'my-own-secret', 'password_confirmation' => 'my-own-secret'];
        $this->put(route('account.password'), ['current_password' => 'wrong'] + $new)->assertSessionHasErrors('current_password');
        $this->put(route('account.password'), ['current_password' => 'first-password', 'password' => 'my-own-secret', 'password_confirmation' => 'another'])->assertSessionHasErrors('password');
        $this->put(route('account.password'), ['current_password' => 'first-password', 'password' => 'first-password', 'password_confirmation' => 'first-password'])->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('first-password', $clerk->fresh()->password));

        $this->put(route('account.password'), ['current_password' => 'first-password'] + $new)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue(Hash::check('my-own-secret', $clerk->fresh()->password));
        $this->get(route('admin.dashboard'))->assertOk();   // this window goes on
        $this->signIn('clerk@example.test', 'first-password')->assertSessionHasErrors('email');
        $this->signIn('clerk@example.test', 'my-own-secret')->assertRedirect(route('admin.dashboard'));
    }

    public function test_a_password_given_by_the_office_opens_one_page_until_it_is_replaced(): void
    {
        $clerk = $this->person('clerk', ['receptionist'], 'receptionist');
        $this->actingAs($this->owner)->put(route('admin.users.update', $clerk), ['first_name' => 'Pat', 'last_name' => 'Clerk', 'email' => $clerk->email,
            'roles' => $clerk->roles()->pluck('roles.id')->all(), 'password' => 'given-by-office', 'password_confirmation' => 'given-by-office'])->assertSessionHasNoErrors();

        $this->signIn('clerk@example.test', 'given-by-office');
        $this->get(route('admin.students.index'))->assertRedirect(route('account.show'));
        $this->getJson(route('admin.palette.pupils', ['q' => 'a']))->assertForbidden();
        $this->getJson(route('admin.keep-alive'))->assertOk();
        $this->get(route('account.show'))->assertOk()->assertSee('data-must-change', false);
        $this->put(route('account.password'), ['current_password' => 'given-by-office', 'password' => 'my-own-secret', 'password_confirmation' => 'my-own-secret'])
            ->assertRedirect(route('admin.dashboard'));
        $this->get(route('admin.students.index'))->assertOk();
        $this->assertFalse((bool) $clerk->fresh()->must_change_password);

        // A new member of staff begins the same way, on both screens that make one.
        $this->actingAs($this->owner)->post(route('admin.staff.store'), ['first_name' => 'Comfort', 'last_name' => 'Fon', 'email' => 'comfort@example.test',
            'roles' => ['teacher'], 'salary_type' => 1, 'basic_salary' => 150000])->assertSessionHasNoErrors();
        $this->post(route('admin.users.store'), ['first_name' => 'New', 'last_name' => 'Clerk', 'email' => 'new@example.test',
            'roles' => Role::where('name', 'receptionist')->pluck('id')->all(), 'password' => 'given-by-office', 'password_confirmation' => 'given-by-office'])->assertSessionHasNoErrors();
        $this->assertSame([true, true], User::whereIn('email', ['comfort@example.test', 'new@example.test'])->get()->map(fn ($u) => (bool) $u->must_change_password)->all());

        // Typing one's own on the same screen is choosing it.
        $this->put(route('admin.users.update', $this->owner), ['first_name' => 'Pat', 'last_name' => 'Owner', 'email' => $this->owner->email,
            'roles' => $this->owner->roles()->pluck('roles.id')->all(), 'password' => 'my-own-secret', 'password_confirmation' => 'my-own-secret'])->assertSessionHasNoErrors();
        $this->assertFalse((bool) $this->owner->fresh()->must_change_password);
        $this->actingAs($this->owner->fresh())->get(route('admin.dashboard'))->assertOk();   // and this window goes on
    }

    public function test_a_changed_password_ends_the_sessions_opened_with_the_old_one(): void
    {
        $clerk = $this->person('clerk', ['receptionist'], 'receptionist');
        $this->signIn('clerk@example.test', 'first-password');
        $this->get(route('admin.students.index'))->assertOk();

        // From another computer.
        $clerk->fresh()->forceFill(['password' => 'another-secret'])->save();
        $this->app['auth']->forgetGuards();
        $this->get(route('admin.students.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_parents_and_applicants_change_theirs_and_a_given_one_is_replaced(): void
    {
        $parent = $this->mama();
        $this->actingAs($this->owner)->post(route('admin.parent-portal.set-password', $parent), ['login_email' => 'mama@example.test',
            'password' => 'given-by-office', 'password_confirmation' => 'given-by-office'])->assertSessionHas('success');
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->post(route('parent.login.submit'), ['email' => 'mama@example.test', 'password' => 'given-by-office'])->assertRedirect(route('parent.dashboard'));
        $this->get(route('parent.dashboard'))->assertRedirect(route('parent.password'));
        $this->get(route('parent.password'))->assertOk()->assertSee('data-must-change', false);
        $this->put(route('parent.password.update'), ['current_password' => 'given-by-office', 'password' => 'mamas-secret', 'password_confirmation' => 'mamas-secret'])
            ->assertRedirect(route('parent.dashboard'));
        $this->get(route('parent.dashboard'))->assertOk()->assertSee(route('parent.password'), false);

        // One who chooses it from the invitation is not asked again.
        $parent->fresh()->forceFill(['must_change_password' => true, 'invite_token' => 'tok', 'invite_expires_at' => now()->addDay()])->save();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->post(route('parent.claim.submit'), ['token' => 'tok', 'email' => 'mama@example.test', 'password' => 'chosen-by-mama', 'password_confirmation' => 'chosen-by-mama'])
            ->assertRedirect(route('parent.dashboard'));
        $this->get(route('parent.dashboard'))->assertOk();

        $applicant = Applicant::create(['first_name' => 'Ola', 'last_name' => 'Tabe', 'email' => 'ola@example.test', 'phone' => '677000222', 'password' => 'first-password']);
        $this->actingAs($applicant, 'applicant')->get(route('apply.password'))->assertOk();
        $this->put(route('apply.password.update'), ['current_password' => 'first-password', 'password' => 'olas-secret', 'password_confirmation' => 'olas-secret'])
            ->assertSessionHas('success');
        $this->assertTrue(Hash::check('olas-secret', $applicant->fresh()->password));
    }

    public function test_a_locked_out_super_admin_gets_back_in_from_the_server(): void
    {
        $this->owner->update(['is_active' => false]);
        $this->artisan('edutrust:reset-admin')->expectsOutputToContain('owner@example.test')->assertSuccessful();
        $owner = $this->owner->fresh();
        $this->assertTrue($owner->is_active);
        $this->assertTrue((bool) $owner->must_change_password);
        $this->assertFalse(Hash::check('first-password', $owner->password));
        $this->assertSame(1, AuditLog::where('action', 'password_reset_on_server')->count());

        // Not a way to open somebody else's account, nor to make a second super admin.
        $clerk = $this->person('clerk', ['receptionist'], 'receptionist');
        $this->artisan('edutrust:reset-admin', ['email' => $clerk->email])->assertFailed();
        $this->artisan('edutrust:reset-admin', ['email' => $clerk->email, '--make-super-admin' => true])->assertFailed();
        $this->assertTrue(Hash::check('first-password', $clerk->fresh()->password));
        $this->assertFalse($clerk->fresh()->isSuperAdmin());
    }

    // ── P6: roles the school makes itself ──────────────────────────────────

    public function test_a_role_the_school_made_opens_what_was_ticked_for_it_and_nothing_else(): void
    {
        $role = $this->schoolsOwnRole('Fee Clerk', ['fee-collection.view', 'fee-report.view']);
        $clerk = $this->person('cashier', [$role->name]);

        $this->signIn('cashier@example.test', 'first-password')->assertRedirect(route('admin.collect-fees.index'));
        $this->get(route('admin.collect-fees.index'))->assertOk();
        $this->get(route('admin.fee-reports.index'))->assertOk();
        $this->post(route('admin.level-context.switch'), ['school_level' => 'secondary'])->assertRedirect();
        foreach (['admin.students.index', 'admin.daybook.index', 'admin.marks.index', 'admin.staff.index', 'admin.roles.index', 'admin.branches.index'] as $shut) {
            $this->get(route($shut))->assertForbidden();
        }
        // The app icon leads to the dashboard: here, to the first screen instead.
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.collect-fees.index'));
        $this->get(route('account.show'))->assertSee('Fee Clerk')->assertDontSee('Support staff');

        // The menu offers what opens, and only that.
        $page = $this->get(route('admin.collect-fees.index'))->assertSee(route('admin.fee-reports.defaulters'), false)->getContent();
        preg_match_all('#<a href="(http://localhost/admin/[^"\#?]+)#', $page, $links);
        foreach (array_unique($links[1]) as $link) {
            $this->get($link)->assertOk();
        }

        // With the dashboard ticked, it is where they begin.
        $role->permissions()->attach(Permission::where('name', 'dashboard.view')->value('id'));
        $this->signIn('cashier@example.test', 'first-password')->assertRedirect(route('admin.dashboard'));
        $this->get(route('admin.dashboard'))->assertOk();

        // Even with every right, the screens kept for the super admin stay so.
        $role->permissions()->sync(Permission::pluck('id'));
        $this->actingAs($clerk->fresh())->get(route('admin.branches.index'))->assertForbidden();
    }

    public function test_a_role_without_screens_lands_on_its_own_account(): void
    {
        $this->person('books', ['librarian']);
        $this->signIn('books@example.test', 'first-password')->assertRedirect(route('account.show'));
        $this->get(route('account.show'))->assertOk()->assertSee('Librarian')->assertSee('No screen is open to your role yet');
        $this->get('/')->assertRedirect(route('account.show'));

        // Ticked for the librarian on the Roles screen, it opens.
        Role::where('name', 'librarian')->first()->permissions()->sync(Permission::where('name', 'announcement.view')->pluck('id'));
        $this->signIn('books@example.test', 'first-password')->assertRedirect(route('admin.announcements.index'));
        $this->get(route('admin.announcements.index'))->assertOk();
    }

    public function test_the_shipped_roles_stay_within_their_own_parts(): void
    {
        // A teacher given a money right keeps out of the money screens; the
        // school makes a role for that and gives it to them as well.
        $teacher = $this->person('teacher', ['teacher'], 'teacher');
        Role::where('name', 'teacher')->first()->permissions()->attach(Permission::where('name', 'daybook.view')->value('id'));
        $this->actingAs($teacher->fresh())->get(route('admin.daybook.index'))->assertForbidden();

        $role = $this->schoolsOwnRole('Daybook Keeper', ['daybook.view']);
        $teacher->roles()->attach($role->id);
        $this->actingAs($teacher->fresh())->get(route('admin.daybook.index'))->assertOk();
        $this->assertSame('admin.dashboard', $teacher->fresh()->homeRoute());
    }

    public function test_the_accountant_begins_on_the_dashboard(): void
    {
        $this->person('bursar', ['accountant'], 'accountant');
        $this->signIn('bursar@example.test', 'first-password')->assertRedirect(route('admin.dashboard'));
        $this->get(route('admin.dashboard'))->assertOk();
    }

    /** Every first screen opens for a role that holds only the right it asks for. */
    public function test_every_first_screen_opens_with_its_own_right_alone(): void
    {
        $clerk = $this->person('one', []);
        $role = Role::create(['name' => 'just_one', 'display_name' => 'Just One', 'is_system' => false]);
        $clerk->roles()->sync([$role->id]);
        foreach ((new \ReflectionClassConstant(User::class, 'HOME_SCREENS'))->getValue() as $screen) {
            $asked = collect(\Illuminate\Support\Facades\Route::getRoutes()->getByName($screen)->gatherMiddleware())
                ->first(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'));
            $right = strtok(substr($asked, 11), '|');
            $role->permissions()->sync(Permission::where('name', $right)->pluck('id'));
            $this->assertSame($screen, $clerk->fresh()->homeRoute(), "{$right} opens {$screen}");
            $this->app['auth']->forgetGuards();
            $this->assertSame(200, $this->actingAs($clerk->fresh())->get(route($screen))->status(), $screen);
        }
    }


    /** Second review: long enough is not enough. */
    public function test_a_password_anybody_would_guess_is_refused(): void
    {
        $clerk = $this->person('ngwa', ['receptionist']);
        $clerk->update(['phone' => '677 12 34 56']);
        $this->actingAs($clerk);
        foreach (['12345678', 'password', 'Motdepasse', 'azertyuiop', 'aaaaaaaa', 'ngwa@example.test', '677123456', 'TestSchool', 'test-school'] as $weak) {
            $this->put(route('account.password'), ['current_password' => 'first-password', 'password' => $weak, 'password_confirmation' => $weak])->assertSessionHasErrors('password');
        }
        $this->put(route('account.password'), ['current_password' => 'first-password', 'password' => 'mangoes at noon', 'password_confirmation' => 'mangoes at noon'])->assertSessionHasNoErrors();
    }

    public function test_a_role_of_the_school_changes_branch_like_everybody_else(): void
    {
        $other = Branch::create(['code' => 'TWO', 'name' => 'Second campus', 'is_active' => true]);
        $role = $this->schoolsOwnRole('Secretary', ['student.view']);
        $clerk = $this->person('clerk', []);
        $clerk->roles()->sync([$role->id]);
        $clerk->branches()->attach($other->id);

        $this->actingAs($clerk->fresh())->get(route('admin.students.index'))->assertOk()->assertSee(route('admin.branch-context.switch'));
        $this->post(route('admin.branch-context.switch'), ['branch' => (string) $other->id])->assertRedirect();
    }
}
