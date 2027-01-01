<?php

namespace Tests\Feature\Authorization;

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the school ticks for a role of its own can be found: one right at a
 * time, the person begins on a screen it opens and the menu has a link to it.
 * Each group of the menu used to name the rights that show it, and forty of
 * them were not named (second review of round 4).
 */
class MenuReachesEveryScreenTest extends TestCase
{
    use RefreshDatabase;

    /** Rights that belong to a screen of another right, or to the super admin alone. */
    private const NO_SCREEN = ['branch.view', 'department.view', 'budget-allocation.view',
        // Outside GCE candidates have a screen only at an approved centre (GceCentre).
        'gce-external.view'];

    private User $clerk;
    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both']);
        $this->clerk = User::create(['first_name' => 'Sec', 'last_name' => 'Retary', 'email' => 'sec@example.test', 'password' => 'password', 'role' => 'staff', 'is_active' => true]);
        $this->clerk->branches()->attach($branch->id, ['is_default' => true]);
        $this->role = Role::create(['name' => 'one', 'display_name' => 'One', 'is_system' => false]);
        $this->clerk->roles()->sync([$this->role->id]);
    }

    /** @return array{0: int, 1: string, 2: array<int, string>} status, home, links of the menu */
    private function menuWith(array $rights): array
    {
        $this->role->permissions()->sync(Permission::whereIn('name', $rights)->pluck('id'));
        $this->app['auth']->forgetGuards();
        $home = $this->clerk->fresh()->homeRoute();
        $page = $this->actingAs($this->clerk->fresh())->get(route($home));
        $html = (string) $page->getContent();
        $menu = substr($html, (int) strpos($html, '<nav'), (int) strpos($html, '</aside>') - (int) strpos($html, '<nav'));
        preg_match_all('~class="sidebar-submenu[^"]*">(.*?)</div>~s', $menu, $groups);
        foreach ($groups[1] as $group) {
            $this->assertStringContainsString('<a ', $group, implode(', ', $rights).': an empty group in the menu');
        }
        preg_match_all('~<a[^>]*href="([^"?]+)~', $menu, $links);

        return [$page->getStatusCode(), $home, array_values(array_unique($links[1]))];
    }

    public function test_every_right_to_see_leads_to_its_screen(): void
    {
        $lost = [];
        foreach (Permission::where('name', 'like', '%.view')->whereNotIn('name', self::NO_SCREEN)->orderBy('name')->pluck('name') as $right) {
            [$status, $home, $links] = $this->menuWith([$right]);
            if ($home === 'account.show' || $status !== 200 || ! in_array(route($home), $links, true)) {
                $lost[] = "{$right} ({$home}, {$status})";
            }
        }

        $this->assertSame([], $lost, 'ticked, open, and nowhere in the menu');
    }

    public function test_a_secretary_finds_the_notices_and_the_staff_register(): void
    {
        [, , $links] = $this->menuWith(['student.view', 'student.create', 'announcement.view', 'announcement.create', 'fee-collection.view', 'staff-attendance.view', 'staff-attendance.mark']);

        foreach (['admin.students.index', 'admin.announcements.index', 'admin.collect-fees.index', 'admin.staff-attendance.index'] as $screen) {
            $this->assertContains(route($screen), $links, $screen);
        }
        $this->assertNotContains(route('admin.payroll.index'), $links);
        $this->assertNotContains(route('admin.settings.index'), $links);
    }

    /** Ticked for a role, the rights over branches opened nothing. */
    public function test_a_role_is_not_offered_rights_that_only_the_super_admin_has(): void
    {
        $offered = collect(Permission::allGrouped())->flatten(1)->pluck('name');

        $this->assertTrue($offered->contains('student.view'));
        $this->assertSame([], $offered->filter(fn ($name) => str_starts_with($name, 'branch.'))->values()->all());
    }
}
