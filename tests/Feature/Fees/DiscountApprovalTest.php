<?php

namespace Tests\Feature\Fees;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\FeeDiscount;
use App\Models\FeeDiscountRequest;
use App\Models\FeeStructure;
use App\Models\Form;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\PaymentRecorder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Whoever keeps the fees asks for a discount and says why; an administrator
 * gives it. What the family owes changes only then (24 December 2026).
 */
class DiscountApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private AcademicSession $session;
    private Term $term;
    private ClassSection $class;
    private FeeCategory $tuition;
    private FeeCategory $uniform;
    private StudentEnrollment $bih;
    private User $head;
    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->head = $this->user('head', 'admin');
        $this->accountant = $this->user('money', 'accountant');
        $this->actingAs($this->head);

        $this->session = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => 'This year', 'start_date' => now()->subMonths(2), 'end_date' => now()->addMonths(8), 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => now()->subMonths(2), 'end_date' => now()->addMonth(), 'is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $this->class = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $this->tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_mandatory' => true, 'is_active' => true]);
        $this->uniform = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Uniform', 'code' => 'UNI', 'is_mandatory' => true, 'is_active' => true]);
        foreach ([[$this->tuition, 100000], [$this->uniform, 20000]] as [$category, $amount]) {
            FeeStructure::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->session->id, 'form_id' => $form->id, 'residence_type' => 'all', 'fee_category_id' => $category->id, 'amount' => $amount, 'is_active' => true]);
        }
        $this->bih = $this->pupil('Bih', 1);
        foreach ([[$this->tuition, 100000], [$this->uniform, 20000]] as [$category, $amount]) {
            StudentFee::firstOrCreate(['student_enrollment_id' => $this->bih->id, 'fee_category_id' => $category->id], ['branch_id' => $this->branch->id, 'original_amount' => $amount, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid']);
        }
    }

    private function user(string $name, string $role): User
    {
        $user = User::create(['first_name' => ucfirst($name), 'last_name' => 'Person', 'email' => $name.'@example.test', 'password' => 'password', 'role' => $role, 'is_active' => true]);
        $user->branches()->attach($this->branch->id, ['is_default' => true]);

        return $user;
    }

    private function pupil(string $name, int $n): StudentEnrollment
    {
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS000'.$n, 'first_name' => $name, 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => now()]);

        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->session->id, 'term_id' => $this->term->id, 'class_section_id' => $this->class->id, 'residence_type' => 'day', 'enrollment_date' => now(), 'status' => 'active']);
    }

    private function terms(array $more = []): array
    {
        return $more + ['student_enrollment_id' => $this->bih->id, 'discount_type' => 'percentage', 'value' => 50, 'reason' => 'staff_child',
            'apply_to' => 'all_fees', 'description' => 'Their mother teaches Form 2.'];
    }

    private function asked(array $more = []): FeeDiscountRequest
    {
        $this->actingAs($this->accountant)->post(route('admin.fee-discounts.store'), $this->terms($more))->assertSessionHas('success', fn ($said) => str_contains($said, 'Sent for approval'));

        return FeeDiscountRequest::latest('id')->first();
    }

    private function owed(): float
    {
        return (float) StudentFee::where('student_enrollment_id', $this->bih->id)->sum('balance');
    }

    public function test_the_accountant_asks_and_the_bill_changes_when_the_administrator_approves(): void
    {
        $this->actingAs($this->accountant)->get(route('admin.fee-discounts.create'))->assertOk()->assertSee('Send for approval')->assertDontSee('Yes, apply the discount');
        $request = $this->asked();

        $this->assertSame([120000.0, 0], [$this->owed(), FeeDiscount::count()], 'asking changes nothing');
        $this->get(route('admin.fee-discounts.index'))->assertOk()->assertSee('Waiting for approval')->assertSee('50 % off all fees')->assertSee('Their mother teaches Form 2.')
            ->assertSee('Take back the request')->assertDontSee(route('admin.fee-discounts.requests.approve', $request));
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertForbidden();

        $this->actingAs($this->head)->get(route('admin.fee-discounts.index'))->assertOk()
            ->assertSee('Money Person')->assertSee(format_amount(50000))->assertSee(route('admin.fee-discounts.requests.approve', $request));
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success', fn ($said) => str_contains($said, 'Tuition') && str_contains($said, 'Uniform'));

        $this->assertSame(60000.0, $this->owed());
        $discount = FeeDiscount::sole();
        $this->assertSame([$this->head->id, $discount->id, 'approved'], [$discount->approved_by, $request->fresh()->fee_discount_id, $request->fresh()->status]);

        // Answered a second time, by a page still open elsewhere.
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('error', 'This request has already been approved.');
        $this->post(route('admin.fee-discounts.requests.reject', $request), ['rejection_reason' => 'Changed my mind'])->assertSessionHas('error');
        $this->assertSame([60000.0, 1], [$this->owed(), FeeDiscount::count()]);
    }

    public function test_an_administrator_gives_one_at_once_and_the_accountant_cannot_take_it_away(): void
    {
        $this->get(route('admin.fee-discounts.create'))->assertOk()->assertSee('Yes, apply the discount');
        $this->post(route('admin.fee-discounts.store'), $this->terms(['description' => null]))->assertSessionHas('success');
        $this->assertSame([60000.0, 0], [$this->owed(), FeeDiscountRequest::count()]);

        $this->actingAs($this->accountant)->get(route('admin.fee-discounts.index'))->assertOk()->assertDontSee('Remove this discount?');
        $this->delete(route('admin.fee-discounts.destroy', FeeDiscount::sole()))->assertForbidden();
        $this->actingAs($this->head)->delete(route('admin.fee-discounts.destroy', FeeDiscount::sole()))->assertSessionHas('success');
        $this->assertSame(120000.0, $this->owed());
    }

    public function test_a_request_says_why_and_is_made_once(): void
    {
        $this->actingAs($this->accountant)->post(route('admin.fee-discounts.store'), $this->terms(['description' => null]))->assertSessionHasErrors('description');
        $this->asked();
        $this->post(route('admin.fee-discounts.store'), $this->terms(['value' => 25]))->assertSessionHas('error', fn ($said) => str_contains($said, 'already waiting') && str_contains($said, '50 %'));
        // Off one fee is another question.
        $this->asked(['apply_to' => 'specific_category', 'fee_category_id' => $this->uniform->id]);
        $this->assertSame(2, FeeDiscountRequest::count());
    }

    public function test_a_refusal_is_kept_with_its_reason_and_a_request_can_be_taken_back(): void
    {
        $request = $this->asked();
        $this->actingAs($this->head)->post(route('admin.fee-discounts.requests.reject', $request), ['rejection_reason' => ''])->assertSessionHasErrors('rejection_reason');
        $this->post(route('admin.fee-discounts.requests.reject', $request), ['rejection_reason' => 'Only for permanent staff'])->assertSessionHas('success');
        $this->assertSame([120000.0, 0], [$this->owed(), FeeDiscount::count()]);
        $this->actingAs($this->accountant)->get(route('admin.fee-discounts.index'))->assertOk()->assertSee('Only for permanent staff')->assertDontSee('Waiting for approval');

        $second = $this->asked();
        $this->actingAs($this->head)->delete(route('admin.fee-discounts.requests.withdraw', $second))->assertSessionHas('error');
        $this->actingAs($this->accountant)->delete(route('admin.fee-discounts.requests.withdraw', $second))->assertSessionHas('success');
        $this->assertNull($second->fresh());
        $this->assertSame(1, FeeDiscountRequest::count());
    }

    public function test_money_paid_while_the_request_waits_is_seen_when_it_is_approved(): void
    {
        $request = $this->asked(['discount_type' => 'fixed', 'value' => 30000]);
        $this->actingAs($this->head);
        app(PaymentRecorder::class)->record(['student_enrollment_id' => $this->bih->id, 'amount' => 100000, 'payment_method' => 'cash', 'payment_date' => now()->toDateString()]);

        $this->get(route('admin.fee-discounts.index'))->assertOk()->assertSee('less than the discount')->assertDontSee(route('admin.fee-discounts.requests.approve', $request));
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('error');
        $this->assertSame(['requested', 0, 20000.0], [$request->fresh()->status, FeeDiscount::count(), $this->owed()]);
    }

    public function test_whoever_asks_does_not_approve_unless_they_are_the_head(): void
    {
        $role = Role::create(['name' => 'bursar', 'display_name' => 'Bursar']);
        $role->permissions()->sync(Permission::whereIn('name', ['fee-discount.view', 'fee-discount.create', 'fee-discount.approve'])->pluck('id'));
        [$one, $two] = [$this->user('one', 'bursar'), $this->user('two', 'bursar')];

        // Holding the right to approve does not make one's own request approved.
        $this->actingAs($one)->post(route('admin.fee-discounts.store'), $this->terms())->assertSessionHas('success', fn ($said) => str_contains($said, 'Sent for approval'));
        $request = FeeDiscountRequest::sole();
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('error', 'You asked for this discount: someone else approves it.');
        $this->assertSame(120000.0, $this->owed());

        $this->actingAs($two)->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success');
        $this->assertSame(60000.0, $this->owed());
    }

    public function test_the_roles_hold_the_rights_that_go_with_it(): void
    {
        $names = fn (string $role) => Role::where('name', $role)->sole()->permissions()->pluck('name');
        $this->assertTrue($names('accountant')->contains('fee-discount.create'));
        $this->assertFalse($names('accountant')->contains('fee-discount.approve'));
        $this->assertFalse($names('accountant')->contains('fee-discount.delete'));
        $this->assertTrue($names('admin')->contains('fee-discount.approve'));

        // A school already running gets the same from the update.
        $update = require database_path('migrations/2026_12_25_100000_an_administrator_approves_each_discount.php');
        $before = [$names('accountant')->sort()->values()->all(), $names('admin')->sort()->values()->all()];
        $update->down();
        $this->assertTrue($names('accountant')->contains('fee-discount.delete'));
        $update->up();
        $this->assertSame($before, [$names('accountant')->sort()->values()->all(), $names('admin')->sort()->values()->all()]);
    }

    public function test_a_request_follows_the_pupil_to_the_next_term(): void
    {
        $request = $this->asked();
        $this->actingAs($this->head);
        $next = Term::create(['branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => now()->addMonths(2), 'end_date' => now()->addMonths(4), 'is_current' => false]);
        $place = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $this->bih->student_id, 'academic_session_id' => $this->session->id, 'term_id' => $next->id, 'class_section_id' => $this->class->id, 'residence_type' => 'day', 'enrollment_date' => now(), 'status' => 'active']);

        $this->assertSame($place->id, $request->fresh()->student_enrollment_id);
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success');
        $this->assertSame(60000.0, (float) StudentFee::where('student_enrollment_id', $place->id)->sum('balance'));
    }
}
