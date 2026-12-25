<?php

namespace Tests\Feature\Hr;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\HourlyRate;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\PayrollHourLine;
use App\Models\Role;
use App\Models\Setting;
use App\Models\StaffHourlyAttendance;
use App\Models\StaffLoan;
use App\Models\Subject;
use App\Models\TaxSetting;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\HourlyRateResolver;
use App\Services\PaymentAccountService;
use App\Services\PayrollCalculator;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Paying staff by the hour, end to end, as paxhitestbed does (the school's
 * choice, 2026-12-24): the rate card and which rate applies, the register of
 * lessons, the hours on the payslip, extra hours for salaried staff, bulk
 * runs, untaxed hourly staff, the payslip, the payment, the hours report.
 */
class PayrollHoursTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private User $hilda;      // 2,500 an hour on her staff record
    private User $zeno;       // no rate of his own
    private User $fabian;     // a monthly salary
    private Form $form1;
    private Form $lower6;
    private ClassSection $class1;
    private ClassSection $class6;
    private Subject $maths;
    private Subject $physics;
    private AcademicSession $year;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-30 10:00:00');   // a Monday
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->admin = $this->person('Ada', 'super_admin');
        $this->actingAs($this->admin);
        $this->hilda = $this->person('Hilda', 'teacher', 2, 2500);
        $this->zeno = $this->person('Zeno', 'teacher', 2, 0);
        $this->fabian = $this->person('Fabian', 'teacher', 1, 200000);

        $b = ['branch_id' => $this->branch->id];
        $this->year = AcademicSession::create($b + ['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $this->form1 = Form::create($b + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'education_system' => 'english', 'display_order' => 1, 'is_active' => true]);
        $this->lower6 = Form::create($b + ['name' => 'Lower Sixth', 'short_name' => 'LS', 'level' => 'second_cycle', 'school_level' => 'secondary', 'education_system' => 'english', 'display_order' => 6, 'is_active' => true]);
        $this->class1 = ClassSection::create($b + ['form_id' => $this->form1->id, 'name' => 'Form 1A', 'capacity' => 60, 'is_active' => true]);
        $this->class6 = ClassSection::create($b + ['form_id' => $this->lower6->id, 'name' => 'Lower Sixth Science', 'capacity' => 60, 'is_active' => true]);
        $this->maths = Subject::create($b + ['name' => 'Mathematics', 'code' => 'MAT', 'is_active' => true]);
        $this->physics = Subject::create($b + ['name' => 'Physics', 'code' => 'PHY', 'is_active' => true]);
        DB::table('form_subject')->insert([
            ['form_id' => $this->form1->id, 'subject_id' => $this->maths->id, 'coefficient' => 5, 'type' => 'core'],
            ['form_id' => $this->lower6->id, 'subject_id' => $this->physics->id, 'coefficient' => 5, 'type' => 'core'],
        ]);

        // Income tax 10%, so the expected figures are easy to work out by hand.
        TaxSetting::create($b + ['tax_title' => 'IRPP', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee', 'min_amount' => 0, 'max_amount' => 0, 'status' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $name, string $role, int $type = 1, float $salary = 0): User
    {
        $u = User::create(['first_name' => $name, 'last_name' => 'Hours', 'email' => strtolower($name).'@hours.test', 'password' => 'password',
            'role' => $role, 'is_active' => true, 'staff_id' => strtoupper(substr($name, 0, 4)), 'salary_type' => $type, 'basic_salary' => $salary]);
        $u->branches()->attach($this->branch->id, ['is_default' => true]);
        $u->giveRoles(Role::where('name', $role)->pluck('id')->all());

        return $u;
    }

    private function rate(array $values): HourlyRate
    {
        return HourlyRate::create($values + ['status' => true]);
    }

    private function resolved(User $u, ?Form $form, string $activity = 'lesson', string $month = '2026-11'): array
    {
        return (new HourlyRateResolver)->resolve($u, $form?->id, $activity, Carbon::parse($month.'-01'));
    }

    private function preview(User $u, array $hours, array $more = []): array
    {
        return $this->postJson(route('admin.payroll.preview', $u), ['salary_month' => '2026-11', 'hours_posted' => 1, 'hours' => $hours] + $more)->assertOk()->json();
    }

    private function save(User $u, array $hours, array $more = [])
    {
        return $this->post(route('admin.payroll.store', $u), $more + ['salary_month' => '2026-11', 'hours_posted' => 1, 'hours' => $hours]);
    }

    private function line(array $over = []): array
    {
        return $over + ['activity' => 'lesson', 'subject_id' => $this->maths->id, 'form_id' => $this->form1->id, 'quantity' => '10', 'rate' => '', 'note' => ''];
    }

    private function settings(array $values): void
    {
        setting($values);
        Setting::forget();
        Setting::forget($this->branch->id);
    }

    // ── The rate card ──────────────────────────────────────────────

    public function test_the_rate_card_takes_good_rates_and_refuses_bad_or_twin_ones(): void
    {
        $add = fn (array $v) => $this->post(route('admin.hourly-rates.store'), $v);

        $add(['form_id' => $this->form1->id, 'rate' => '3,000'])->assertSessionHasNoErrors();
        $this->assertSame(3000.0, HourlyRate::first()->rate, '"3,000" is three thousand');
        $add(['level' => 'second_cycle', 'rate' => '2.500'])->assertSessionHasNoErrors();
        $this->assertSame(2500.0, HourlyRate::latest('id')->first()->rate, '"2.500" is money: two thousand five hundred');

        $add(['form_id' => $this->form1->id, 'level' => 'first_cycle', 'rate' => 2000])->assertSessionHasErrors('form_id');
        $add(['rate' => 0])->assertSessionHasErrors('rate');
        $add(['rate' => 'abc'])->assertSessionHasErrors('rate');
        $add(['form_id' => $this->form1->id, 'rate' => 3500])->assertSessionHasErrors('rate');
        $this->assertSame(2, HourlyRate::count());
        $add(['form_id' => $this->form1->id, 'rate' => 3100, 'effective_from' => '2027-03-01'])->assertSessionHasNoErrors();
        $this->assertSame(3, HourlyRate::count(), 'the same conditions with a start date is a rise');

        $this->get(route('admin.hourly-rates.index', ['check_staff' => $this->zeno->id, 'check_form' => $this->form1->id, 'check_month' => '2026-11']))
            ->assertOk()->assertSee('Form 1')->assertSee('Which rate applies?')->assertSee('id="rate-check"', false)->assertSee(format_currency(3000));
    }

    public function test_which_rate_applies(): void
    {
        $this->rate(['user_id' => $this->hilda->id, 'form_id' => $this->form1->id, 'rate' => 4000]);
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3000]);
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3100, 'effective_from' => '2027-03-01']);
        $this->rate(['level' => 'second_cycle', 'rate' => 2000]);
        $this->rate(['level' => 'second_cycle', 'activity' => 'lesson', 'rate' => 2200]);
        $this->rate(['rate' => 9999, 'effective_from' => '2027-01-15']);
        $this->rate(['rate' => 1, 'status' => false]);

        $this->assertSame([4000.0, 'card'], [$this->resolved($this->hilda, $this->form1)['rate'], $this->resolved($this->hilda, $this->form1)['source']], 'her own rate on the card');
        $this->assertSame([2500.0, 'staff'], [$this->resolved($this->hilda, $this->lower6)['rate'], $this->resolved($this->hilda, $this->lower6)['source']], 'elsewhere her staff record beats the school\'s rates');
        $this->assertSame(3000.0, $this->resolved($this->zeno, $this->form1)['rate'], 'the rate of the class');
        $this->assertSame(2200.0, $this->resolved($this->zeno, $this->lower6)['rate'], 'the cycle and the activity beat the cycle alone');
        $this->assertSame(2000.0, $this->resolved($this->zeno, $this->lower6, 'invigilation')['rate']);
        $this->assertNull($this->resolved($this->zeno, null)['rate'], 'nothing fits in November');
        $this->assertSame(9999.0, $this->resolved($this->zeno, null, 'lesson', '2027-01')['rate'], 'the rate starting in January');
        $this->assertSame(3100.0, $this->resolved($this->zeno, $this->form1, 'lesson', '2027-03')['rate'], 'the rise applies from its month');
        $this->assertSame(3000.0, $this->resolved($this->fabian, $this->form1)['rate'], 'a monthly salary is never an hourly rate');
    }

    public function test_a_used_rate_keeps_its_history(): void
    {
        $own = $this->rate(['user_id' => $this->hilda->id, 'form_id' => $this->form1->id, 'rate' => 4000]);
        $this->save($this->hilda, [$this->line()])->assertSessionHas('success');
        $this->assertSame(4000.0, PayrollHourLine::first()->rate);

        $this->put(route('admin.hourly-rates.update', $own), ['user_id' => $this->hilda->id, 'form_id' => $this->form1->id, 'rate' => 4500])->assertSessionHas('success');
        $this->put(route('admin.hourly-rates.update', $own), ['user_id' => $this->hilda->id, 'form_id' => $this->lower6->id, 'rate' => 4500])->assertSessionHas('error');
        $this->delete(route('admin.hourly-rates.destroy', $own))->assertSessionHas('error');
        $this->assertSame([4500.0, $this->form1->id], [$own->fresh()->rate, $own->fresh()->form_id]);
        $this->assertSame(4000.0, PayrollHourLine::first()->rate, 'the payslip keeps the rate it was made with');

        // Made again, it takes the new rate; switched off, her staff rate.
        $this->assertEquals(45000, app(PayrollCalculator::class)->calculate($this->hilda, '2026-11', existingPayrollId: Payroll::first()->id)['total_earning']);
        $this->post(route('admin.hourly-rates.toggle', $own))->assertSessionHas('success');
        $this->assertEquals(25000, app(PayrollCalculator::class)->calculate($this->hilda, '2026-11', existingPayrollId: Payroll::first()->id)['total_earning']);
    }

    public function test_nobody_sets_their_own_rate_but_a_super_admin(): void
    {
        $bursar = $this->person('Bella', 'accountant', 2, 2000);
        $this->actingAs($bursar);
        $this->post(route('admin.hourly-rates.store'), ['user_id' => $bursar->id, 'rate' => 9000])->assertSessionHasErrors('rate');
        $this->post(route('admin.hourly-rates.store'), ['user_id' => $this->zeno->id, 'rate' => 2000])->assertSessionHasNoErrors();
        $this->put(route('admin.hourly-rates.update', HourlyRate::first()), ['user_id' => $bursar->id, 'rate' => 2000])->assertSessionHasErrors('rate');
        $this->assertSame([$this->zeno->id], HourlyRate::pluck('user_id')->all());
    }

    // ── The hours on the payslip ───────────────────────────────────

    public function test_the_screen_prices_each_line_and_says_where_its_rate_came_from(): void
    {
        $this->rate(['user_id' => $this->hilda->id, 'form_id' => $this->form1->id, 'rate' => 4000]);

        $this->get(route('admin.payroll.generate', ['staff' => $this->hilda, 'month' => 11, 'year' => 2026]))->assertOk()
            ->assertSee('Hours taught this month')->assertSee('name="claim_reference"', false)->assertSee('No hours have been entered for November 2026');

        $c = $this->preview($this->hilda, [
            $this->line(),                                                                             // 10 h at 4,000
            $this->line(['form_id' => $this->lower6->id, 'subject_id' => $this->physics->id, 'quantity' => '6']),   // 6 h at 2,500
            $this->line(['activity' => 'marking', 'subject_id' => '', 'form_id' => '', 'quantity' => '40', 'rate' => '200']),
            ['activity' => 'lesson', 'subject_id' => '', 'form_id' => '', 'quantity' => '', 'rate' => '', 'note' => ''],
        ]);

        $this->assertEquals(40000 + 15000 + 8000, $c['total_earning']);
        $this->assertEquals(16, $c['hours_worked'], 'scripts are not hours');
        $this->assertSame(['card', 'staff', 'typed'], array_column($c['hour_lines'], 'rate_source'));
        $this->assertSame([0, 1, 2], array_column($c['hour_lines'], 'row'));
        $this->assertEquals(6300, $c['tax']);
        $this->assertSame([], $c['problems']);
        $this->assertSame([], $c['notes'], 'her rate per hour is no rate per script, so the 200 typed differs from nothing');
    }

    public function test_scripts_marked_are_not_paid_at_a_rate_per_hour(): void
    {
        $marking = fn (array $over = []) => $this->line($over + ['activity' => 'marking', 'quantity' => '200', 'subject_id' => '', 'form_id' => '']);

        // Nothing on the card for marking: her 2,500 an hour is not a price per script, so one must be typed.
        $this->assertStringContainsString('Hours line 1: no rate applies to it', implode(' ', $this->preview($this->hilda, [$marking()])['problems']));

        $this->rate(['activity' => 'marking', 'rate' => 100]);
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3000]);   // Form 1, whatever the hours are for
        $c = $this->preview($this->hilda, [$marking()]);
        $this->assertEquals([100, 'card', 20000], [$c['hour_lines'][0]['rate'], $c['hour_lines'][0]['rate_source'], $c['total_earning']], '200 scripts at 100, not at 2,500');
        $this->assertSame([], $c['problems']);
        $this->assertEquals(20000, $this->preview($this->zeno, [$marking(['subject_id' => $this->maths->id, 'form_id' => $this->form1->id])])['total_earning'], 'the rate of the class is a rate per hour');

        // Her own rate for marking beats the school's. Hours keep the order they had.
        $this->rate(['user_id' => $this->hilda->id, 'activity' => 'marking', 'rate' => 150]);
        $this->assertSame(150.0, $this->resolved($this->hilda, null, 'marking')['rate']);
        $this->assertSame(100.0, $this->resolved($this->zeno, null, 'marking')['rate']);
        $this->assertNull($this->resolved($this->zeno, $this->form1, 'other')['rate'], 'another duty counted in units has no rate on the card');
        $this->assertSame([2500.0, 'staff'], [$this->resolved($this->hilda, $this->form1)['rate'], $this->resolved($this->hilda, $this->form1)['source']]);
        $this->assertSame(3000.0, $this->resolved($this->zeno, $this->form1, 'invigilation')['rate']);
    }

    public function test_a_number_is_read_the_way_it_was_typed(): void
    {
        $read = fn (string $text, bool $money = false) => HourlyRate::typed($text, money: $money);
        $this->assertSame([0.5, 0.25, 1.5, 2500.0], [$read('0,500'), $read('0,250'), $read('1,5'), $read('2,500')]);
        $this->assertSame([2500.0, 2500.0, 2500.0, 12500.5, 2500.0],
            [$read('2.500,00', true), $read('2,500.00', true), $read('2 500,00', true), $read('12.500,50', true), $read('2.500', true)]);

        // On the payslip: half an hour at her 2,500, and two hours at a rate typed the French way.
        $c = $this->preview($this->hilda, [
            $this->line(['quantity' => '0,500']),
            $this->line(['subject_id' => $this->physics->id, 'form_id' => $this->lower6->id, 'quantity' => '2', 'rate' => '3.000,00']),
        ]);
        $this->assertSame([], $c['problems']);
        $this->assertEquals([2.5, 1250 + 6000], [$c['hours_worked'], $c['total_earning']]);
    }

    public function test_a_wrong_line_is_refused_by_its_number(): void
    {
        $said = fn (array $hours) => implode(' ', $this->preview($this->zeno, $hours)['problems']);
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3000]);

        $wrong = $said([$this->line(['quantity' => '-2']), $this->line(['quantity' => 'abc']), $this->line(['quantity' => '800']), $this->line(['rate' => '0'])]);
        foreach (['Hours line 1: enter the number of hours', 'Hours line 2: enter', 'Hours line 3: 800 hours', 'Hours line 4: the rate must be'] as $words) {
            $this->assertStringContainsString($words, $wrong);
        }
        $this->assertStringNotContainsString('No hours have been entered', $wrong);
        $this->assertStringContainsString('no rate applies to it', $said([$this->line(['form_id' => $this->lower6->id])]));
        $this->assertStringContainsString('choose what the hours were for', $said([$this->line(['activity' => 'sleeping'])]));

        $notes = implode(' ', $this->preview($this->zeno, [
            $this->line(['quantity' => '1,5']), $this->line(['quantity' => '130']), $this->line(['subject_id' => $this->physics->id, 'quantity' => 1]),
        ])['notes']);
        $this->assertStringContainsString('appears more than once', $notes);
        $this->assertStringContainsString('Physics is not on the subject list of Form 1', $notes);
        $this->assertStringContainsString('132.5 hours is more than the 120', $notes, '"1,5" is an hour and a half');
    }

    public function test_the_payslip_is_saved_with_its_hours_and_paid(): void
    {
        $this->rate(['user_id' => $this->hilda->id, 'form_id' => $this->form1->id, 'rate' => 4000]);
        $this->save($this->hilda, [$this->line(['note' => 'October hours']), $this->line(['activity' => 'marking', 'quantity' => '40', 'rate' => '200'])], ['claim_reference' => 'CF-11-H'])
            ->assertSessionHas('success');

        $p = Payroll::with('hourLines')->firstOrFail();
        $this->assertEquals([48000, 10, 'CF-11-H', 2], [$p->total_earning, $p->hours_worked, $p->claim_reference, $p->salary_type]);
        $this->assertSame([['card', 4000.0, 40000.0], ['typed', 200.0, 8000.0]], $p->hourLines->map(fn ($l) => [$l->rate_source, $l->rate, $l->amount])->all());

        $this->get(route('admin.payroll.generate', ['staff' => $this->hilda, 'month' => 11, 'year' => 2026]))->assertOk()
            ->assertSee('value="CF-11-H"', false)->assertSee('value="October hours"', false)->assertSee('value="200"', false);
        // A save without the hours section (an older page, a bulk run) keeps them.
        $this->post(route('admin.payroll.store', $this->hilda), ['salary_month' => '2026-11'])->assertSessionHas('success');
        $this->assertSame([2, 'CF-11-H'], [$p->hourLines()->count(), $p->fresh()->claim_reference]);

        $slip = view('admin.hr.payroll.payslip', ['slips' => app(\App\Http\Controllers\Admin\PayrollController::class)->slipsFor(collect([$p->fresh()])), 'school' => null, 'currency' => 'FCFA'])->render();
        foreach (['Lesson · Mathematics (Form 1)', '10 h × 4', 'Marking scripts', '40 scripts', 'Claim form: CF-11-H'] as $words) {
            $this->assertStringContainsString($words, $slip);
        }
        $this->assertStringNotContainsString('Basic salary', $slip);

        $this->books();
        $this->post(route('admin.payroll.pay', $p), ['reviewed' => 1, 'payment_method' => 'Bank', 'payment_account_id' => PaymentAccount::first()->id, 'pay_date' => '2026-11-30'])->assertSessionHas('success');
        $entry = JournalEntry::latest('id')->first();
        $this->assertEquals([48000, 48000], [$entry->total_debit, $entry->total_credit], 'the hours are the salary cost');
        $this->save($this->hilda, [$this->line(['quantity' => '99'])])->assertSessionHas('error');
        $this->assertEquals(10, $p->fresh()->hours_worked, 'a paid payslip is history');
    }

    public function test_a_page_that_showed_another_pay_is_not_saved(): void
    {
        $c = $this->preview($this->hilda, [$this->line()]);
        $shown = ['shown' => array_intersect_key($c, array_flip(['total_earning', 'gross_salary', 'tax', 'net_salary']))];
        $this->hilda->update(['basic_salary' => 3000]);

        $this->save($this->hilda, [$this->line()], $shown)->assertSessionHas('error', fn ($m) => str_contains($m, 'changed while this page was open') && str_contains($m, 'Net Salary'));
        $this->assertSame(0, Payroll::count());
        $c = $this->preview($this->hilda, [$this->line()]);
        $this->save($this->hilda, [$this->line()], ['shown' => array_intersect_key($c, $shown['shown'])])->assertSessionHas('success');
    }

    // ── What is saved, what is shown, what is approved and paid ────

    /** A figure of the payslip screen, by the id of its element. */
    private function figure(string $html, string $id): int
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return (int) preg_replace('/\D/', '', $dom->getElementById($id)?->textContent ?? '');
    }

    public function test_approve_and_pay_act_on_the_pay_the_screen_shows(): void
    {
        $this->settings(['payroll.require_approval' => true]);
        $card = $this->rate(['form_id' => $this->form1->id, 'rate' => 25000]);   // a slip of the hand: 2,500 was meant
        $this->save($this->zeno, [$this->line()])->assertSessionHas('success');
        $p = Payroll::firstOrFail();
        $this->assertEquals(225000, $p->net_salary);
        $page = fn () => $this->get(route('admin.payroll.generate', ['staff' => $this->zeno, 'month' => 11, 'year' => 2026]))->assertOk();
        $saved = 'The saved payslip is of '.format_amount(225000).' FCFA net.';

        // Nothing has changed since: the saved net is said, and it can be approved.
        $page()->assertSee($saved)->assertDontSee('are not the same')->assertSee(route('admin.payroll.approve', $p), false);

        // The card is corrected. The screen works the pay out again, and says the saved payslip is another.
        $card->update(['rate' => 2500]);
        $html = $page()->assertSee($saved)->assertSee('are not the same')->assertSee('Approve it as saved ('.format_amount(225000).')')->getContent();
        $this->assertSame(22500, $this->figure($html, 'c-net'));

        $this->post(route('admin.payroll.approve', $p))->assertSessionHas('error', fn ($m) => str_contains($m, 'Not approved') && str_contains($m, format_amount(225000)));
        $this->post(route('admin.payroll.bulk'), ['action' => 'approve', 'salary_month' => '2026-11', 'users' => [$this->zeno->id]])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => $r['done'] === [] && str_contains($r['skipped'][0], 'has changed since it was saved'));
        $this->assertFalse($p->fresh()->isApproved(), 'nobody approves 225,000 on a screen that shows 22,500');

        // Saved again, the payslip is the one on the screen: approved, then paid.
        $this->save($this->zeno, [$this->line()])->assertSessionHas('success');
        $page()->assertSee('The saved payslip is of '.format_amount(22500).' FCFA net.')->assertDontSee('are not the same');
        $this->post(route('admin.payroll.approve', $p))->assertSessionHas('success');
        $this->books();
        $this->post(route('admin.payroll.pay', $p), ['reviewed' => 1, 'payment_method' => 'Bank', 'payment_account_id' => PaymentAccount::first()->id, 'pay_date' => '2026-11-30'])->assertSessionHas('success');
        $this->assertEquals(1000000 - 22500, PaymentAccount::first()->current_balance);

        // Paid, it is history: a rate changed later does not show on it, and there is nothing to save.
        $card->update(['rate' => 4000]);
        $html = $page()->assertSee('This payslip is paid')->assertDontSee('id="payslip-save"', false)->assertDontSee('The saved payslip is of')->getContent();
        $this->assertSame([25000, 2500, 22500], [$this->figure($html, 'c-earning'), $this->figure($html, 'c-emptax'), $this->figure($html, 'c-net')]);
    }

    public function test_a_salary_changed_after_the_payslip_was_saved_shows_beside_the_saved_net(): void
    {
        $this->save($this->fabian, [])->assertSessionHas('success');
        $this->fabian->update(['basic_salary' => 100000]);

        $html = $this->get(route('admin.payroll.generate', ['staff' => $this->fabian, 'month' => 11, 'year' => 2026]))->assertOk()
            ->assertSee('The saved payslip is of '.format_amount(180000).' FCFA net.')->assertSee('Save the payslip again to use them, or keep the saved one')->getContent();
        $this->assertSame(90000, $this->figure($html, 'c-net'));
    }

    public function test_a_rise_for_later_months_does_not_stop_last_months_payslip(): void
    {
        $this->settings(['payroll.require_approval' => true]);
        $this->save($this->fabian, [])->assertSessionHas('success');
        $p = Payroll::firstOrFail();
        $this->fabian->update(['basic_salary' => 250000]);

        // Approved from the list or by an old page: refused, and said. Seen on its own screen: approved as saved.
        $this->post(route('admin.payroll.approve', $p))->assertSessionHas('error', fn ($m) => str_contains($m, 'or approve it as it was saved'));
        $this->get(route('admin.payroll.generate', ['staff' => $this->fabian, 'month' => 11, 'year' => 2026]))->assertOk()->assertSee('name="as_saved" value="1"', false);
        $this->post(route('admin.payroll.approve', $p), ['as_saved' => 1])->assertSessionHas('success');
        $this->assertTrue($p->fresh()->isApproved());
        $this->assertEquals(180000, $p->fresh()->net_salary);
    }

    public function test_a_payslip_saved_without_this_months_loan_instalment_can_be_approved(): void
    {
        $this->settings(['payroll.require_approval' => true]);
        $loan = fn () => StaffLoan::create(['branch_id' => $this->branch->id, 'user_id' => $this->fabian->id, 'kind' => 'loan', 'title' => 'School fees', 'amount' => 30000, 'instalment' => 10000, 'start_month' => '2026-11-01', 'given_on' => '2026-10-12', 'status' => StaffLoan::STATUS_ACTIVE]);
        $loan();
        $this->save($this->fabian, [], ['deductions' => []])->assertSessionHas('success');
        $p = Payroll::firstOrFail();
        $this->assertEquals(180000, $p->net_salary);
        $loan();   // another, given after the payslip was saved

        $this->get(route('admin.payroll.generate', ['staff' => $this->fabian, 'month' => 11, 'year' => 2026]))->assertOk()->assertDontSee('are not the same');
        $this->post(route('admin.payroll.bulk'), ['action' => 'approve', 'salary_month' => '2026-11', 'users' => [$this->fabian->id]])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1 && $r['skipped'] === []);
        $this->assertTrue($p->fresh()->isApproved());
    }

    public function test_someone_moved_from_hourly_pay_to_a_salary_is_not_paid_both_for_one_month(): void
    {
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3000]);
        $this->save($this->zeno, [$this->line(['quantity' => '40'])])->assertSessionHas('success');
        $this->zeno->update(['salary_type' => 1, 'basic_salary' => 150000]);
        $slip = fn () => Payroll::firstOrFail()->only(['total_earning', 'salary_type']);

        // The payslip made by the hour is opened again: the salary on top of the 40 hours is refused, in words.
        $this->get(route('admin.payroll.generate', ['staff' => $this->zeno, 'month' => 11, 'year' => 2026]))->assertOk()
            ->assertSee('This payslip was made when Zeno Hours was paid by the hour.');
        $this->save($this->zeno, [$this->line(['quantity' => '40'])], ['allowances' => [['title' => 'Transport', 'amount' => 5000]]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Put the salary type back to Hourly'));
        $this->assertEquals(['total_earning' => 120000, 'salary_type' => 2], $slip());

        // Back to Hourly it is corrected as an hourly payslip; or, on a salary, the hours are taken off.
        $this->zeno->update(['salary_type' => 2, 'basic_salary' => 0]);
        $this->save($this->zeno, [$this->line(['quantity' => '42'])])->assertSessionHas('success');
        $this->assertEquals(['total_earning' => 126000, 'salary_type' => 2], $slip());
        $this->zeno->update(['salary_type' => 1, 'basic_salary' => 150000]);
        $this->save($this->zeno, [])->assertSessionHas('success');
        $this->assertEquals(['total_earning' => 150000, 'salary_type' => 1], $slip());
    }

    public function test_hours_in_the_register_are_not_dropped_when_someone_moves_to_a_salary(): void
    {
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3000]);
        foreach (range(1, 20) as $day) {
            StaffHourlyAttendance::create(['user_id' => $this->zeno->id, 'subject_id' => $this->maths->id, 'class_section_id' => $this->class1->id,
                'date' => sprintf('2026-11-%02d', $day), 'start_time' => '08:00', 'end_time' => '10:00', 'status' => 'present']);
        }
        $this->zeno->update(['salary_type' => 1, 'basic_salary' => 150000]);
        $said = 'The register of lessons has 40 hours in November 2026, and the monthly salary does not pay them.';

        // A bulk run leaves him to a person, and does the others.
        $this->post(route('admin.payroll.bulk'), ['action' => 'generate', 'salary_month' => '2026-11', 'users' => [$this->zeno->id, $this->fabian->id]])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1 && str_contains($r['done'][0], 'Fabian')
                && count($r['skipped']) === 1 && str_contains($r['skipped'][0], 'Zeno') && str_contains($r['skipped'][0], $said) && str_contains($r['skipped'][0], 'from its own screen'));
        $this->assertSame([$this->fabian->id], Payroll::pluck('user_id')->all());

        // His own screen says the same, and the person decides: here, the hours on top of the salary.
        $this->get(route('admin.payroll.generate', ['staff' => $this->zeno, 'month' => 11, 'year' => 2026]))->assertOk()->assertSee($said);
        $this->assertStringContainsString($said, implode(' ', $this->preview($this->zeno, [], ['allowances' => [['title' => 'Transport', 'amount' => 5000]]])['notes']), 'still said while other lines are typed');
        $this->save($this->zeno, [$this->line(['quantity' => '40'])])->assertSessionHas('success');
        $this->assertEquals(150000 + 120000, Payroll::where('user_id', $this->zeno->id)->value('total_earning'));
    }

    public function test_someone_who_has_left_is_not_listed_or_paid_for_the_months_after(): void
    {
        $this->fabian->update(['ending_date' => '2026-10-31', 'is_active' => false]);
        $list = fn (int $month) => $this->get(route('admin.payroll.index', ['month' => $month, 'year' => 2026]))->assertOk();
        $generate = fn (string $month, User $who) => $this->post(route('admin.payroll.bulk'), ['action' => 'generate', 'salary_month' => $month, 'users' => [$who->id]]);

        $list(11)->assertSee('Hilda Hours')->assertDontSee('Fabian Hours');
        $list(10)->assertSee('Fabian Hours')->assertSee('Left on 31/10/2026');

        // Ticked all the same (an old page, a link): no payslip, and why. Nor one of 0 for 0 days.
        $generate('2026-11', $this->fabian)->assertSessionHas('payroll_bulk_result', fn ($r) => $r['done'] === []
            && str_contains($r['skipped'][0], 'Fabian Hours left on 31/10/2026. No payslip is made for November 2026.'));
        $this->settings(['payroll.prorate_partial_months' => true]);
        $generate('2026-11', $this->fabian)->assertSessionHas('payroll_bulk_result', fn ($r) => $r['done'] === []);
        $this->save($this->fabian, [])->assertSessionHas('error', fn ($m) => str_contains($m, 'left on 31/10/2026'));
        $this->assertSame(0, Payroll::count());

        // The month they left in is still paid.
        $generate('2026-10', $this->fabian)->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1);
        $this->assertEquals(200000, Payroll::firstOrFail()->total_earning);

        // Switched off with no leaving date, or not yet arrived: no payslip either.
        $this->hilda->update(['is_active' => false]);
        $this->save($this->hilda, [$this->line()])->assertSessionHas('error', fn ($m) => str_contains($m, 'Hilda Hours is no longer active and has no leaving date'));
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3000]);
        $this->zeno->update(['joining_date' => '2026-12-07']);
        $this->save($this->zeno, [$this->line()])->assertSessionHas('error', fn ($m) => str_contains($m, 'Zeno Hours joined on 07/12/2026'));
        $this->assertSame(1, Payroll::count());

        // A payslip made before the leaving date was entered stays on the list, marked, and can still be corrected.
        $this->zeno->update(['joining_date' => null]);
        $this->save($this->zeno, [$this->line()])->assertSessionHas('success');
        $this->zeno->update(['is_active' => false, 'ending_date' => '2026-10-15']);
        $list(11)->assertSee('Zeno Hours')->assertSee('Left on 15/10/2026')->assertDontSee('Hilda Hours');
        $this->save($this->zeno, [$this->line(['quantity' => '8'])])->assertSessionHas('success');
        $this->assertEquals(8, Payroll::where('user_id', $this->zeno->id)->value('hours_worked'));
    }

    public function test_a_bulk_run_says_what_to_check_on_the_payslips_it_made(): void
    {
        foreach (range(1, 25) as $day) {
            StaffHourlyAttendance::create(['user_id' => $this->hilda->id, 'subject_id' => $this->maths->id, 'class_section_id' => $this->class1->id,
                'date' => sprintf('2026-11-%02d', $day), 'start_time' => '08:00', 'end_time' => '14:00', 'status' => 'present']);
        }
        $generate = fn (User $who) => $this->from(route('admin.payroll.index', ['month' => 11, 'year' => 2026]))
            ->post(route('admin.payroll.bulk'), ['action' => 'generate', 'salary_month' => '2026-11', 'users' => [$who->id]]);

        // A salary with nothing to check: nothing is said.
        $generate($this->fabian)->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1 && $r['notes'] === []);

        // 150 hours from the register: made, and the warnings of the single screen are on the page that follows.
        $this->followingRedirects();
        $generate($this->hilda)->assertOk()->assertSee('Made, but check')
            ->assertSee('Hilda Hours (HILD): 150 hours is more than the 120 a month set in the payroll settings. Check the claim form.')
            ->assertSee('Hilda Hours (HILD): The hours were taken from the register of lessons.');
        $this->assertEquals(150, Payroll::where('user_id', $this->hilda->id)->value('hours_worked'));
    }

    public function test_what_was_typed_comes_back_when_a_save_is_refused(): void
    {
        $this->from(route('admin.payroll.generate', ['staff' => $this->zeno, 'month' => 11, 'year' => 2026]))->followingRedirects()
            ->post(route('admin.payroll.store', $this->zeno), ['salary_month' => '2026-11', 'hours_posted' => 1, 'claim_reference' => 'CF-9',
                'hours' => [3 => $this->line(['quantity' => '12', 'note' => 'typed once'])], 'allowances' => [['title' => 'Transport', 'amount' => 5000]]])
            ->assertOk()->assertSee('no rate applies to it')->assertSee('value="typed once"', false)->assertSee('value="CF-9"', false)->assertSee('Transport');
    }

    public function test_extra_hours_are_paid_on_top_of_a_salary(): void
    {
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3000]);
        $this->get(route('admin.payroll.generate', ['staff' => $this->fabian, 'month' => 11, 'year' => 2026]))->assertOk()->assertSee('Extra teaching hours');

        $none = $this->preview($this->fabian, []);
        $this->assertEquals([200000, null, []], [$none['total_earning'], $none['hours_worked'], $none['problems']]);

        $this->save($this->fabian, [$this->line(['quantity' => 4])])->assertSessionHas('success');
        $p = Payroll::firstOrFail();
        $this->assertEquals([212000, 200000, 21200], [$p->total_earning, $p->baseEarning(), $p->tax]);
        $slip = view('admin.hr.payroll.payslip', ['slips' => app(\App\Http\Controllers\Admin\PayrollController::class)->slipsFor(collect([$p])), 'school' => null, 'currency' => 'FCFA'])->render();
        $this->assertStringContainsString('Basic salary', $slip);
        $this->assertStringContainsString('4 h × 3', $slip);
    }

    public function test_the_school_may_leave_hourly_staff_untaxed(): void
    {
        $this->save($this->hilda, [$this->line()])->assertSessionHas('success');
        $form = ['proration_basis' => 'calendar_days', 'bank_file_columns' => ['name'], 'bank_file_delimiter' => ',', 'bank_file_reference' => 'X', 'bank_file_decimals' => 0];
        $form['bank_file_columns'] = [array_key_first(\App\Services\PayrollBankFile::COLUMNS)];
        $this->put(route('admin.payroll-settings.update'), $form + ['tax_hourly_staff' => 0, 'hours_warning_threshold' => 8])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 unpaid payslip'));
        Setting::forget();
        Setting::forget($this->branch->id);

        $c = $this->preview($this->hilda, [$this->line()]);
        $this->assertEquals([0, 0, 25000], [$c['tax'], $c['taxable_salary'], $c['net_salary']]);
        $this->assertStringContainsString('more than the 8', implode(' ', $c['notes']));
        $this->assertEquals(20000, app(PayrollCalculator::class)->calculate($this->fabian, '2026-11')['tax'], 'salaried staff are still taxed');
        $this->assertEquals(2500, Payroll::first()->tax, 'a payslip already made keeps its tax');

        // An older form without the box leaves the choice alone.
        $this->put(route('admin.payroll-settings.update'), $form)->assertSessionHas('success');
        Setting::forget();
        Setting::forget($this->branch->id);
        $this->assertFalse((bool) setting('payroll.tax_hourly_staff', true));
        $this->assertSame(8, (int) setting('payroll.hours_warning_threshold'));
    }

    // ── The register of lessons ────────────────────────────────────

    private function timetable(User $teacher, ClassSection $class, Subject $subject, string $from = '08:00', string $to = '10:00', string $day = 'monday'): TimetableEntry
    {
        return TimetableEntry::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->year->id, 'class_section_id' => $class->id,
            'subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'day_of_week' => $day, 'start_time' => $from, 'end_time' => $to]);
    }

    public function test_the_register_fills_the_payslip(): void
    {
        $this->rate(['level' => 'second_cycle', 'rate' => 2200]);
        $lesson = $this->timetable($this->zeno, $this->class6, $this->physics);
        $late = $this->timetable($this->zeno, $this->class6, $this->physics, '10:00', '12:00');

        $this->get(route('admin.hourly-attendance.index', ['date' => '2026-11-23']))->assertOk()
            ->assertSee('Zeno Hours')->assertSee('Physics')->assertSee('08:00')->assertDontSee('HILDA</span>', false);
        $mark = fn (string $date, array $lessons) => $this->post(route('admin.hourly-attendance.store'), ['date' => $date, 'lessons' => $lessons]);

        $mark('2026-11-23', [['entry' => $lesson->id, 'status' => 'present'], ['entry' => $late->id, 'status' => 'half', 'note' => 'left early']])->assertSessionHas('success');
        $mark('2026-11-30', [['entry' => $lesson->id, 'status' => 'present'], ['entry' => $late->id, 'status' => 'absent']])->assertSessionHas('success');
        $mark('2026-12-07', [['entry' => $lesson->id, 'status' => 'present']])->assertSessionHasErrors('date');       // to come
        $mark('2026-11-24', [['entry' => $lesson->id, 'status' => 'present']]);                                        // a Tuesday: not this lesson's day
        $this->assertSame(4, StaffHourlyAttendance::count());

        // Marked again: the same record, not a second one.
        $mark('2026-11-23', [['entry' => $lesson->id, 'status' => 'present']]);
        $this->assertSame(4, StaffHourlyAttendance::count());

        // 2 h + half of 2 h + 2 h
        $c = app(PayrollCalculator::class)->calculate($this->zeno, '2026-11');
        $this->assertEquals([5, 11000], [$c['hours_worked'], $c['total_earning']]);
        $this->assertStringContainsString('taken from the register', implode(' ', $c['notes']));

        $this->get(route('admin.hourly-attendance.report', ['month' => '2026-11']))->assertOk()->assertSee('Zeno Hours');
        $this->get(route('admin.hourly-attendance.details', ['staff' => $this->zeno, 'month' => '2026-11']))->assertOk()->assertSee('5 hours to pay')->assertSee('left early');

        // Bulk: Zeno from the register, Hilda skipped and told why.
        $this->post(route('admin.payroll.bulk'), ['action' => 'generate', 'salary_month' => '2026-11', 'users' => [$this->zeno->id, $this->hilda->id]])
            ->assertSessionHas('payroll_bulk_result', fn ($r) => count($r['done']) === 1 && str_contains($r['done'][0], 'Zeno')
                && count($r['skipped']) === 1 && str_contains($r['skipped'][0], 'Hilda') && str_contains($r['skipped'][0], 'No hours have been entered'));
        $this->assertEquals(5, Payroll::firstOrFail()->hourLines->first()->quantity);

        // The register changes after the payslip was made: said, not slipped in.
        $mark('2026-11-23', [['record' => StaffHourlyAttendance::first()->id, 'status' => 'absent']])->assertSessionHas('success', fn ($m) => str_contains($m, 'already made for Zeno Hours'));
        $this->assertEquals(5, Payroll::first()->hours_worked);
    }

    public function test_a_lesson_keeps_the_time_it_was_given_when_the_timetable_moves(): void
    {
        $lesson = $this->timetable($this->zeno, $this->class6, $this->physics);
        $this->post(route('admin.hourly-attendance.store'), ['date' => '2026-11-23', 'lessons' => [['entry' => $lesson->id, 'status' => 'present']]]);
        $lesson->update(['start_time' => '14:00', 'end_time' => '15:00']);

        $page = $this->get(route('admin.hourly-attendance.index', ['date' => '2026-11-23']))->assertOk()->assertSee('08:00')->assertDontSee('14:00');
        $this->assertSame(1, substr_count($page->getContent(), 'class="lesson-status'), 'one lesson, not two');
        $record = StaffHourlyAttendance::first();
        $this->post(route('admin.hourly-attendance.store'), ['date' => '2026-11-23', 'lessons' => [['entry' => $lesson->id, 'record' => $record->id, 'status' => 'half']]]);
        $this->assertSame(1, StaffHourlyAttendance::count());
        $this->assertEquals(60, $record->fresh()->paidMinutes(), 'half of the two hours of that morning');
    }

    public function test_two_classes_taken_together_are_one_lesson_and_a_lesson_without_times_is_not_counted(): void
    {
        $record = fn (array $v) => StaffHourlyAttendance::create($v + ['user_id' => $this->hilda->id, 'subject_id' => $this->maths->id, 'date' => '2026-11-20', 'status' => 'present']);
        $record(['class_section_id' => $this->class1->id, 'start_time' => '08:00', 'end_time' => '10:00']);
        $record(['class_section_id' => $this->class6->id, 'start_time' => '08:00', 'end_time' => '10:00']);
        $record(['class_section_id' => $this->class1->id]);
        $record(['class_section_id' => $this->class1->id, 'start_time' => '08:00', 'end_time' => '10:00', 'date' => '2026-10-31']);

        $c = app(PayrollCalculator::class)->calculate($this->hilda, '2026-11');
        $this->assertEquals([2, 5000], [$c['hours_worked'], $c['total_earning']]);
        $this->assertStringContainsString('1 lesson has no start or end time', implode(' ', $c['notes']));
    }

    // ── The report, and who may open what ──────────────────────────

    public function test_the_hours_report_and_its_spreadsheet(): void
    {
        $this->save($this->hilda, [$this->line(), $this->line(['activity' => 'marking', 'quantity' => 40, 'rate' => 200])], ['claim_reference' => 'CF-11-H'])->assertSessionHas('success');
        $this->rate(['form_id' => $this->form1->id, 'rate' => 3000]);
        $this->save($this->zeno, [$this->line(['quantity' => 6])])->assertSessionHas('success');
        Payroll::where('user_id', $this->hilda->id)->update(['status' => 1]);

        $this->get(route('admin.payroll-hours.index', ['from' => '2026-11', 'to' => '2026-11']))->assertOk()
            ->assertSee('Hilda Hours')->assertSee('Zeno Hours')->assertSee('1 line with a rate typed by hand')->assertSee('CF-11-H');
        $paid = $this->get(route('admin.payroll-hours.index', ['from' => '2026-11', 'to' => '2026-11', 'status' => 'paid']))->assertOk()->getContent();
        $this->assertStringNotContainsString('Zeno', substr($paid, strpos($paid, 'id="hour-lines"')));

        $csv = $this->get(route('admin.payroll-hours.index', ['from' => '2026-11', 'to' => '2026-11', 'export' => 'csv']))->assertOk()->streamedContent();
        $this->assertSame(4, substr_count(trim($csv), "\n") + 1);
        $this->assertStringContainsString('Typed on the payslip', $csv);
        $this->get(route('admin.payroll-hours.index', ['from' => '2026-09', 'to' => '2026-10']))->assertOk()->assertSee('No hours on a payslip in this period.');
    }

    public function test_who_may_open_what(): void
    {
        $this->actingAs($this->person('Tina', 'teacher'));
        foreach (['admin.hourly-rates.index', 'admin.payroll-hours.index', 'admin.hourly-attendance.index'] as $route) {
            $this->get(route($route))->assertForbidden();
        }

        // The accountant pays the hours; the administrator says which lessons were given.
        $this->actingAs($this->person('Bella', 'accountant'));
        $this->get(route('admin.hourly-rates.index'))->assertOk();
        $this->get(route('admin.payroll-hours.index'))->assertOk();
        $this->get(route('admin.hourly-attendance.index'))->assertForbidden();
        $this->post(route('admin.hourly-attendance.store'), ['date' => '2026-11-23', 'lessons' => [['status' => 'present']]])->assertForbidden();

        $this->actingAs($this->person('Adam', 'admin'));
        $this->get(route('admin.hourly-attendance.index'))->assertOk();
    }

    public function test_what_the_hours_name_is_not_deleted(): void
    {
        $this->save($this->hilda, [$this->line()])->assertSessionHas('success');
        DB::table('form_subject')->delete();
        $this->delete(route('admin.subjects.destroy', $this->maths))->assertSessionHas('error');
        ClassSection::query()->delete();
        $this->delete(route('admin.forms.destroy', $this->form1))->assertSessionHas('error');
        $this->assertNotNull($this->maths->fresh());
        $this->assertNotNull($this->form1->fresh());
    }

    /** The accounts a salary needs, and a bank with money in it. */
    private function books(): void
    {
        $b = ['branch_id' => $this->branch->id];
        FiscalYear::create($b + ['name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();
        $a = [];
        foreach ([['447', 4, 'credit', 'liability'], ['521', 5, 'debit', 'asset'], ['661', 6, 'debit', 'expense'], ['664', 6, 'debit', 'expense']] as [$code, $class, $normal, $type]) {
            $a[$code] = ChartOfAccount::create($b + ['account_code' => $code, 'account_name' => 'Account '.$code, 'class_number' => $class, 'account_type' => $type, 'normal_balance' => $normal, 'is_active' => true]);
        }
        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], $b + ['title' => 'Bank', 'status' => true]);
        $bank = PaymentAccount::create($b + ['title' => 'School bank', 'account_type_id' => $type->id, 'chart_of_account_id' => $a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        app(PaymentAccountService::class)->credit($bank, 1000000, ['transaction_date' => '2026-01-01', 'title' => 'Float']);
    }
}
