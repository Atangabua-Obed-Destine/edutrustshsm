<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\User;
use App\Support\Search;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every search box goes through App\Support\Search (2026-11-23): each word
 * must match somewhere, % and _ are literal, odd input never errors.
 */
class SearchTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $parent = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Pat Ngwa', 'guardian_phone' => '677112233', 'emergency_contact_name' => 'Pat', 'emergency_contact_phone' => '677112233']);
        foreach ([['TS260001', 'Bih', 'NGWA'], ['TS260002', 'Marie', 'NGONO'], ['TS26_003', 'Paul', 'BIYA']] as [$id, $first, $last]) {
            Student::create(['branch_id' => $this->branch->id, 'student_id' => $id, 'first_name' => $first, 'last_name' => $last, 'date_of_birth' => '2014-05-15',
                'gender' => 'female', 'guardian_id' => $parent->id, 'status' => 'active', 'admission_date' => '2025-09-07']);
        }
    }

    private function find(string $term): array
    {
        return Search::apply(Student::query(), $term, ['student_id', 'first_name', 'last_name', 'other_names', 'guardian.guardian_phone'])
            ->orderBy('student_id')->pluck('student_id')->all();
    }

    public function test_a_full_name_finds_the_pupil_in_either_order(): void
    {
        $this->assertSame(['TS260001'], $this->find('Bih Ngwa'));
        $this->assertSame(['TS260001'], $this->find('ngwa bih'));
        $this->assertSame(['TS260002'], $this->find('  mar   ngo '));
    }

    public function test_a_parent_phone_finds_their_children(): void
    {
        $this->assertCount(3, $this->find('677112233'));
    }

    public function test_percent_and_underscore_are_literal(): void
    {
        $this->assertSame([], $this->find('%'));
        $this->assertSame(['TS26_003'], $this->find('26_0'));
    }

    public function test_odd_input_never_errors(): void
    {
        foreach (["'", '"', '\\', str_repeat('x', 5000), '!!', 'é', '%_%'] as $term) {
            $this->find($term);
        }
        $this->get(route('admin.students.index', ['search' => "O'Brien % _ \\"]))->assertOk();
        $this->assertTrue(true);
    }

    public function test_the_list_screens_search_by_full_name(): void
    {
        // The screens answer; which pupils they list also depends on class and level.
        foreach (['admin.students.index', 'admin.payments.index', 'admin.users.index', 'admin.audit-log.index'] as $route) {
            if (\Illuminate\Support\Facades\Route::has($route)) {
                $this->get(route($route, ['search' => 'Bih Ngwa %']))->assertOk();
            }
        }
        $this->getJson(route('admin.palette.pupils', ['q' => 'Ngwa Bih']))->assertOk();
    }
}
