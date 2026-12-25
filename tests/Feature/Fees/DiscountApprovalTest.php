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
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentCredit;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\FeeDiscounts;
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
        $user = User::create(['first_name' => ucfirst($name), 'last_name' => 'Person', 'email' => $name.'@example.test', 'password' => 'password', 'role' => User::primaryRoleFor([$role]), 'is_active' => true]);
        $user->roles()->syncWithoutDetaching(Role::where('name', $role)->pluck('id'));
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

    /** Last year is over and the next one is current, as in the long holiday: Bih moves up and is billed again. */
    private function nextYear(): StudentEnrollment
    {
        $this->actingAs($this->head);
        $this->session->update(['name' => 'OLD-YEAR', 'start_date' => now()->subMonths(10), 'end_date' => now()->subWeek(), 'is_current' => false, 'status' => 'past']);
        $new = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => 'NEXT-YEAR', 'start_date' => now()->addMonth(), 'end_date' => now()->addMonths(10), 'status' => 'active', 'is_current' => true]);
        foreach ([[$this->tuition, 100000], [$this->uniform, 20000]] as [$category, $amount]) {
            FeeStructure::create(['branch_id' => $this->branch->id, 'academic_session_id' => $new->id, 'form_id' => $this->class->form_id, 'residence_type' => 'all', 'fee_category_id' => $category->id, 'amount' => $amount, 'is_active' => true]);
        }
        $this->bih->update(['status' => 'promoted']);

        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $this->bih->student_id, 'academic_session_id' => $new->id, 'term_id' => $this->term->id, 'class_section_id' => $this->class->id, 'residence_type' => 'day', 'enrollment_date' => now(), 'status' => 'active']);
    }

    /** The waiting list on the page, without the list of discounts given below it. */
    private function waitingCards(): string
    {
        $page = $this->get(route('admin.fee-discounts.index'))->assertOk()->getContent();
        $start = (int) strpos($page, 'Waiting for approval');

        return html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(substr($page, $start, strpos($page, 'Total Discounts') - $start))));
    }

    public function test_a_discount_is_not_given_directly_while_a_request_for_the_pupil_waits(): void
    {
        $request = $this->asked();

        // The pupil got both: the one given at once, then the request approved after it.
        $this->actingAs($this->head)->post(route('admin.fee-discounts.store'), $this->terms(['description' => null]))
            ->assertSessionHas('error', fn ($said) => str_contains($said, 'is waiting (50 % off all fees): approve or refuse it first.'));
        $this->assertSame([120000.0, 0, 'requested'], [$this->owed(), FeeDiscount::count(), $request->fresh()->status]);

        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success');
        $this->assertSame([60000.0, 1], [$this->owed(), FeeDiscount::count()]);
        // Answered, it stands in nobody's way.
        $this->post(route('admin.fee-discounts.store'), $this->terms(['description' => null, 'reason' => 'sibling', 'value' => 10]))->assertSessionHas('success');
        $this->assertSame(2, FeeDiscount::count());
    }

    public function test_the_same_discount_is_not_asked_for_a_second_time(): void
    {
        $request = $this->asked();
        $this->actingAs($this->head)->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success');

        $this->actingAs($this->accountant)->post(route('admin.fee-discounts.store'), $this->terms())
            ->assertSessionHas('error', fn ($said) => str_contains($said, 'already has this discount') && str_contains($said, '50 % off all fees') && str_contains($said, now()->format('d/m/Y')));
        $this->assertSame(0, FeeDiscountRequest::waiting()->count());

        // On the same fees for another reason is another discount: a staff child who also has a sister here.
        $this->asked(['reason' => 'sibling', 'value' => 10]);
        $this->assertSame(1, FeeDiscountRequest::waiting()->count());
    }

    public function test_the_waiting_card_says_what_the_pupil_already_has(): void
    {
        $all = $this->asked();
        $tuition = $this->asked(['apply_to' => 'specific_category', 'fee_category_id' => $this->tuition->id]);
        $this->actingAs($this->head);
        $this->assertStringNotContainsString('Already has', $this->waitingCards());

        // Half off everything is given; half off Tuition as well would leave no tuition to pay.
        $this->post(route('admin.fee-discounts.requests.approve', $all))->assertSessionHas('success');
        $cards = $this->waitingCards();
        $this->assertStringContainsString('50 % off Tuition', $cards);
        $this->assertStringContainsString('Already has: 50 % off all fees', $cards);
        $this->assertStringContainsString(route('admin.fee-discounts.requests.approve', $tuition), $this->get(route('admin.fee-discounts.index'))->getContent(), 'the administrator still decides');
    }

    /**
     * A payment and a discount in the same instant. What the payment read
     * before the discount was committed is kept as it was (MariaDB's
     * snapshot); only the locking read made when the money is put on the fees
     * sees the discount. Two connections cannot be had in a test, so the
     * recorder is called here and not the collection screen.
     */
    private function payWhileADiscountIsGiven(StudentEnrollment $payOn, StudentEnrollment $discountOn): StudentFee
    {
        StudentFee::where('fee_category_id', $this->uniform->id)->delete();
        $given = false;
        Payment::created(function () use (&$given, $discountOn) {
            if (! $given) {
                $given = true;
                app(FeeDiscounts::class)->give($this->terms(['student_enrollment_id' => $discountOn->id]));
            }
        });
        $recorder = new class extends PaymentRecorder
        {
            public ?array $seenFirst = null;

            public function plan(int $enrollmentId, float $amount, ?int $targetFeeId = null, array $explicit = [], bool $lock = false): array
            {
                return $lock ? parent::plan($enrollmentId, $amount, $targetFeeId, $explicit, true)
                    : $this->seenFirst ??= parent::plan($enrollmentId, $amount, $targetFeeId, $explicit);
            }
        };
        $recorder->record(['student_enrollment_id' => $payOn->id, 'amount' => 100000, 'payment_method' => 'cash', 'payment_date' => now()->toDateString(), 'accept_credit' => false]);
        $this->assertTrue($given);

        return StudentFee::where('fee_category_id', $this->tuition->id)->where('student_enrollment_id', $discountOn->id)->sole();
    }

    public function test_a_payment_made_while_a_discount_is_given_keeps_what_is_too_much_as_credit(): void
    {
        $fee = $this->payWhileADiscountIsGiven($this->bih, $this->bih);

        // 100 000 came in for a fee that is 50 000 now: the other 50 000 was written nowhere.
        $this->assertSame([50000.0, 50000.0, 50000.0, 0.0, 'paid'], [(float) $fee->discount_amount, (float) $fee->net_amount, (float) $fee->paid_amount, (float) $fee->balance, $fee->status]);
        $this->assertSame(50000.0, (float) StudentCredit::sum('balance'));
    }

    public function test_arrears_paid_while_last_years_bill_is_discounted_keep_what_is_too_much_as_credit(): void
    {
        $new = $this->nextYear();
        StudentFee::where('student_enrollment_id', $new->id)->delete();

        // The payment holds this year's enrolment; the discount is on last year's, which nothing held.
        $fee = $this->payWhileADiscountIsGiven($new, $this->bih);

        $this->assertSame([$new->id, $this->bih->id], [Payment::sole()->student_enrollment_id, $fee->student_enrollment_id]);
        $this->assertSame([50000.0, 50000.0, 0.0, 'paid'], [(float) $fee->net_amount, (float) $fee->paid_amount, (float) $fee->balance, $fee->status]);
        $this->assertSame(50000.0, (float) StudentCredit::sum('balance'));
    }

    public function test_a_fault_of_the_database_is_never_shown_as_a_refusal(): void
    {
        $request = $this->asked();
        FeeDiscount::creating(function () {
            throw new \Illuminate\Database\QueryException('mysql', 'insert into `fee_discounts` (...) values (?)', [1], new \PDOException("SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'reason' at row 1"));
        });

        config(['app.debug' => false]);   // as on a school's computer

        // It was flashed in red with its SQL, as if the administrator had been refused.
        $this->actingAs($this->head)->post(route('admin.fee-discounts.requests.approve', $request))->assertRedirect();
        $this->assertStringStartsWith('Not saved: ', session('error'));
        $this->assertStringNotContainsString('SQLSTATE', session('error'));
        $this->assertSame(['requested', 0, 120000.0], [$request->fresh()->status, FeeDiscount::count(), $this->owed()]);
    }

    public function test_a_request_approved_after_the_year_changed_names_its_year_and_the_discount_can_be_found(): void
    {
        // Given in the middle of last year to somebody else: last year's business, not on this year's list.
        $ngo = $this->pupil('Ngo', 2);
        FeeDiscount::create($this->terms(['student_enrollment_id' => $ngo->id, 'reason' => 'merit']))->forceFill(['created_at' => now()->subMonths(5)])->save();

        $request = $this->asked();
        $this->assertStringNotContainsString('not this year', $this->waitingCards());
        $new = $this->nextYear();

        $this->assertStringContainsString('Bill of OLD-YEAR, not this year', $this->waitingCards());
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success');
        $this->assertSame([60000.0, 120000.0], [$this->owed(), (float) StudentFee::where('student_enrollment_id', $new->id)->sum('balance')], 'it comes off the bill it was asked for');

        // Given, it was on no list and could not be taken away again.
        $discount = FeeDiscount::where('student_enrollment_id', $this->bih->id)->sole();
        $page = $this->get(route('admin.fee-discounts.index'))->assertOk()->assertSee(route('admin.fee-discounts.destroy', $discount))
            ->assertSee('OLD-YEAR')->assertDontSee('No discounts applied yet.')->assertDontSee('Ngo Pupil');
        $this->assertSame(1, $page->viewData('stats')['total']);
        $this->assertSame(1, $page->viewData('stats')['staff_child']);

        $this->delete(route('admin.fee-discounts.destroy', $discount))->assertSessionHas('success');
        $this->assertSame(120000.0, $this->owed());
    }

    public function test_the_year_changed_before_last_years_last_day_hides_no_discount_either(): void
    {
        $ngo = $this->pupil('Ngo', 2);
        FeeDiscount::create($this->terms(['student_enrollment_id' => $ngo->id, 'reason' => 'merit']))->forceFill(['created_at' => now()->subMonths(5)])->save();
        $request = $this->asked();
        $this->nextYear();
        // The examinations are over and the new year is made current three weeks early.
        $this->session->update(['end_date' => now()->addWeeks(3)]);

        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success');
        $discount = FeeDiscount::where('student_enrollment_id', $this->bih->id)->sole();
        $page = $this->get(route('admin.fee-discounts.index'))->assertOk()->assertSee(route('admin.fee-discounts.destroy', $discount))->assertDontSee('Ngo Pupil');
        $this->assertSame(1, $page->viewData('stats')['total']);
    }

    public function test_a_discount_on_a_fee_the_pupil_does_not_have_says_that_nothing_comes_off(): void
    {
        $boarding = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Boarding', 'code' => 'BOA', 'is_mandatory' => false, 'is_active' => true]);
        $request = $this->asked(['apply_to' => 'specific_category', 'fee_category_id' => $boarding->id, 'discount_type' => 'fixed', 'value' => 30000]);
        $this->assertStringContainsString('Nothing would come off now', session('success'));

        $this->actingAs($this->head);
        $this->assertStringContainsString('Nothing would come off now', $this->waitingCards());
        $this->post(route('admin.fee-discounts.requests.approve', $request))
            ->assertSessionHas('success', fn ($said) => str_starts_with($said, 'The discount is recorded, but nothing comes off now') && str_ends_with($said, 'It will be taken off if the fee is billed later.'));
        $this->assertSame(120000.0, $this->owed());

        // It is kept for the day the fee is billed, so it is not refused.
        FeeStructure::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->session->id, 'form_id' => $this->class->form_id, 'residence_type' => 'all', 'fee_category_id' => $boarding->id, 'amount' => 80000, 'is_active' => true]);
        $this->bih->fresh()->syncFees();
        $fee = StudentFee::where('fee_category_id', $boarding->id)->sole();
        $this->assertSame([30000.0, 50000.0], [(float) $fee->discount_amount, (float) $fee->balance]);

        // A discount that takes something off is announced as before.
        $this->post(route('admin.fee-discounts.store'), $this->terms(['description' => null]))
            ->assertSessionHas('success', fn ($said) => str_starts_with($said, 'Discount applied successfully.') && ! str_contains($said, 'nothing comes off'));
    }

    public function test_the_audit_trail_names_an_approval_of_ones_own_request_in_french(): void
    {
        $request = FeeDiscountRequest::create($this->terms() + ['status' => 'requested', 'requested_by' => $this->head->id]);
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success');

        $this->withSession(['locale' => 'fr'])->get(route('admin.audit-log.index'))->assertOk()->assertSee('Toutes les actions')
            ->assertSee('A approuvé sa propre demande de remise')->assertDontSee('Approved own discount');
        // The same act on a refund (StudentCreditRefundService) had no French either.
        $this->assertSame('A approuvé sa propre demande de remboursement', __('Approved own refund', [], 'fr'));
    }

    public function test_after_the_update_a_role_the_school_made_cannot_take_a_discount_away(): void
    {
        $role = Role::create(['name' => 'bursar', 'display_name' => 'Bursar']);
        $role->permissions()->sync(Permission::whereIn('name', ['fee-discount.view', 'fee-discount.create', 'fee-discount.delete'])->pluck('id'));
        $names = fn (string $name) => Role::where('name', $name)->sole()->permissions()->pluck('name')->filter(fn ($n) => str_starts_with($n, 'fee-discount.'))->sort()->values()->all();

        // As the school was before the update, then the update.
        $update = require database_path('migrations/2026_12_25_100000_an_administrator_approves_each_discount.php');
        $update->down();
        $role->permissions()->syncWithoutDetaching(Permission::where('name', 'fee-discount.delete')->pluck('id'));
        $update->up();

        $this->assertSame(['fee-discount.create', 'fee-discount.view'], $names('bursar'));
        $this->assertNotContains('fee-discount.delete', $names('accountant'));
        $this->assertContains('fee-discount.delete', $names('admin'));
        $this->assertContains('fee-discount.delete', $names('super_admin'));

        $this->post(route('admin.fee-discounts.store'), $this->terms(['description' => null]))->assertSessionHas('success');
        $this->actingAs($this->user('bola', 'bursar'))->delete(route('admin.fee-discounts.destroy', FeeDiscount::sole()))->assertForbidden();
        $this->assertSame([60000.0, 1], [$this->owed(), FeeDiscount::count()]);
    }

    public function test_a_role_that_may_only_approve_reaches_the_page_the_requests_are_on(): void
    {
        $role = Role::create(['name' => 'proprietor', 'display_name' => 'Proprietor']);
        $role->permissions()->sync(Permission::where('name', 'fee-discount.approve')->pluck('id'));
        $request = $this->asked();

        $this->actingAs($this->user('paul', 'proprietor'))->get(route('admin.fee-discounts.index'))->assertOk()
            ->assertSee(route('admin.fee-discounts.requests.approve', $request))->assertDontSee('Ask for a discount')->assertDontSee('Remove this discount?');
        $this->get(route('admin.fee-discounts.create'))->assertForbidden();
        $this->post(route('admin.fee-discounts.requests.approve', $request))->assertSessionHas('success');
        $this->assertSame(60000.0, $this->owed());

        // Whoever holds no right on discounts still does not.
        $this->actingAs($this->user('tom', 'teacher'))->get(route('admin.fee-discounts.index'))->assertForbidden();
    }

    public function test_the_roles_screen_names_the_discount_rights_in_french(): void
    {
        $this->actingAs($this->user('owner', 'super_admin'))->withSession(['locale' => 'fr'])
            ->get(route('admin.roles.edit', Role::where('name', 'accountant')->sole()))->assertOk()
            ->assertSee('>Remise sur les frais</h3>', false)->assertDontSee('>Fee Discount</h3>', false);
    }
}
