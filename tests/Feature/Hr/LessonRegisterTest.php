<?php

namespace Tests\Feature\Hr;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\HourlyRate;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\StaffHourlyAttendance;
use App\Models\Subject;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\HourlyRateResolver;
use App\Services\PayrollCalculator;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The register of lessons and the hourly rate card, where a quiet slip is
 * money: a rate that turns into everyone's, an hour paid twice, a lesson
 * dropped without a word, a teacher who can no longer be marked.
 */
class LessonRegisterTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private User $hilda;      // 2,500 an hour on her staff record
    private User $zeno;       // no rate of his own
    private User $fabian;     // a monthly salary
    private Form $form1;
    private ClassSection $class1;
    private ClassSection $class1b;
    private Subject $maths;
    private AcademicSession $year;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-30 10:00:00');   // a Monday
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = $this->person('Ada', ['super_admin']);
        $this->actingAs($this->admin);
        $this->hilda = $this->person('Hilda', ['teacher'], 2, 2500);
        $this->zeno = $this->person('Zeno', ['teacher'], 2, 0);
        $this->fabian = $this->person('Fabian', ['teacher'], 1, 200000);

        $b = ['branch_id' => $this->branch->id];
        $this->year = AcademicSession::create($b + ['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $this->form1 = Form::create($b + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'education_system' => 'english', 'display_order' => 1, 'is_active' => true]);
        $this->class1 = ClassSection::create($b + ['form_id' => $this->form1->id, 'name' => 'Form 1A', 'section' => 'A', 'capacity' => 60, 'is_active' => true]);
        $this->class1b = ClassSection::create($b + ['form_id' => $this->form1->id, 'name' => 'Form 1B', 'section' => 'B', 'capacity' => 60, 'is_active' => true]);
        $this->maths = Subject::create($b + ['name' => 'Mathematics', 'code' => 'MAT', 'is_active' => true]);
        DB::table('form_subject')->insert([['form_id' => $this->form1->id, 'subject_id' => $this->maths->id, 'coefficient' => 5, 'type' => 'core']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<int, string>  $roles */
    private function person(string $name, array $roles, int $type = 1, float $salary = 0): User
    {
        $u = User::create(['first_name' => $name, 'last_name' => 'Hours', 'email' => strtolower($name).'@hours.test', 'password' => 'password',
            'role' => User::primaryRoleFor($roles), 'is_active' => true, 'staff_id' => strtoupper(substr($name, 0, 4)), 'salary_type' => $type, 'basic_salary' => $salary]);
        $u->branches()->attach($this->branch->id, ['is_default' => true]);
        $u->giveRoles(Role::whereIn('name', $roles)->pluck('id')->all());

        return $u->fresh();
    }

    private function rate(array $values): HourlyRate
    {
        return HourlyRate::create($values + ['status' => true]);
    }

    private function timetable(User $teacher, string $from = '08:00', string $to = '10:00', string $day = 'monday', ?ClassSection $class = null): TimetableEntry
    {
        return TimetableEntry::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->year->id, 'class_section_id' => ($class ?? $this->class1)->id,
            'subject_id' => $this->maths->id, 'teacher_id' => $teacher->id, 'day_of_week' => $day, 'start_time' => $from, 'end_time' => $to]);
    }

    /** The class's Monday saved on the timetable screen: the day's periods are deleted and made again. */
    private function saveMonday(User $teacher, array $times)
    {
        return $this->post(route('admin.timetable.save-day-schedule'), ['class_section_id' => $this->class1->id, 'academic_session_id' => $this->year->id,
            'form_id' => $this->form1->id, 'day_of_week' => 'monday',
            'entries' => array_map(fn ($t) => ['subject_id' => $this->maths->id, 'teacher_id' => $teacher->id, 'room_id' => null, 'start_time' => $t[0], 'end_time' => $t[1]], $times)]);
    }

    private function mark(string $date, array $lessons)
    {
        return $this->post(route('admin.hourly-attendance.store'), ['date' => $date, 'lessons' => $lessons]);
    }

    private function dom(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }

    /** What a browser sends for a list of the "change this rate" form: the option selected, else the first. */
    private function chosen(string $html, string $name): string
    {
        $x = $this->dom($html);
        $select = $x->query("//form[.//input[@name='rate']]//select[@name='$name']")->item(0);
        $option = $x->query('.//option[@selected]', $select)->item(0) ?? $x->query('.//option', $select)->item(0);

        return $option->getAttribute('value');
    }

    /** The rows of the register page as a browser would send them, every list put on one status. */
    private function rowsOfThePage(string $date, string $status): array
    {
        $html = $this->get(route('admin.hourly-attendance.index', ['date' => $date]))->assertOk()->getContent();
        $rows = [];
        foreach ($this->dom($html)->query("//input[starts-with(@name,'lessons[')]") as $input) {
            preg_match('/lessons\[([^\]]+)\]\[(\w+)\]/', $input->getAttribute('name'), $m);
            $rows[$m[1]][$m[2]] = $input->getAttribute('value');
        }

        return array_map(fn ($row) => $row + ['status' => $status], $rows);
    }

    // ── The rate card ──────────────────────────────────────────────

    public function test_the_rate_of_someone_who_left_stays_theirs_when_it_is_changed(): void
    {
        $own = $this->rate(['user_id' => $this->hilda->id, 'rate' => 4000]);
        $this->hilda->update(['is_active' => false]);

        $html = $this->get(route('admin.hourly-rates.index', ['edit' => $own->id]))->assertOk()->getContent();
        $sent = ['rate' => '4000', 'note' => 'agreed in October'];
        foreach (['user_id', 'form_id', 'level', 'activity'] as $field) {
            $sent[$field] = $this->chosen($html, $field);
        }
        $this->assertSame((string) $this->hilda->id, $sent['user_id']);
        $this->put(route('admin.hourly-rates.update', $own), $sent)->assertSessionHas('success');

        $own->refresh();
        $this->assertSame([$this->hilda->id, 'agreed in October'], [$own->user_id, $own->note]);
        // Nobody else is paid her 4,000.
        $resolver = new HourlyRateResolver;
        $this->assertNotEquals(4000, $resolver->resolve($this->zeno, $this->form1->id, 'lesson', Carbon::parse('2026-11-01'))['rate'] ?? null);

        // She is offered for her own rate only: not for a new one, and not among those to pay by the hour.
        $plain = $this->get(route('admin.hourly-rates.index'))->assertOk();
        $this->assertFalse($plain->viewData('staff')->contains('id', $this->hilda->id));
        $this->assertFalse($this->get(route('admin.hourly-rates.index', ['edit' => $own->id]))->viewData('hourlyStaff')->contains('id', $this->hilda->id));
    }

    public function test_the_rate_of_a_class_or_cycle_no_longer_in_use_stays_its_own_when_it_is_changed(): void
    {
        $ofClass = $this->rate(['form_id' => $this->form1->id, 'rate' => 4000]);
        $ofCycle = $this->rate(['level' => 'primary', 'rate' => 1500]);
        $this->form1->update(['is_active' => false]);
        SchoolSetting::query()->update(['school_level_mode' => 'secondary']);
        // Neither is offered for a new rate.
        $plain = $this->get(route('admin.hourly-rates.index'))->assertOk();
        $this->assertFalse($plain->viewData('forms')->contains('id', $this->form1->id));
        $this->assertNotContains('primary', $plain->viewData('levels')->all());

        foreach ([[$ofClass, 'form_id', $this->form1->id], [$ofCycle, 'level', 'primary']] as [$rate, $field, $kept]) {
            $html = $this->get(route('admin.hourly-rates.index', ['edit' => $rate->id]))->assertOk()->getContent();
            $sent = ['rate' => (string) (int) $rate->rate, 'note' => 'checked'];
            foreach (['user_id', 'form_id', 'level', 'activity'] as $f) {
                $sent[$f] = $this->chosen($html, $f);
            }
            $this->put(route('admin.hourly-rates.update', $rate), $sent)->assertSessionHas('success');
            $this->assertEquals($kept, $rate->fresh()->{$field}, $field);
            $this->assertSame('checked', $rate->fresh()->note);
        }
    }

    public function test_the_amount_of_a_used_rate_can_still_be_changed_after_its_person_left(): void
    {
        $own = $this->rate(['user_id' => $this->hilda->id, 'rate' => 4000]);
        $this->post(route('admin.payroll.store', $this->hilda), ['salary_month' => '2026-11', 'hours_posted' => 1, 'hours' => [
            ['activity' => 'lesson', 'subject_id' => $this->maths->id, 'form_id' => $this->form1->id, 'quantity' => '10', 'rate' => '', 'note' => ''],
        ]])->assertSessionHas('success');
        $this->assertTrue($own->hourLines()->exists());
        $this->hilda->update(['is_active' => false]);

        $html = $this->get(route('admin.hourly-rates.index', ['edit' => $own->id]))->assertOk()->getContent();
        $this->put(route('admin.hourly-rates.update', $own), ['rate' => '4500', 'user_id' => $this->chosen($html, 'user_id'),
            'form_id' => $this->chosen($html, 'form_id'), 'level' => $this->chosen($html, 'level'), 'activity' => $this->chosen($html, 'activity')])
            ->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertEquals([4500, $this->hilda->id], [$own->fresh()->rate, $own->fresh()->user_id]);
    }

    // ── The register ───────────────────────────────────────────────

    public function test_a_double_period_split_on_the_timetable_is_not_paid_twice(): void
    {
        $this->rate(['rate' => 3000]);
        $this->saveMonday($this->zeno, [['08:00', '10:00']])->assertSessionHas('success');
        $this->mark('2026-11-23', [['entry' => TimetableEntry::firstOrFail()->id, 'status' => 'present']])->assertSessionHas('success');
        $this->saveMonday($this->zeno, [['08:00', '09:00'], ['09:00', '10:00']])->assertSessionHas('success');

        // "Mark all as Present", then Save.
        $this->mark('2026-11-23', $this->rowsOfThePage('2026-11-23', 'present'))
            ->assertSessionHas('error', fn ($said) => str_contains($said, '1 lesson was not saved') && str_contains($said, 'Zeno Hours, 09:00 – 10:00') && str_contains($said, 'from 08:00 to 10:00'));
        $this->assertSame(1, StaffHourlyAttendance::count());
        $this->assertEquals(2, app(PayrollCalculator::class)->calculate($this->zeno, '2026-11')['hours_worked']);

        // The second hour may be written down as not given; marking it given afterwards is refused the same way.
        $this->mark('2026-11-23', array_map(fn ($row) => ['status' => $row['record'] ? 'present' : 'absent'] + $row, $this->rowsOfThePage('2026-11-23', 'present')))
            ->assertSessionHas('success')->assertSessionMissing('error');
        $absent = StaffHourlyAttendance::where('status', 'absent')->sole();
        $this->mark('2026-11-23', [['record' => $absent->id, 'status' => 'half']])->assertSessionHas('error');
        $this->assertSame('absent', $absent->fresh()->status);
        $this->assertEquals(2, app(PayrollCalculator::class)->calculate($this->zeno, '2026-11')['hours_worked']);

        // Which of the two was given is changed round in one save, whatever their order on the page.
        $given = StaffHourlyAttendance::where('status', 'present')->sole();
        foreach ([[$given, $absent], [$absent, $given]] as [$off, $on]) {
            foreach ([false, true] as $turned) {
                $on->update(['status' => 'absent']);
                $off->update(['status' => 'present']);
                $rows = [['record' => $on->id, 'status' => 'present'], ['record' => $off->id, 'status' => 'absent']];
                $this->mark('2026-11-23', $turned ? array_reverse($rows) : $rows)->assertSessionHas('success')->assertSessionMissing('error');
                $this->assertSame(['present', 'absent'], [$on->fresh()->status, $off->fresh()->status]);
            }
        }
    }

    public function test_two_classes_taken_together_are_still_both_marked(): void
    {
        $this->rate(['rate' => 3000]);
        $a = $this->timetable($this->zeno);
        $b = $this->timetable($this->zeno, '08:00', '10:00', 'monday', $this->class1b);
        $next = $this->timetable($this->zeno, '10:00', '12:00');

        $this->mark('2026-11-23', [['entry' => $a->id, 'status' => 'present'], ['entry' => $b->id, 'status' => 'present'], ['entry' => $next->id, 'status' => 'present']])
            ->assertSessionHas('success', fn ($said) => str_contains($said, '3 lessons saved'))->assertSessionMissing('error');
        $this->assertSame(3, StaffHourlyAttendance::count());
        // One lesson for the two classes, and the one that follows it.
        $this->assertEquals(4, app(PayrollCalculator::class)->calculate($this->zeno, '2026-11')['hours_worked']);
    }

    public function test_the_last_lessons_of_someone_who_left_can_still_be_marked_and_corrected(): void
    {
        $this->rate(['rate' => 3000]);
        $lesson = $this->timetable($this->zeno, '08:00', '10:00', 'friday');
        $this->mark('2026-11-13', [['entry' => $lesson->id, 'status' => 'present']])->assertSessionHas('success');
        $this->zeno->update(['is_active' => false, 'ending_date' => '2026-11-20']);

        // His last day: still on the page, and saved.
        $this->get(route('admin.hourly-attendance.index', ['date' => '2026-11-20']))->assertOk()->assertSee('Zeno Hours');
        $this->mark('2026-11-20', [['entry' => $lesson->id, 'status' => 'present']])->assertSessionHas('success', fn ($said) => str_contains($said, '1 lesson saved'));
        $this->assertSame(2, StaffHourlyAttendance::count());

        // An earlier day: its record is offered, and can be corrected.
        $rows = $this->rowsOfThePage('2026-11-13', 'half');
        $this->assertCount(1, $rows);
        $this->mark('2026-11-13', $rows)->assertSessionHas('success');
        $this->assertEquals(3, app(PayrollCalculator::class)->calculate($this->zeno->fresh(), '2026-11')['hours_worked']);

        // After he left he is not on the page, so "Mark all" cannot pay him, and a lesson sent for him is refused aloud.
        $this->get(route('admin.hourly-attendance.index', ['date' => '2026-11-27']))->assertOk()->assertDontSee('Zeno Hours');
        $this->mark('2026-11-27', [['entry' => $lesson->id, 'status' => 'present']])->assertSessionHas('error')->assertSessionMissing('success');
        $this->assertSame(2, StaffHourlyAttendance::count());
    }

    public function test_a_lesson_marked_before_a_move_to_a_fixed_salary_can_still_be_corrected(): void
    {
        $lesson = $this->timetable($this->zeno, '08:00', '10:00', 'friday');
        $this->mark('2026-11-13', [['entry' => $lesson->id, 'status' => 'present']])->assertSessionHas('success');
        $this->zeno->update(['salary_type' => 1, 'basic_salary' => 150000]);

        $rows = $this->rowsOfThePage('2026-11-13', 'absent');
        $this->assertCount(1, $rows);
        $this->assertNotEmpty(array_values($rows)[0]['record']);
        $this->mark('2026-11-13', $rows)->assertSessionHas('success');
        $this->assertSame('absent', StaffHourlyAttendance::sole()->status);

        // On a day with nothing marked, someone on a salary has no register.
        $this->get(route('admin.hourly-attendance.index', ['date' => '2026-11-20']))->assertOk()->assertDontSee('Zeno Hours');
    }

    public function test_an_administrator_who_teaches_by_the_hour_is_still_marked_and_paid(): void
    {
        $this->rate(['rate' => 3000]);
        $lesson = $this->timetable($this->hilda);
        $this->mark('2026-11-23', [['entry' => $lesson->id, 'status' => 'present']])->assertSessionHas('success');

        // Made an administrator as well, on User Accounts: the account now reads "admin".
        $this->put(route('admin.users.update', $this->hilda), ['first_name' => 'Hilda', 'last_name' => 'Hours', 'email' => $this->hilda->email, 'is_active' => 1,
            'roles' => Role::whereIn('name', ['admin', 'teacher'])->pluck('id')->all()]);
        $this->assertSame('admin', $this->hilda->fresh()->role);
        // The head, an administrator and nothing else, on a salary; and one with no pay at all.
        $head = $this->person('Paul', ['admin'], 1, 300000);
        $owner = $this->person('Olga', ['admin']);
        $owner->forceFill(['salary_type' => null, 'basic_salary' => null])->save();

        $register = $this->get(route('admin.hourly-attendance.index', ['date' => '2026-11-30']))->assertOk()->assertSee('Hilda Hours');
        $this->assertTrue($register->viewData('staff')->contains('id', $this->hilda->id));
        $this->mark('2026-11-30', [['entry' => $lesson->id, 'status' => 'present']])->assertSessionHas('success', fn ($said) => str_contains($said, '1 lesson saved'));
        $this->assertSame(2, StaffHourlyAttendance::count());

        $card = $this->get(route('admin.hourly-rates.index'))->assertOk();
        $this->assertTrue($card->viewData('staff')->contains('id', $this->hilda->id));
        $this->assertTrue($card->viewData('hourlyStaff')->contains('id', $this->hilda->id));

        $list = $this->get(route('admin.payroll.index', ['month' => 11, 'year' => 2026]))->assertOk()->viewData('staff');
        $this->assertTrue($list->contains('id', $this->hilda->id));
        $this->post(route('admin.payroll.bulk'), ['action' => 'generate', 'salary_month' => '2026-11', 'users' => [$this->hilda->id]])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1 && $r['skipped'] === []);
        $this->assertEquals(4, Payroll::where('user_id', $this->hilda->id)->sole()->hours_worked);

        // The administrators who are nothing else stay off every staff list, as before.
        foreach ([$head, $owner, $this->admin] as $out) {
            $this->assertFalse($list->contains('id', $out->id), $out->first_name.' on the payroll list');
            $this->assertFalse($card->viewData('staff')->contains('id', $out->id), $out->first_name.' on the rate card');
            $this->assertFalse($register->viewData('staff')->contains('id', $out->id), $out->first_name.' on the register');
            $this->assertFalse(User::staff()->whereKey($out->id)->exists(), $out->first_name.' among the staff');
        }
        $this->get(route('admin.staff.index'))->assertOk()->assertSee('Hilda Hours')->assertDontSee('Paul Hours')->assertDontSee('Olga Hours');
        // Nor do parents or pupils with an account come in.
        $this->assertSame(0, User::staff()->whereIn('role', ['parent', 'student'])->count());
    }

    public function test_mark_all_leaves_approved_leave_and_lessons_already_recorded_as_they_are(): void
    {
        $lesson = $this->timetable($this->hilda);
        $absent = $this->timetable($this->zeno);
        $this->mark('2026-11-30', [['entry' => $absent->id, 'status' => 'absent']])->assertSessionHas('success');
        $type = LeaveType::create(['title' => 'Annual Leave', 'slug' => 'annual-leave', 'annual_limit' => 20, 'is_paid' => true, 'is_active' => true]);
        Leave::create(['user_id' => $this->hilda->id, 'leave_type_id' => $type->id, 'apply_date' => '2026-11-20', 'from_date' => '2026-11-30', 'to_date' => '2026-12-02', 'pay_type' => 'paid', 'status' => 'approved']);

        $html = $this->get(route('admin.hourly-attendance.index', ['date' => '2026-11-30']))->assertOk()->assertSee('On approved leave')->getContent();
        $x = $this->dom($html);
        $selected = fn (User $u) => $x->query("//select[starts-with(@name,'lessons[".$u->id."-')]/option[@selected]")->item(0)?->getAttribute('value');
        $this->assertSame(['leave', 'absent'], [$selected($this->hilda), $selected($this->zeno)]);
        $this->assertNotNull($lesson);

        // The button fills in only the lists still at "Not marked".
        $this->assertStringContainsString("filter(s => s.value === '')", $html);
        $this->assertStringContainsString('blank.forEach(s => { s.value = b.dataset.markAll; })', $html);
        $this->assertStringNotContainsString("querySelectorAll('.lesson-status').forEach(s =>", $html);
    }

    public function test_a_lesson_left_out_because_the_timetable_was_saved_again_is_said(): void
    {
        $this->rate(['rate' => 3000]);
        $this->saveMonday($this->hilda, [['08:00', '10:00']])->assertSessionHas('success');
        $opened = TimetableEntry::firstOrFail();
        $other = $this->timetable($this->zeno, '10:00', '12:00', 'monday', $this->class1b);

        // The same Monday saved again unchanged: its periods get new numbers.
        $this->saveMonday($this->hilda, [['08:00', '10:00']])->assertSessionHas('success');
        $this->assertNull(TimetableEntry::find($opened->id));

        // Nothing saved: an error, not a green "No lesson was marked."
        $this->mark('2026-11-30', [['entry' => $opened->id, 'status' => 'present']])
            ->assertSessionMissing('success')
            ->assertSessionHas('error', '1 lesson was not saved: the timetable changed while this page was open. Mark it again.');
        $this->assertSame(0, StaffHourlyAttendance::count());

        // Some saved, some not: both are said.
        $this->mark('2026-11-30', [['entry' => $opened->id, 'status' => 'present'], ['entry' => $other->id, 'status' => 'present'], ['entry' => 999, 'status' => 'absent'], ['entry' => 998, 'status' => '']])
            ->assertSessionHas('success', fn ($said) => str_contains($said, '1 lesson saved'))
            ->assertSessionHas('error', fn ($said) => str_contains($said, '2 lessons were not saved'));
        $this->assertSame(1, StaffHourlyAttendance::count());

        // The page loaded again has the new period, and it saves.
        $this->mark('2026-11-30', $this->rowsOfThePage('2026-11-30', 'present'))->assertSessionHas('success', fn ($said) => str_contains($said, '2 lessons saved'))->assertSessionMissing('error');
        $this->assertSame(2, StaffHourlyAttendance::count());
    }

    // ── In French ──────────────────────────────────────────────────

    public function test_the_rights_over_the_register_read_as_what_they_are_on_the_roles_screen(): void
    {
        $this->assertSame(
            ['hourly-attendance.mark' => 'Mark lessons', 'hourly-attendance.report' => 'Monthly report', 'hourly-attendance.view' => 'View'],
            Permission::where('group_name', 'Hourly Attendance')->orderBy('name')->pluck('display_name', 'name')->all()
        );

        // A school set up by the seeder alone gets the same names.
        Permission::where('group_name', 'Hourly Attendance')->delete();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->assertSame(['Mark lessons', 'Monthly report', 'View'], Permission::where('group_name', 'Hourly Attendance')->orderBy('name')->pluck('display_name')->all());

        $page = $this->withSession(['locale' => 'fr'])->get(route('admin.roles.edit', Role::where('name', 'teacher')->firstOrFail()))->assertOk()->getContent();
        $x = $this->dom($page);
        $group = $x->query("//div[contains(@class,'permission-group')][.//h3[normalize-space()='Registre des cours']]")->item(0);
        $this->assertNotNull($group, 'the group has its French name');
        $said = preg_replace('/\s+/u', ' ', $group->textContent);
        $this->assertStringContainsString('Pointer les cours', $said);
        $this->assertStringContainsString('Rapport mensuel', $said);
        $this->assertStringContainsString('Voir', $said);
        // Not a right over school marks ("Note") or report cards ("Livret").
        $this->assertDoesNotMatchRegularExpression('/\bNote\b|\bLivret\b/u', $said);
        $this->assertStringNotContainsString('Hourly Attendance', strip_tags($page));
    }

    public function test_the_refusal_to_delete_a_member_of_staff_is_all_in_french(): void
    {
        $this->rate(['user_id' => $this->zeno->id, 'rate' => 3000]);
        $lesson = $this->timetable($this->zeno);
        $this->mark('2026-11-30', [['entry' => $lesson->id, 'status' => 'present']])->assertSessionHas('success');

        $this->withSession(['locale' => 'fr'])->delete(route('admin.staff.destroy', $this->zeno))
            ->assertSessionHas('error', fn ($said) => str_contains($said, 'Zeno Hours a cours au registre, un taux horaire, périodes à l\'emploi du temps enregistrés')
                && ! preg_match('/lessons|hourly|timetable|register\b/', $said));
        $this->assertNotNull(User::find($this->zeno->id));

        // In English nothing changed.
        app()->setLocale('en');
        $this->withSession(['locale' => 'en'])->delete(route('admin.staff.destroy', $this->zeno))
            ->assertSessionHas('error', fn ($said) => str_contains($said, 'Zeno Hours has lessons in the register, an hourly rate, timetable periods on record'));
    }
}
