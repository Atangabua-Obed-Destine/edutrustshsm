<?php

namespace Tests\Feature;

use App\Http\Middleware\LicenceKeeps;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Term;
use App\Models\User;
use App\Services\Licence;
use App\Support\Licence\Code;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The school's licence. The list and the codes here were made by EdutrustPay
 * (tests/fixtures/licence), for "Example School", with WhatsApp sold apart.
 */
class LicenceTest extends TestCase
{
    use RefreshDatabase;

    /** 2026/2027, whole, up to 350 pupils. The same example stands in EdutrustPay. */
    private const YEAR = '371Z-RWAN-XG3Q-3W1T';

    private const WHATSAPP = 'Z77K-20TX-FYTA-4W7M';

    private const CLOCK = 'EBTC-W301-H6SJ-CQPH';

    /** 2125/2126, any number of pupils. */
    private const FAR = 'DVDD-MQYR-X4M0-T6MX';

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Example School', 'school_code' => 'EX', 'school_level_mode' => 'both']);
        $this->admin = $this->staff('Ada', 'super_admin');
        config(['licence.in_tests' => true, 'licence.keys' => [file_get_contents(base_path('tests/fixtures/licence/edutrustpay-example.pem'))]]);
        $this->startedOn('2026-11-01');
        $this->on('2026-11-10');
    }

    private function staff(string $name, string $role): User
    {
        $user = User::create(['first_name' => $name, 'last_name' => 'Staff', 'email' => strtolower($name).'@example.test', 'password' => 'password', 'role' => $role, 'is_active' => true]);
        $user->branches()->attach($this->branch->id, ['is_default' => true]);
        $user->roles()->sync(\App\Models\Role::where('name', $role)->pluck('id'));

        return $user;
    }

    private function startedOn(string $day): void
    {
        DB::table('licence_state')->update(['started_on' => $day, 'seen_on' => $day, 'mark' => Licence::mark($day, $day)]);
        app(Licence::class)->forget();
    }

    private function on(string $day): Licence
    {
        $this->travelTo($day.' 09:00:00');
        app(Licence::class)->forget();

        return app(Licence::class);
    }

    private function state(string $day): array
    {
        $now = $this->on($day)->now();

        return [$now['state'], $now['until']?->toDateString()];
    }

    private function list(): string
    {
        return file_get_contents(base_path('tests/fixtures/licence/example.licence'));
    }

    private function open(string ...$codes): void
    {
        app(Licence::class)->load($this->list());
        foreach ($codes as $code) {
            app(Licence::class)->enter($code, null);
        }
    }

    private function pupil(int $n, string $status = 'active'): Student
    {
        $batch = Batch::firstOrCreate(['name' => '2026'], ['branch_id' => $this->branch->id, 'shortcode' => '26', 'start_year' => 2026, 'is_active' => true]);

        return Student::create(['branch_id' => $this->branch->id, 'student_id' => 'EX'.$n, 'batch_id' => $batch->id, 'first_name' => 'P'.$n, 'last_name' => 'Upil', 'date_of_birth' => '2015-01-01', 'gender' => 'female',
            'guardian_id' => Guardian::firstOrCreate(['guardian_name' => 'Ma'], ['emergency_contact_name' => 'Ma', 'emergency_contact_phone' => '677000111'])->id, 'status' => $status, 'admission_date' => '2026-09-07']);
    }

    /* ------------------------------------------------------------ the days */

    public function test_a_trial_then_a_year_then_grace_then_reading_only(): void
    {
        $this->assertSame(['trial', '2026-12-01'], $this->state('2026-12-01'));
        $this->assertSame(['over', '2026-12-01'], $this->state('2026-12-02'));
        $this->on('2026-12-05');
        $this->open(self::YEAR);
        $this->assertSame(['licensed', '2027-08-31'], $this->state('2026-12-05'));
        $this->assertSame(['licensed', '2027-08-31'], $this->state('2027-08-31'));
        $this->assertSame(['grace', '2027-08-31'], $this->state('2027-09-30'));
        $this->assertFalse($this->on('2027-09-30')->readOnly());
        $this->assertTrue($this->on('2027-10-01')->readOnly());
        $this->assertSame(['licensed', '2126-08-31'], (function () {
            // Typed now: the other tables of the system take no date after 2038.
            app(Licence::class)->enter(self::FAR, null);

            return $this->state('2125-07-01');
        })(), 'a hundred years on');
        $this->assertNull(app(Licence::class)->most());
    }

    public function test_the_trial_begins_only_when_a_list_could_be_loaded(): void
    {
        $key = config('licence.keys');
        DB::table('licence_state')->update(['started_on' => Licence::NOT_BEGUN, 'seen_on' => '2026-11-10', 'mark' => Licence::mark(Licence::NOT_BEGUN, '2026-11-10')]);
        config(['licence.keys' => []]);
        $this->assertSame(['waiting', null], $this->state('2026-11-10'));
        $this->assertSame(['waiting', null], $this->state('2027-05-02'));
        $this->assertFalse(app(Licence::class)->readOnly());
        $this->actingAs($this->admin)->get(route('admin.licence.show'))->assertOk()->assertSee('does not ask for a licence yet')->assertDontSee('Run out');
        $this->assertStringStartsWith(Licence::NOT_BEGUN, (string) DB::table('licence_state')->value('started_on'));

        // The update that brings the key: thirty days from its first page, and they do not begin again.
        config(['licence.keys' => $key]);
        $this->on('2027-05-02');
        $this->get(route('admin.licence.show'))->assertOk()->assertSee('On trial');
        $this->assertStringStartsWith('2027-05-02', (string) DB::table('licence_state')->value('started_on'));
        $this->assertSame(['trial', '2027-06-01'], $this->state('2027-05-20'));
        $this->assertSame('over', $this->state('2027-06-02')[0]);
        // Taking the key away afterwards opens nothing.
        config(['licence.keys' => []]);
        $this->assertSame('over', $this->state('2027-06-02')[0]);
        // Nor does writing the first state back without its mark.
        DB::table('licence_state')->update(['started_on' => Licence::NOT_BEGUN]);
        $this->assertSame('over', $this->state('2027-06-02')[0]);
    }

    public function test_a_school_whose_update_has_not_run_goes_on_working(): void
    {
        \Illuminate\Support\Facades\Schema::drop('licence_state');
        $this->assertFalse($this->on('2030-01-01')->readOnly());
    }

    public function test_the_clock_put_back_gains_nothing_and_a_clock_that_ran_ahead_is_forgiven(): void
    {
        $this->open(self::YEAR);
        $this->on('2027-12-01')->seeToday();
        $this->assertTrue($this->on('2027-03-01')->readOnly(), 'the clock was put back');
        $this->assertTrue(app(Licence::class)->now()['clock']);
        $this->actingAs($this->admin)->get(route('admin.licence.show'))->assertOk()->assertSee('The date of this computer is wrong');

        $this->post(route('admin.licence.enter'), ['code' => self::CLOCK])->assertSessionHasNoErrors();
        $this->assertSame('licensed', $this->on('2027-03-01')->now()['state']);
        $this->on('2027-12-01')->seeToday();
        $this->on('2027-03-01');
        $this->post(route('admin.licence.enter'), ['code' => self::CLOCK])->assertSessionHasErrors('code');
    }

    public function test_what_is_written_into_the_tables_by_hand_opens_nothing(): void
    {
        $this->on('2026-12-20');
        DB::table('licence_state')->update(['started_on' => '2026-12-19']);
        $this->assertTrue($this->on('2026-12-20')->readOnly(), 'a longer trial');
        app(Licence::class)->load($this->list());
        DB::table('licence_codes')->insert(['code' => '0000000000000000', 'entered_at' => now()]);
        $this->assertTrue($this->on('2026-12-20')->readOnly(), 'a code of one\'s own');
        [$first, $head, $prints, $signature] = explode("\n", trim($this->list()));
        $mine = base64_encode(str_replace('"clocks":20', '"clocks":20 ', base64_decode($head)));
        DB::table('licence_state')->update(['book' => implode("\n", [$first, $mine, $prints, $signature])]);
        $this->assertNull($this->on('2026-12-20')->now()['book'], 'a list of one\'s own');
        DB::table('licence_state')->delete();
        $this->assertTrue($this->on('2026-12-20')->readOnly(), 'no row, no trial');
    }

    /* ----------------------------------------------------------- the codes */

    public function test_the_page_takes_the_list_and_a_code_typed_as_people_type(): void
    {
        $this->actingAs($this->admin)->get(route('admin.licence.show'))->assertOk()->assertSee('On trial')->assertSee('Load the list of codes of this school')->assertDontSee('Use this code');
        $this->post(route('admin.licence.load'), ['list' => UploadedFile::fake()->createWithContent('a.licence', 'nothing')])->assertSessionHasErrors(['list' => 'This file is not a licence list.']);
        $changed = str_replace(base64_encode('x'), 'x', substr_replace($this->list(), 'A', 5000, 1));
        $this->post(route('admin.licence.load'), ['list' => UploadedFile::fake()->createWithContent('a.licence', $changed === $this->list() ? substr_replace($this->list(), 'B', 5000, 1) : $changed)])->assertSessionHasErrors('list');
        $this->post(route('admin.licence.load'), ['list' => UploadedFile::fake()->createWithContent('a.licence', $this->list())])->assertSessionHasNoErrors();

        $this->post(route('admin.licence.enter'), ['code' => 'abc'])->assertSessionHasErrors('code');
        $this->post(route('admin.licence.enter'), ['code' => '371Z-RWAN-XG3Q-3W1W'])->assertSessionHasErrors(['code' => 'This is not a code of this school. Check each letter, or ask EduTrust again.']);
        // Small letters, spaces, and the letter I for the figure 1.
        $this->post(route('admin.licence.enter'), ['code' => ' 37iz rwan xg3q 3wit '])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post(route('admin.licence.enter'), ['code' => self::YEAR])->assertSessionHasErrors(['code' => 'This code was already used here. Each code works once.']);
        $this->get(route('admin.licence.show')); // the box keeps what was refused, once
        $this->get(route('admin.licence.show'))->assertOk()->assertSee('Licensed')->assertSee('31 August 2027')->assertSee('350')->assertSee('2026/2027 until 31 August 2027, for 350 pupils')->assertDontSee(self::YEAR);

        $this->assertStringNotContainsString(str_replace('-', '', self::YEAR), json_encode(AuditLog::all()));
        $this->assertTrue(AuditLog::where('action', 'licence_code_entered')->exists());
    }

    public function test_a_code_of_a_year_that_is_over_is_refused(): void
    {
        $this->on('2027-09-15');
        $this->expectExceptionMessage('which is over');
        $this->open(self::YEAR);
    }

    public function test_the_technician_does_it_from_the_command_line(): void
    {
        $this->artisan('licence:load', ['file' => base_path('tests/fixtures/licence/example.licence'), '--code' => self::YEAR])->expectsOutputToContain('Example School')->expectsOutputToContain('licensed, until 2027-08-31, 350 pupils')->assertSuccessful();
        $this->artisan('licence:load', ['--code' => 'nothing'])->assertFailed();
    }

    /* -------------------------------------------------------- reading only */

    public function test_without_a_licence_every_operation_is_refused_and_every_page_opens(): void
    {
        $this->on('2027-01-15');
        $middleware = new LicenceKeeps;
        $goesOn = $refused = [];
        foreach (Route::getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) as $method) {
                $request = Request::create('/'.str_replace(['{', '}', '?'], '', $route->uri()), $method, server: ['HTTP_ACCEPT' => 'application/json']);
                $request->setRouteResolver(fn () => $route);
                $answer = $middleware->handle($request, fn () => response('went on'));
                $answer->getStatusCode() === 423 ? $refused[] = $route->uri() : $goesOn[] = $method.' '.($route->getName() ?? $route->uri());
            }
        }
        sort($goesOn);
        // Whoever adds a line here decides that a school without a licence may still do it.
        $this->assertSame([
            'POST admin.activity.ask', 'POST admin.admissions.id-cards.print', 'POST admin.backups.cloud-check', 'POST admin.backups.cloud-send', 'POST admin.backups.set-aside', 'POST admin.backups.store', 'POST admin.backups.test',
            'POST admin.branch-context.switch', 'POST admin.daybook.analysis.pdf', 'POST admin.edutrustpay.send-now', 'POST admin.edutrustpay.test', 'POST admin.level-context.switch',
            'POST admin.licence.enter', 'POST admin.licence.load', 'POST admin.parent-portal.impersonate', 'POST admin.report-card-layout.sample', 'POST admin.report-cards.bulk-download', 'POST admin.staff.id-cards.print',
            'POST apply.activity.ask', 'POST apply.login.submit', 'POST apply.logout', 'POST login', 'POST logout', 'POST parent.activity.ask', 'POST parent.login.submit', 'POST parent.logout', 'POST whatsapp.webhook.receive',
            'PUT account.password', 'PUT admin.backups.update', 'PUT apply.password.update', 'PUT parent.password.update',
        ], $goesOn);
        $this->assertGreaterThan(380, count($refused));

        // In the browser: signed in, reading, and told why a save is refused.
        $this->post('/login', ['email' => 'ada@example.test', 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticated();
        foreach (['admin.dashboard', 'admin.students.index', 'admin.announcements.create', 'admin.collect-fees.index', 'admin.licence.show', 'admin.backups.index'] as $page) {
            $this->assertSame(200, $this->get(route($page))->getStatusCode(), $page);
        }
        $this->get(route('admin.students.index'))->assertSee('The licence of this school has run out');
        $this->from(route('admin.announcements.create'))->post(route('admin.announcements.store'), ['title' => 'Kept', 'password' => 'no'])
            ->assertRedirect(route('admin.announcements.create'))->assertSessionHas('error')->assertSessionHasInput('title', 'Kept')->assertSessionMissing('_old_input.password');
        $this->assertDatabaseCount('announcements', 0);
        $this->assertFalse(Licence::allows());

        $this->open(self::YEAR);
        $this->post(route('admin.announcements.store'), ['title' => 'Kept'])->assertSessionMissing('error');
        $this->assertTrue(Licence::allows());
    }

    public function test_only_who_looks_after_it_is_told_early_and_families_are_not_told_what_the_school_owes(): void
    {
        $teacher = $this->staff('Tim', 'teacher');
        $this->open(self::YEAR);
        $this->on('2027-07-01');
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee('The licence ends');
        $this->on('2027-08-10');
        $this->get(route('admin.dashboard'))->assertSee('The licence ends in 21 days, on 31 August 2027.');
        $this->actingAs($teacher)->get(route('admin.dashboard'))->assertOk()->assertDontSee('The licence ends');
        $this->on('2027-09-10');
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertSee('The licence ended on 31 August 2027');
        $this->on('2027-10-10');
        $this->actingAs($teacher)->get(route('admin.dashboard'))->assertSee('The licence of this school has run out');
        $this->get(route('admin.licence.show'))->assertForbidden();

        $this->app['auth']->forgetGuards();
        $page = $this->get(route('apply.login'))->assertOk();
        $this->post(route('apply.register.submit'), ['email' => 'a@b.test'])->assertSessionHas('error', 'Nothing can be sent to the school from here at the moment. Please contact the school.');
    }

    public function test_a_part_sold_apart_can_be_read_until_its_code_is_entered(): void
    {
        $this->open(self::YEAR);
        $this->assertFalse(Licence::allows('whatsapp'));
        $this->assertTrue(Licence::allows('boarding'));
        $this->actingAs($this->admin)->get(route('admin.whatsapp.index'))->assertOk()->assertSee('is not in the licence of this school');
        $this->get(route('admin.boarding.index'))->assertDontSee('is not in the licence of this school');
        $this->postJson(route('admin.whatsapp-settings.check'))->assertStatus(423)->assertJsonPath('message', '"WhatsApp messages" is not in the licence of this school, so it can only be read. Ask EduTrust to add it.');
        app(Licence::class)->enter(self::WHATSAPP, null);
        $this->assertTrue(Licence::allows('whatsapp'));
        $this->assertNotSame(423, $this->postJson(route('admin.whatsapp-settings.check'))->getStatusCode());
    }

    /* ---------------------------------------------------------- the pupils */

    public function test_more_pupils_than_paid_for_are_refused_and_those_there_are_left_alone(): void
    {
        $this->open(self::YEAR);
        $this->assertSame(367, app(Licence::class)->most());
        config(['licence.over_percent' => -99, 'licence.over_least' => -347]); // room for four
        $first = $this->pupil(1);
        $this->pupil(2);
        $gone = $this->pupil(3, 'withdrawn');
        $this->pupil(4);
        $this->pupil(5);
        try {
            $this->pupil(6);
            $this->fail('a fifth was taken');
        } catch (\App\Exceptions\LicenceRefusal $e) {
            $this->assertStringContainsString('350 students and 4 are on the roll', $e->getMessage());
        }
        $first->update(['first_name' => 'Changed']);
        $first->update(['status' => 'suspended']);
        $first->update(['status' => 'active']);
        $this->expectException(\App\Exceptions\LicenceRefusal::class);
        $gone->update(['status' => 'active']);
    }

    public function test_the_page_counts_each_level_for_the_bill_and_the_photo(): void
    {
        $this->open(self::YEAR);
        $b = ['branch_id' => $this->branch->id];
        $year = AcademicSession::create($b + ['name' => '2026/2027', 'start_date' => '2026-09-07', 'end_date' => '2027-07-30', 'status' => 'active', 'is_current' => true]);
        $term = Term::create($b + ['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        foreach (['nursery_primary' => 'Class 1', 'secondary' => 'Form 1'] as $level => $name) {
            $form = Form::create($b + ['name' => $name, 'short_name' => substr($name, 0, 1), 'level' => $level === 'secondary' ? 'first_cycle' : 'primary', 'school_level' => $level, 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
            $class[$level] = ClassSection::create($b + ['form_id' => $form->id, 'section' => 'A', 'name' => $name.'A', 'max_students' => 40, 'is_active' => true]);
        }
        foreach (['nursery_primary', 'nursery_primary', 'secondary', null] as $n => $level) {
            $pupil = $this->pupil($n + 1);
            $level && StudentEnrollment::create(['student_id' => $pupil->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $class[$level]->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
        }
        $this->pupil(9, 'withdrawn');
        $roll = app(Licence::class)->roll();
        $this->assertSame([['nursery_primary' => 2, 'secondary' => 1], 1, 4], [$roll['levels'], $roll['unplaced'], $roll['total']]);
        $page = $this->actingAs($this->admin)->get(route('admin.licence.show'))->assertOk()->assertSee(format_currency(2000))->assertSee('Not in a class yet');
        $page->assertSee(app(Licence::class)->check($roll));
        $this->assertSame('PXF3FP', Licence::seal('example-word', '2026-12-15', 200, 120, 0), 'as EdutrustPay works it out');
    }

    public function test_paper_of_another_school_says_whose_licence_it_is(): void
    {
        $this->open(self::YEAR);
        $paper = fn () => view('admin.documents._letterhead')->render();
        $this->assertStringNotContainsString('licensed to', $paper());
        SchoolSetting::first()->update(['school_name' => 'EXAMPLE  SCHOOL.']);
        $this->assertStringNotContainsString('licensed to', $paper());
        SchoolSetting::first()->update(['school_name' => 'Copycat College']);
        $this->assertStringContainsString('EduTrust licensed to Example School', $paper());
    }

    public function test_what_can_be_typed_as_a_code(): void
    {
        $this->assertSame('0123456789ABCDEF', Code::tidy('o1234-56789-abcdef'));
        $this->assertNull(Code::tidy('U123456789ABCDEF'));
        $this->assertNull(Code::tidy(null));
    }
}
