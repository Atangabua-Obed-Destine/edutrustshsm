<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\SchoolSetting;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A school year ending in 2207 and a term dated 2019 were accepted (paxhitestbed round 4, H6). */
class SchoolYearDatesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS']);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);
    }

    public function test_a_school_year_must_have_believable_dates_matching_its_name(): void
    {
        $this->post(route('admin.sessions.store'), ['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2207-07-31'])->assertSessionHasErrors(['end_date', 'name']);
        $this->post(route('admin.sessions.store'), ['name' => 'Year one', 'start_date' => '1826-09-01', 'end_date' => '1827-07-31'])->assertSessionHasErrors('start_date');
        $this->post(route('admin.sessions.store'), ['name' => '2025/2026', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'])->assertSessionHasErrors('name');
        $this->assertSame(0, AcademicSession::count());

        $this->post(route('admin.sessions.store'), ['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'])->assertSessionHasNoErrors();
        $this->post(route('admin.sessions.store'), ['name' => '2025-2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31'])->assertSessionHasNoErrors();
        $this->assertSame(2, AcademicSession::count(), 'a past year recorded from paper is fine');

        $year = AcademicSession::where('name', '2026/2027')->first();
        $this->put(route('admin.sessions.update', $year), ['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2207-07-31'])->assertSessionHasErrors('end_date');
        $this->assertSame('2027-07-31', $year->fresh()->end_date->toDateString());
    }

    public function test_a_term_must_lie_inside_a_school_year_on_file(): void
    {
        AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);

        $this->post(route('admin.terms.store'), ['term_number' => 1, 'name' => 'First Term', 'start_date' => '2019-09-07', 'end_date' => '2019-12-18'])
            ->assertSessionHasErrors('start_date');
        $this->assertStringContainsString('not inside any school year', implode(' ', session('errors')->get('start_date')));
        $this->assertSame(0, Term::count());

        $this->post(route('admin.terms.store'), ['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18'])->assertSessionHasNoErrors();
        $term = Term::sole();
        $this->put(route('admin.terms.update', $term), ['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2029-12-18'])->assertSessionHasErrors('start_date');
        $this->assertSame('2026-12-18', $term->fresh()->end_date->toDateString());
    }

    /** A day belongs to one school year (round 4 review, 5). */
    public function test_overlapping_school_years_are_refused(): void
    {
        $this->post(route('admin.sessions.store'), ['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'])->assertSessionHasNoErrors();
        $this->post(route('admin.sessions.store'), ['name' => '2026/27 bis', 'start_date' => '2026-10-01', 'end_date' => '2027-07-30'])->assertSessionHasErrors('start_date');
        $this->assertStringContainsString('overlap the school year 2026/2027', implode(' ', session('errors')->get('start_date')));
        $this->post(route('admin.sessions.store'), ['name' => '2027/2028', 'start_date' => '2027-08-01', 'end_date' => '2028-07-31'])->assertSessionHasNoErrors();
        $this->assertSame(2, AcademicSession::count());

        // Its own dates do not overlap itself.
        $year = AcademicSession::where('name', '2026/2027')->first();
        $this->put(route('admin.sessions.update', $year), ['name' => '2026/2027', 'start_date' => '2026-09-02', 'end_date' => '2027-07-31'])->assertSessionHasNoErrors();
    }

}
