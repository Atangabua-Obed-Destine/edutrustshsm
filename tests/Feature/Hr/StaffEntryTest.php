<?php

namespace Tests\Feature\Hr;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the staff form accepted (paxhitestbed round 4, H5): staff born this
 * year, joined in 1826, phone "abc", the same person twice, and a temporary
 * password shown only in a toast that vanished with it.
 */
class StaffEntryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->admin = User::create(['first_name' => 'Head', 'last_name' => 'Admin', 'email' => 'head@example.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);
        $this->admin->roles()->sync(Role::where('name', 'admin')->pluck('id'));
        $this->admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);
    }

    private function teacher(array $over = []): array
    {
        return array_merge(['first_name' => 'Comfort', 'last_name' => 'Fon', 'email' => 'comfort@example.test', 'roles' => ['teacher'],
            'salary_type' => 1, 'basic_salary' => 150000, 'date_of_birth' => '1990-03-04', 'joining_date' => '2020-09-01', 'phone' => '677123456'], $over);
    }

    public function test_unbelievable_dates_and_a_phone_that_is_not_a_number_are_refused(): void
    {
        $this->post(route('admin.staff.store'), $this->teacher(['date_of_birth' => now()->startOfYear()->toDateString()]))->assertSessionHasErrors('date_of_birth');
        $this->post(route('admin.staff.store'), $this->teacher(['date_of_birth' => '1900-01-01']))->assertSessionHasErrors('date_of_birth');
        $this->post(route('admin.staff.store'), $this->teacher(['joining_date' => '1826-09-01']))->assertSessionHasErrors('joining_date');
        $this->post(route('admin.staff.store'), $this->teacher(['joining_date' => '2001-09-01']))->assertSessionHasErrors('joining_date');   // aged 11
        $this->post(route('admin.staff.store'), $this->teacher(['phone' => 'abc']))->assertSessionHasErrors('phone');
        $this->post(route('admin.staff.store'), $this->teacher(['emergency_phone' => 'call me']))->assertSessionHasErrors('emergency_phone');
        $this->assertSame(1, User::count(), 'nobody was added');
    }

    public function test_the_same_person_twice_is_stopped_until_said_otherwise(): void
    {
        $this->post(route('admin.staff.store'), $this->teacher())->assertSessionHasNoErrors();
        $first = User::where('email', 'comfort@example.test')->firstOrFail();

        $this->post(route('admin.staff.store'), $this->teacher(['email' => 'comfort.fon@other.test', 'first_name' => ' comfort', 'phone' => '+237 677 12 34 56', 'date_of_birth' => '1991-01-01']))
            ->assertSessionHas('staff_exists', fn ($s) => $s['staff_id'] === $first->staff_id);
        $this->assertSame(2, User::count());
        $this->get(route('admin.staff.create'))->assertOk()->assertSee('data-staff-exists', false)->assertSee('name="another_person"', false);

        $this->post(route('admin.staff.store'), $this->teacher(['email' => 'comfort.fon@other.test', 'phone' => '699000111', 'another_person' => '1']))
            ->assertSessionMissing('staff_exists')->assertSessionHasNoErrors();
        $this->assertSame(3, User::count(), 'added as said');

        $this->post(route('admin.staff.store'), $this->teacher(['first_name' => 'Ngozi', 'email' => 'n@example.test', 'national_id' => 'ID123']))->assertSessionHasNoErrors();
        $this->post(route('admin.staff.store'), $this->teacher(['first_name' => 'Other', 'last_name' => 'Name', 'email' => 'o@example.test', 'phone' => '655000111', 'national_id' => 'ID123']))
            ->assertSessionHasErrors('national_id');
    }

    public function test_the_temporary_password_stays_on_the_new_staff_page(): void
    {
        $response = $this->post(route('admin.staff.store'), $this->teacher());
        $user = User::where('email', 'comfort@example.test')->firstOrFail();
        $response->assertRedirect(route('admin.staff.show', $user));
        $temporary = session('temporary_password');
        $this->assertNotEmpty($temporary);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($temporary, $user->password));
        $this->assertStringNotContainsString($temporary, (string) session('success'), 'not in a toast');

        $this->get(route('admin.staff.show', $user))->assertOk()
            ->assertSee('data-temporary-password', false)->assertSee($temporary);
    }

    /** Someone who may add staff but not browse them still sees the password after saving (round 4 review). */
    public function test_a_clerk_who_may_only_add_staff_still_sees_the_temporary_password(): void
    {
        $teacherRights = Role::where('name', 'teacher')->first()->permissions()->pluck('permissions.id');
        $clerkRole = Role::create(['name' => 'hr_clerk', 'display_name' => 'HR clerk', 'is_system' => false]);
        $clerkRole->permissions()->sync($teacherRights->merge(\App\Models\Permission::where('name', 'staff.create')->pluck('id'))->unique());
        $this->assertFalse($clerkRole->permissions()->where('name', 'staff.view')->exists());
        $clerk = User::create(['first_name' => 'Hr', 'last_name' => 'Clerk', 'email' => 'clerk@example.test', 'password' => 'password', 'role' => 'accountant', 'is_active' => true]);   // HR opens to accountants
        $clerk->roles()->sync([$clerkRole->id]);
        $this->assertFalse($clerk->fresh()->hasPermission('staff.view'), 'the clerk may add staff but not browse them');
        $clerk->branches()->attach(Branch::first()->id, ['is_default' => true]);

        $this->actingAs($clerk)->post(route('admin.staff.store'), $this->teacher())->assertSessionHasNoErrors();
        $user = User::where('email', 'comfort@example.test')->firstOrFail();
        $this->actingAs($clerk)->get(route('admin.staff.show', $user))->assertOk()->assertSee('data-temporary-password', false);
    }
}
