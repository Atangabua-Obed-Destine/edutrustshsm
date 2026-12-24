<?php

namespace Tests\Feature\Fees;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\FeeDiscount;
use App\Models\FeeFine;
use App\Models\FeeStructure;
use App\Models\Form;
use App\Models\PaymentPlan;
use App\Models\PaymentPlanInstallment;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentCredit;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\Accounting\FinancialHealth;
use App\Services\AgingReportService;
use App\Services\FeeFineService;
use App\Services\PaymentRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Round 4 review, M11, M13 and M19: a class fee says when it is to be paid,
 * a price that changes says who was billed the old one, and one sum off the
 * bill is one sum.
 */
class ClassFeeDatesAndPricesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private AcademicSession $session;
    private Term $term;
    private Form $form;
    private ClassSection $class;
    private FeeCategory $tuition;
    private FeeCategory $pta;
    private StudentEnrollment $bih;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2025-09-05 09:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both', 'pass_mark' => 10, 'max_mark' => 20]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $this->session = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true]);
        [$this->form, $this->class] = $this->classNamed('Form 1', 1);

        $this->tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_mandatory' => true, 'is_active' => true]);
        $this->pta = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Computer', 'code' => 'COM', 'is_mandatory' => true, 'is_active' => true]);
        $this->bih = $this->pupil('Bih');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function classNamed(string $name, int $order): array
    {
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => $name, 'short_name' => 'F'.$order, 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => $order, 'is_active' => true]);

        return [$form, ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => $name.'A', 'max_students' => 40, 'is_active' => true])];
    }

    private function pupil(string $name, string $from = '2025-09-01'): StudentEnrollment
    {
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS000'.(++$this->n), 'first_name' => $name, 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => $from]);

        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->session->id, 'term_id' => $this->term->id, 'class_section_id' => $this->class->id, 'residence_type' => 'day', 'enrollment_date' => $from, 'status' => 'active']);
    }

    /** The price of a class, set on the screen. */
    private function price(FeeCategory $category, float $amount, ?Form $form = null): FeeStructure
    {
        $form ??= $this->form;
        $this->post(route('admin.fee-structures.store'), ['form_id' => $form->id, 'fees' => [['category_id' => $category->id, 'amount' => $amount]]])->assertSessionHasNoErrors();

        return FeeStructure::where('form_id', $form->id)->where('fee_category_id', $category->id)->sole();
    }

    private const THIRDS = [['due' => '2025-09-15', 'amount' => 50000], ['due' => '2026-01-10', 'amount' => 30000], ['due' => '2026-04-10', 'amount' => 20000]];

    private function dates(FeeStructure $structure, array $rows = self::THIRDS, array $more = [])
    {
        return $this->put(route('admin.fee-structures.update', $structure), $more + ['amount' => (float) $structure->amount, 'instalments' => $rows]);
    }

    private function fee(?StudentEnrollment $pupil = null, ?FeeCategory $category = null): StudentFee
    {
        return StudentFee::where('student_enrollment_id', ($pupil ?? $this->bih)->id)->where('fee_category_id', ($category ?? $this->tuition)->id)->sole();
    }

    private function pay(float $amount, string $on, ?StudentEnrollment $pupil = null): void
    {
        app(PaymentRecorder::class)->record(['student_enrollment_id' => ($pupil ?? $this->bih)->id, 'amount' => $amount, 'payment_method' => 'cash', 'payment_date' => $on]);
    }

    private function band(int $from, ?int $to, float $amount, string $type = 'fixed'): void
    {
        FeeFine::create(['branch_id' => $this->branch->id, 'title' => "From $from", 'start_day' => $from, 'end_day' => $to, 'type' => $type, 'amount' => $amount, 'is_active' => true]);
    }

    /* ------------------------------------------------ dates on a class fee */

    public function test_the_dates_of_a_class_fee_reach_the_pupils_already_billed_and_the_next_ones(): void
    {
        $structure = $this->price($this->tuition, 100000);
        $this->assertNull($this->fee()->due_date);

        $this->dates($structure)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('2025-09-15', $this->fee()->due_date->toDateString());

        $che = $this->pupil('Che');
        $this->assertSame('2025-09-15', $this->fee($che)->due_date->toDateString());
        // One who comes in February owes what was due before from that day.
        $late = $this->pupil('Dora', '2026-02-02');
        $this->assertSame(['2026-02-02', '2026-02-02', '2026-04-10'], array_column($this->fee($late)->instalments, 'due'));

        $this->get(route('admin.fee-structures.index'))->assertOk()->assertSee('15/09/2025');
        $this->get(route('admin.student-fees', $this->bih->student))->assertOk()->assertSee('15/09/2025')->assertSee(format_amount(30000));
    }

    public function test_dates_that_do_not_make_the_price_or_go_backwards_are_refused(): void
    {
        $structure = $this->price($this->tuition, 100000);

        $this->dates($structure, [['due' => '2025-09-15', 'amount' => 50000], ['due' => '2026-01-10', 'amount' => 30000]])->assertSessionHasErrors('instalments');
        $this->dates($structure, [['due' => '2026-01-10', 'amount' => 50000], ['due' => '2025-09-15', 'amount' => 50000]])->assertSessionHasErrors('instalments');
        $this->dates($structure, [['due' => '2025-09-15', 'amount' => 100000], ['due' => '', 'amount' => '']])->assertSessionHasNoErrors();
        $this->assertCount(1, $structure->fresh()->instalments);
    }

    public function test_the_next_date_follows_what_has_been_paid(): void
    {
        $this->dates($this->price($this->tuition, 100000));

        $this->pay(50000, '2025-09-10');
        $this->assertSame('2026-01-10', $this->fee()->due_date->toDateString());
        Carbon::setTestNow('2025-11-01');
        $this->assertSame(0.0, $this->fee()->lateAmount());

        Carbon::setTestNow('2026-02-01');
        $this->assertSame(30000.0, $this->fee()->lateAmount());
        $this->pay(10000, '2026-02-01');
        $this->assertSame(20000.0, $this->fee()->lateAmount());
    }

    public function test_a_discount_comes_off_every_part(): void
    {
        $this->dates($this->price($this->tuition, 100000));
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->bih->id, 'discount_type' => 'percentage', 'value' => 50, 'reason' => 'staff_child', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();

        $this->assertSame([25000.0, 15000.0, 10000.0], array_column($this->fee()->unpaidParts(), 'amount'));
    }

    public function test_the_same_dates_can_go_on_the_fee_in_every_class(): void
    {
        [$second, $class] = $this->classNamed('Form 2', 2);
        $other = $this->price($this->tuition, 80000, $second);

        $this->dates($this->price($this->tuition, 100000), self::THIRDS, ['every_class' => 1])->assertSessionHasNoErrors();

        $this->assertSame([['due' => '2025-09-15', 'amount' => 40000], ['due' => '2026-01-10', 'amount' => 24000], ['due' => '2026-04-10', 'amount' => 16000]], $other->fresh()->instalments);
    }

    /* ------------------------------------------ fines, reminders, ageing */

    public function test_only_the_part_that_is_late_is_fined_and_paying_it_late_does_not_wipe_the_fine(): void
    {
        $this->dates($this->price($this->tuition, 100000));
        $this->band(1, null, 10, 'percentage');

        Carbon::setTestNow('2025-10-01');
        app(FeeFineService::class)->accrueAll();
        $this->assertSame(5000.0, (float) $this->fee()->fine_amount, 'a tenth of the 50,000 that is late, not of the year');

        $this->pay(50000, '2025-10-02');
        Carbon::setTestNow('2025-10-03');
        app(FeeFineService::class)->accrueAll();
        $this->assertSame(5000.0, (float) $this->fee()->fine_amount);

        // Paid on time, the next part costs nothing.
        $this->pay(35000, '2026-01-05');
        Carbon::setTestNow('2026-02-01');
        app(FeeFineService::class)->accrueAll();
        $this->assertSame(5000.0, (float) $this->fee()->fine_amount);
    }

    public function test_a_fine_does_not_drop_to_nothing_after_the_last_band(): void
    {
        $this->dates($this->price($this->tuition, 100000), [['due' => '2025-09-15', 'amount' => 100000]]);
        $this->band(1, 10, 2000);
        $this->band(11, 30, 5000);

        foreach (['2025-09-15' => 0.0, '2025-09-20' => 2000.0, '2025-10-04' => 5000.0, '2025-10-30' => 5000.0, '2026-03-01' => 5000.0] as $day => $fine) {
            Carbon::setTestNow($day);
            app(FeeFineService::class)->accrueAll();
            $this->assertSame($fine, (float) $this->fee()->fine_amount, $day);
        }
    }

    public function test_a_family_on_a_payment_plan_keeps_its_own_dates(): void
    {
        $this->dates($this->price($this->tuition, 100000));
        $this->band(1, null, 5000);
        $plan = PaymentPlan::create(['branch_id' => $this->branch->id, 'student_fee_id' => $this->fee()->id, 'total_amount' => 100000, 'number_of_installments' => 2, 'status' => 'active']);
        foreach (['2025-12-01' => 40000, '2026-03-01' => 60000] as $due => $amount) {
            PaymentPlanInstallment::create(['branch_id' => $this->branch->id, 'payment_plan_id' => $plan->id, 'installment_number' => $plan->installments()->count() + 1, 'amount' => $amount, 'due_date' => $due, 'status' => 'pending']);
        }

        Carbon::setTestNow('2025-11-01');
        app(FeeFineService::class)->accrueAll();
        $this->assertSame(0.0, (float) $this->fee()->fine_amount);
        $this->assertSame(0.0, $this->fee()->lateAmount());
        Carbon::setTestNow('2025-12-05');
        $this->assertSame(40000.0, $this->fee()->lateAmount());
    }

    public function test_ageing_and_the_collection_rate_count_only_what_is_due(): void
    {
        $this->dates($this->price($this->tuition, 100000));
        $this->pay(20000, '2025-09-10');
        Carbon::setTestNow('2025-11-01');

        $rows = app(AgingReportService::class)->studentFees()['rows'];
        $this->assertSame([30000.0, 30000.0, 20000.0], $rows->sortBy('due_date')->pluck('balance')->values()->all());
        $this->assertSame([47, 0, 0], $rows->sortBy('due_date')->pluck('days_overdue')->values()->all());

        $collection = app(FinancialHealth::class)->feesCollected('2025-11-01');
        $this->assertSame([50000.0, 20000.0, 40.0], [$collection['billed'], $collection['collected'], $collection['rate']]);
    }

    public function test_a_reminder_asks_for_the_part_that_is_late(): void
    {
        $this->dates($this->price($this->tuition, 100000));
        $guardian = \App\Models\Guardian::create(['branch_id' => $this->branch->id, 'father_name' => 'Pa Bih', 'father_email' => 'pa@example.test', 'father_phone' => '677000000', 'emergency_contact_name' => 'Pa Bih', 'emergency_contact_phone' => '677000000', 'emergency_contact_relationship' => 'father']);
        $this->bih->student->update(['guardian_id' => $guardian->id]);
        Carbon::setTestNow('2025-10-01');

        $this->artisan('fees:remind --dry-run')->expectsOutputToContain('50 000 outstanding')->assertSuccessful();
    }

    /* --------------------------------------------------- prices that change */

    public function test_a_price_that_changes_asks_what_becomes_of_the_bills_already_made(): void
    {
        $structure = $this->price($this->tuition, 100000);
        $che = $this->pupil('Che');

        $this->put(route('admin.fee-structures.update', $structure), ['amount' => 130000])->assertSessionHasErrors('billed');
        $this->assertStringContainsString('2', session('errors')->first('billed'));
        $this->assertSame(100000.0, (float) $structure->fresh()->amount);

        $this->put(route('admin.fee-structures.update', $structure), ['amount' => 130000, 'billed' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame([130000.0, 100000.0], [(float) $structure->fresh()->amount, (float) $this->fee()->original_amount]);
        // It stays in sight until somebody decides.
        $this->get(route('admin.fee-structures.index'))->assertOk()->assertSee(trans_choice('{1} :count pupil is billed another price|[2,*] :count pupils are billed another price', 2, ['count' => 2]));

        $this->put(route('admin.fee-structures.update', $structure), ['amount' => 130000, 'billed' => 'change'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([130000.0, 130000.0], [(float) $this->fee()->original_amount, (float) $this->fee($che)->original_amount]);
    }

    public function test_a_lower_price_gives_back_what_was_paid_over_it_and_leaves_agreements_alone(): void
    {
        $structure = $this->price($this->tuition, 100000);
        $che = $this->pupil('Che');
        PaymentPlan::create(['branch_id' => $this->branch->id, 'student_fee_id' => $this->fee($che)->id, 'total_amount' => 100000, 'number_of_installments' => 2, 'status' => 'active']);
        $this->pay(100000, '2025-09-05');

        $this->put(route('admin.fee-structures.update', $structure), ['amount' => 80000, 'billed' => 'change'])->assertSessionHasNoErrors();

        $this->assertSame([80000.0, 0.0], [(float) $this->fee()->original_amount, (float) $this->fee()->balance]);
        $this->assertSame(20000.0, (float) StudentCredit::sole()->balance);
        $this->assertSame(100000.0, (float) $this->fee($che)->original_amount);
        $this->assertStringContainsString('Che', session('success').session('warning'));
    }

    /* ------------------------------------------------- one sum off the bill */

    public function test_a_sum_off_all_fees_is_taken_once_from_the_bill(): void
    {
        $this->price($this->tuition, 100000);
        $this->price($this->pta, 5000);

        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->bih->id, 'discount_type' => 'fixed', 'value' => 10000, 'reason' => 'sibling', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        $this->assertSame(95000.0, (float) StudentFee::sum('net_amount'));
        $this->assertSame([10000.0, 0.0], [(float) $this->fee()->discount_amount, (float) $this->fee(null, $this->pta)->discount_amount]);

        // More than one fee can carry is spread over the next.
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->bih->id, 'discount_type' => 'fixed', 'value' => 93000, 'reason' => 'scholarship', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        $this->assertSame([0.0, 2000.0], [(float) $this->fee()->net_amount, (float) $this->fee(null, $this->pta)->net_amount]);

        // Taken away again, the first one still stands.
        $this->delete(route('admin.fee-discounts.destroy', FeeDiscount::latest('id')->first()));
        $this->assertSame(95000.0, (float) StudentFee::sum('net_amount'));
    }

    public function test_a_sum_larger_than_what_is_left_to_pay_is_refused(): void
    {
        $this->price($this->tuition, 100000);
        $this->pay(95000, '2025-09-05');

        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->bih->id, 'discount_type' => 'fixed', 'value' => 10000, 'reason' => 'sibling', 'apply_to' => 'all_fees'])->assertSessionHas('error');
        $this->assertSame(0, FeeDiscount::count());
    }

    public function test_a_sum_given_before_stays_as_the_family_was_told(): void
    {
        $this->price($this->tuition, 100000);
        $this->price($this->pta, 5000);
        Carbon::setTestNow('2025-09-06');
        // Given when it still came off each fee.
        $old = FeeDiscount::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $this->bih->id, 'discount_type' => 'fixed', 'value' => 2000, 'reason' => 'sibling', 'apply_to' => 'all_fees']);
        $this->assertSame([2000.0, 2000.0], [FeeDiscount::takenOff($this->fee(), 100000, collect([$old])), FeeDiscount::takenOff($this->fee(null, $this->pta), 5000, collect([$old]))]);
    }

    /* ----------------------------------------- the box read before saving */

    public function test_the_page_knows_who_will_be_billed_and_what_has_no_price(): void
    {
        $this->price($this->tuition, 100000);
        $this->pupil('Che');

        $this->getJson(route('admin.fee-structures.who-is-billed', ['form_id' => $this->form->id]))->assertOk()
            ->assertJson(['pupils' => 2, 'billed' => [$this->tuition->id => [['price' => 100000, 'pupils' => 2]]]]);
        $this->get(route('admin.fee-structures.create'))->assertOk()->assertSee('feeStructureCheck');
    }
}
