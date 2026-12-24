<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What the school sees when something stops (round 4, P11 and P14): the
 * database is off, the only branch is closed, the sign-in ran out under a
 * sheet of marks.
 */
class WhenThingsBreakTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS']);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
    }

    /** Runs with a database nobody answers for. */
    private function withoutDatabase(\Closure $do): void
    {
        config(['database.connections.off' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'secret-word', 'prefix' => '', 'options' => []]]);
        $was = DB::getDefaultConnection();
        try {
            DB::setDefaultConnection('off');
            $do();
        } finally {
            DB::setDefaultConnection($was);
        }
    }

    // ── The database is off ───────────────────────────────────────────────

    public function test_a_database_that_is_off_is_named_in_both_languages(): void
    {
        $this->withoutDatabase(function () {
            $this->get('/login')->assertStatus(503)->assertSee('The database is not running')->assertSee('La base de données est arrêtée')->assertDontSee('secret-word')->assertDontSee('SQLSTATE');
            $this->getJson('/login')->assertStatus(503)->assertJsonStructure(['message']);
        });
    }

    public function test_the_error_pages_themselves_need_no_database(): void
    {
        $this->withoutDatabase(function () {
            foreach (['403', '404', '419', '429', '500', '503'] as $code) {
                $this->assertStringContainsString($code, view('errors.'.$code, ['exception' => new \Exception])->render());
            }
        });
    }

    // ── The only branch is closed ─────────────────────────────────────────

    public function test_the_only_open_branch_stays_open(): void
    {
        $this->actingAs($this->admin);
        Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS260001', 'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-08']);

        $close = fn (Branch $b) => $this->put(route('admin.branches.update', $b), ['name' => $b->name, 'code' => $b->code, 'is_active' => 0]);
        $close($this->branch)->assertSessionHasErrors('is_active');
        $this->assertTrue((bool) $this->branch->fresh()->is_active);

        // With a second one open, one of them may close.
        $second = Branch::create(['code' => 'TWO', 'name' => 'Two', 'is_active' => true]);
        $close($second)->assertSessionHasNoErrors();
        $this->assertFalse((bool) $second->fresh()->is_active);

        // Closed before this rule: the school still finds its pupils.
        Branch::query()->update(['is_active' => false]);
        \App\Support\BranchContext::flush();
        $this->get(route('admin.students.index'))->assertOk()->assertSee('TS260001');
    }

    // ── Settings that did nothing ─────────────────────────────────────────

    public function test_the_settings_page_asks_only_for_what_is_used(): void
    {
        $this->actingAs($this->admin);
        $page = $this->get(route('admin.settings.index'))->assertOk();
        foreach (['student_id_prefix', 'max_terms_per_session', 'max_sequences_per_term', 'min_attendance_percent'] as $unused) {
            $page->assertDontSee('name="'.$unused.'"', false);
        }
        $this->put(route('admin.settings.update'), ['school_name' => 'New Name', 'school_code' => 'TS', 'currency' => 'XAF', 'receipt_prefix' => 'RCP', 'pass_mark' => 10, 'promotion_threshold' => 10, 'max_mark' => 20])->assertSessionHasNoErrors();
        $this->assertSame('New Name', SchoolSetting::withoutGlobalScopes()->first()->school_name);
    }

    // ── The sign-in ran out ───────────────────────────────────────────────

    private function lost(string $url, array $data, array $headers = ['Sec-Fetch-Site' => 'same-origin'])
    {
        // Form tokens are not checked while the environment is "testing".
        $this->app->detectEnvironment(fn () => 'local');

        return $this->post($url, $data, $headers);
    }

    public function test_what_was_typed_survives_a_lost_sign_in(): void
    {
        $this->lost('/admin/marks/save', ['_token' => 'old', '_method' => 'POST', 'term_id' => '3', 'marks' => ['12' => ['score' => '14.5', 'remark' => 'Good "work" <b>']]])
            ->assertStatus(419)
            ->assertSee('Nothing you typed is lost')
            ->assertSee('name="marks[12][score]" value="14.5"', false)
            ->assertSee('name="marks[12][remark]" value="Good &quot;work&quot; &lt;b&gt;"', false)
            ->assertSee('name="_method" value="POST"', false)
            ->assertSee(url('/login'), false)
            ->assertDontSee('value="old"', false);
    }

    public function test_a_form_sent_from_another_site_is_not_offered_again(): void
    {
        foreach ([['Sec-Fetch-Site' => 'cross-site'], ['Origin' => 'https://evil.example'], []] as $headers) {
            $this->lost('/admin/payments', ['_token' => 'old', 'amount' => '500'], $headers)->assertStatus(419)->assertDontSee('value="500"', false)->assertDontSee('Nothing you typed is lost');
        }
    }

    public function test_a_password_is_never_written_back_into_a_page(): void
    {
        $this->from('/login')->lost('/login', ['_token' => 'old', 'email' => 'ada@example.test', 'password' => 'mangoes at noon'])
            ->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertSame('ada@example.test', session()->getOldInput('email'));
        $this->assertNull(session()->getOldInput('password'));
    }

    public function test_the_page_learns_when_the_person_is_signed_in_again(): void
    {
        $this->getJson(route('session.standing'))->assertOk()->assertJson(['name' => null]);
        $this->actingAs($this->admin)->getJson(route('session.standing'))->assertOk()->assertJson(['name' => 'Ada Admin'])->assertJsonStructure(['token']);
    }

    public function test_the_kept_form_goes_back_to_the_page_it_was_filled_in_on(): void
    {
        $typed = ['_token' => 'old', 'marks' => ['12' => ['score' => '14.5']]];
        $here = ['Sec-Fetch-Site' => 'same-origin'];
        $page = str_replace('/', '\\/', url('/admin/marks?class_section_id=4'));

        $this->lost('/admin/marks/save', $typed, $here + ['Referer' => url('/admin/marks?class_section_id=4')])->assertStatus(419)->assertSee($page, false)->assertSee('history.replaceState', false);
        // The page of another site is not one to go back to.
        $this->lost('/admin/marks/save', $typed, $here + ['Referer' => 'https://evil.example/admin/marks'])->assertStatus(419)->assertDontSee('evil.example');
    }

    public function test_try_again_on_the_database_page_opens_a_page(): void
    {
        $this->withoutDatabase(function () {
            $this->get('/login?a=1')->assertStatus(503)->assertSee('href="'.url('/login?a=1').'"', false)->assertDontSee('Back arrow');
            $this->post('/login', ['email' => 'x@example.test', 'password' => 'x'], ['Referer' => url('/login')])->assertStatus(503)->assertSee('href="'.url('/login').'"', false)->assertSee('Back arrow')->assertSee('flèche Retour');
        });
    }

    public function test_the_address_of_a_form_says_what_it_is_when_opened(): void
    {
        $this->get('/admin/marks/save')->assertStatus(405)->assertSee('Press the Back arrow')->assertSee('flèche Retour');
    }
}
