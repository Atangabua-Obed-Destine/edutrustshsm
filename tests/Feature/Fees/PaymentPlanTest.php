<?php

namespace Tests\Feature\Fees;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Payment;
use App\Models\PaymentPlan;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\PaymentRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * An agreement to pay a fee by dates (round 4, M15, and the second review):
 * it adds up to what the fee owes, its dates follow each other, it follows
 * the fee when a scholarship lowers it, it says what is late, and the money
 * is taken at the one desk where all money is taken.
 */
class PaymentPlanTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private StudentEnrollment $place;
    private StudentFee $fee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-05 09:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'nursery_primary']);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Primary 3', 'short_name' => 'P3', 'level' => 'primary', 'school_level' => 'nursery_primary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => 3, 'is_active' => true]);
        $class = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'P3A', 'max_students' => 40, 'is_active' => true]);
        $tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true]);
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS260001', 'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2017-05-15', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-08']);
        $this->place = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $class->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
        $this->fee = StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $this->place->id, 'fee_category_id' => $tuition->id, 'original_amount' => 120000, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => 120000, 'paid_amount' => 0, 'balance' => 120000, 'status' => 'unpaid']);
    }

    /** @param array<string, float> $dates due date => amount */
    private function agree(array $dates, array $more = [])
    {
        return $this->from(route('admin.payment-plans.create'))->post(route('admin.payment-plans.store'), $more + [
            'student_fee_id' => $this->fee->id,
            'total_amount' => array_sum($dates),
            'number_of_installments' => count($dates),
            'installments' => collect($dates)->map(fn ($amount, $date) => ['amount' => $amount, 'due_date' => $date])->values()->all(),
        ]);
    }

    private function plan(): PaymentPlan
    {
        $this->agree(['2026-10-31' => 60000, '2027-01-31' => 60000])->assertSessionHasNoErrors();

        return PaymentPlan::sole();
    }

    private function pay(float $amount, string $on = '2026-10-05'): Payment
    {
        return app(PaymentRecorder::class)->record(['student_enrollment_id' => $this->place->id, 'target_fee_id' => $this->fee->id, 'amount' => $amount, 'payment_method' => 'cash', 'payment_date' => $on]);
    }

    /** @return array<int, array{0: float, 1: float, 2: string}> amount, paid, state of each instalment */
    private function lines(PaymentPlan $plan): array
    {
        return $plan->installments()->get()->map(fn ($i) => [(float) $i->amount, (float) $i->paid_amount, $i->state])->all();
    }

    public function test_a_plan_adds_up_to_what_the_fee_owes_and_its_dates_follow(): void
    {
        $this->agree(['2026-10-31' => 180000, '2027-01-31' => 180000])->assertSessionHasErrors('installments');
        $this->agree(['2026-10-31' => 30000, '2027-01-31' => 30000])->assertSessionHasErrors('installments');
        $this->agree(['2027-10-31' => 60000, '2020-01-31' => 60000])->assertSessionHasErrors('installments');
        $this->agree(['2026-10-31' => 120000, '2027-01-31' => 0])->assertSessionHasErrors();
        $this->assertSame(0, PaymentPlan::count());

        // What was paid before the agreement is not part of it. The number of
        // instalments is the number sent.
        $this->pay(20000);
        $this->agree(['2026-10-31' => 50000, '2027-01-31' => 50000], ['number_of_installments' => 12])->assertSessionHasNoErrors();
        $this->assertSame([2, 100000.0], [(int) PaymentPlan::sole()->number_of_installments, (float) PaymentPlan::sole()->total_amount]);

        $this->fee->refresh()->update(['student_enrollment_id' => $this->place->id]);
        PaymentPlan::sole()->update(['status' => 'cancelled']);
        $this->pay(100000);
        $this->agree(['2026-10-31' => 60000, '2027-01-31' => 60000])->assertSessionHasErrors('student_fee_id');
    }

    public function test_the_money_is_taken_at_the_one_desk(): void
    {
        $plan = $this->plan();
        $this->assertFalse(Route::has('admin.payment-plans.pay'));
        $this->get(route('admin.payment-plans.show', $plan))->assertOk()
            ->assertSee(route('admin.collect-fees.index', ['pupil' => 'TS260001']))->assertSee('Take a payment');

        $this->pay(75000);
        $this->assertSame([[60000.0, 60000.0, 'paid'], [60000.0, 15000.0, 'partial']], $this->lines($plan));
        $this->pay(45000);
        $this->assertSame('completed', $plan->fresh()->status);
        $this->get(route('admin.payment-plans.show', $plan))->assertDontSee('Take a payment');
    }

    public function test_a_scholarship_lowers_the_plan_from_its_end(): void
    {
        $plan = $this->plan();
        $this->pay(10000);
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'percentage', 'value' => 25, 'reason' => 'scholarship', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        // 90 000 for the year, 10 000 paid: 80 000 are left on the plan.
        $this->assertSame([[60000.0, 10000.0, 'partial'], [30000.0, 0.0, 'pending']], $this->lines($plan));
        $this->assertEquals(90000, $plan->fresh()->total_amount);

        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'fixed', 'value' => 45000, 'reason' => 'scholarship', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        $this->assertSame([[45000.0, 10000.0, 'partial'], [30000.0, 0.0, 'cancelled']], $this->lines($plan));

        $receipt = $this->pay(35000);
        $this->assertSame('completed', $plan->fresh()->status);

        app(\App\Services\PaymentReversalService::class)->reverse($receipt, 'Wrong pupil');
        $this->assertSame('active', $plan->fresh()->status);
        $this->assertSame([[45000.0, 10000.0, 'partial'], [30000.0, 0.0, 'cancelled']], $this->lines($plan));
    }

    public function test_a_plan_on_a_fee_that_is_given_free_ends(): void
    {
        $plan = $this->plan();
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'percentage', 'value' => 100, 'reason' => 'scholarship', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $plan->fresh()->status);
    }

    public function test_a_price_that_goes_up_is_said_to_be_outside_the_plan(): void
    {
        $plan = $this->plan();
        $this->fee->refresh()->fill(['fine_amount' => 5000])->recalculate()->save();
        $this->assertEquals(120000, $plan->fresh()->total_amount);
        $this->get(route('admin.payment-plans.show', $plan))->assertSee(format_amount(5000))->assertSee('not in this plan');
    }

    public function test_what_is_late_is_said_to_be_late(): void
    {
        $plan = $this->plan();
        $this->assertSame(['pending', 'pending'], array_column($this->lines($plan), 2));

        $this->travelTo('2026-10-31 20:00:00');
        $this->assertSame('pending', $this->lines($plan)[0][2], 'the whole day is theirs');
        $this->travelTo('2026-12-24 09:00:00');
        $this->assertSame(['overdue', 'pending'], array_column($this->lines($plan), 2));
        $this->get(route('admin.payment-plans.show', $plan))->assertSee('Overdue');

        $late = $this->get(route('admin.payment-plans.index', ['status' => 'overdue']))->assertOk()->assertSee('Overdue');
        $this->assertSame([$plan->id], $late->viewData('plans')->pluck('id')->all());
        $this->pay(60000, '2026-12-24');
        $this->assertCount(0, $this->get(route('admin.payment-plans.index', ['status' => 'overdue']))->viewData('plans'));
    }

    public function test_the_form_asks_for_nothing_that_does_nothing(): void
    {
        $this->get(route('admin.payment-plans.create'))->assertOk()->assertDontSee('late_fee_percentage')->assertDontSee('grace_period_days');
    }

    /** A list of every pupil is no use with eight hundred of them. */
    public function test_the_pupil_is_searched_for_not_picked_from_a_list_of_all(): void
    {
        $this->get(route('admin.payment-plans.create'))->assertOk()->assertDontSee('TS260001');

        $found = fn (string $q) => $this->getJson(route('admin.payment-plans.search-students', ['q' => $q]))->assertOk()->json();
        $this->assertSame([['id' => $this->place->student_id, 'name' => $this->place->student->full_name, 'about' => 'TS260001 · P3A']], $found('bih'));
        $this->assertCount(1, $found('TS2600'));
        $this->assertSame([], $found('b'));
        $this->assertSame([], $found('nobody'));

        // Sent back with an error: the pupil is still the one chosen.
        $this->agree(['2026-10-31' => 1, '2027-01-31' => 1])->assertSessionHasErrors('installments');
        $this->get(route('admin.payment-plans.create'))->assertOk()->assertSee('TS260001');
    }

    public function test_taking_a_full_discount_away_says_that_the_plan_is_gone(): void
    {
        $this->plan();
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'percentage', 'value' => 100, 'reason' => 'scholarship', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();

        $this->delete(route('admin.fee-discounts.destroy', \App\Models\FeeDiscount::sole()))->assertSessionHas('success', fn ($said) => str_contains($said, 'Tuition') && str_contains($said, 'make a new one'));
        $this->assertSame(120000.0, (float) $this->fee->fresh()->balance);

        // One that covered a part shortened the plan, which stays as it is.
        $this->agree(['2026-10-31' => 60000, '2027-01-31' => 60000])->assertSessionHasNoErrors();
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'percentage', 'value' => 10, 'reason' => 'scholarship', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        $this->delete(route('admin.fee-discounts.destroy', \App\Models\FeeDiscount::sole()))->assertSessionHas('success', fn ($said) => str_contains($said, format_amount(120000).' is owed and the payment plan asks for '.format_amount(108000)));

        // With no plan there is nothing to say.
        PaymentPlan::query()->update(['status' => 'cancelled']);
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'percentage', 'value' => 10, 'reason' => 'scholarship', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        $this->delete(route('admin.fee-discounts.destroy', \App\Models\FeeDiscount::sole()))->assertSessionHas('success', fn ($said) => ! str_contains($said, 'make a new one'));
    }
}
