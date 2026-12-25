<?php

namespace Tests\Feature\Fees;

use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\FeeStructure;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentCredit;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use App\Services\BillReview;
use App\Services\PaymentRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A pupil changes class, stream or residence during the year (round 4, M2 and
 * A10). The bill never followed and nobody was told; the old subjects stayed.
 * Now the change is put before whoever keeps the fees, line by line, and
 * stays on their list until it is decided.
 */
class BillAfterMoveTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private AcademicSession $year;
    /** @var array<int, Term> */
    private array $terms = [];
    private ClassSection $p3;
    private ClassSection $p4;
    private FeeCategory $tuition;
    private FeeCategory $boarding;
    private FeeCategory $transport;
    private Student $bih;
    private StudentEnrollment $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'nursery_primary', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        foreach ([1 => ['First Term', '2026-09-07', '2026-12-18'], 2 => ['Second Term', '2027-01-04', '2027-03-26'], 3 => ['Third Term', '2027-04-12', '2027-06-30']] as $n => [$name, $from, $to]) {
            $this->terms[$n] = Term::create(['branch_id' => $this->branch->id, 'term_number' => $n, 'name' => $name, 'start_date' => $from, 'end_date' => $to, 'is_current' => $n === 1]);
        }
        $this->p3 = $this->classOf('Primary 3', 'P3', 3);
        $this->p4 = $this->classOf('Primary 4', 'P4', 4);

        $this->tuition = $this->category('Tuition', ['is_tuition' => true]);
        $this->boarding = $this->category('Boarding', ['is_boarding' => true]);
        $this->transport = $this->category('Transport');
        $this->price($this->p3, $this->tuition, 60000);
        $this->price($this->p4, $this->tuition, 90000);
        $this->price($this->p3, $this->boarding, 150000);
        $this->price($this->p4, $this->boarding, 150000);

        $batch = Batch::create(['branch_id' => $this->branch->id, 'name' => '2026', 'shortcode' => '26', 'is_active' => true]);
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Pat Parent', 'guardian_phone' => '677000000', 'emergency_contact_name' => 'Pat Parent', 'emergency_contact_phone' => '677000000']);
        $this->bih = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS260001', 'batch_id' => $batch->id, 'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2017-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2026-09-08']);
        $this->place = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $this->bih->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->terms[1]->id, 'class_section_id' => $this->p3->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
    }

    private function classOf(string $name, string $short, int $order): ClassSection
    {
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => $name, 'short_name' => $short, 'level' => 'primary', 'school_level' => 'nursery_primary', 'education_system' => 'english', 'has_streams' => false, 'display_order' => $order, 'is_active' => true]);

        return ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => $short.'A', 'max_students' => 40, 'is_active' => true]);
    }

    private function category(string $name, array $more = []): FeeCategory
    {
        return FeeCategory::create(['branch_id' => $this->branch->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3)), 'is_active' => true] + $more);
    }

    private function price(ClassSection $class, FeeCategory $category, float $amount): void
    {
        FeeStructure::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->year->id, 'fee_category_id' => $category->id, 'form_id' => $class->form_id, 'amount' => $amount]);
    }

    private function edit(array $changes)
    {
        return $this->put(route('admin.students.update', $this->bih), $changes + [
            'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2017-05-15', 'gender' => 'female', 'status' => 'active',
            'emergency_contact_name' => 'Pat Parent', 'emergency_contact_phone' => '677000000',
            'class_section_id' => $this->place->fresh()->class_section_id, 'residence_type' => $this->place->fresh()->residence_type,
        ]);
    }

    private function fee(FeeCategory $category): ?StudentFee
    {
        return StudentFee::where('fee_category_id', $category->id)->whereHas('enrollment', fn ($q) => $q->where('student_id', $this->bih->id))->first();
    }

    private function decide(array $choices, int $fromTerm = 1)
    {
        return $this->put(route('admin.bill-review.update', $this->bih->fresh()->payingEnrollment()), ['from_term' => $fromTerm, 'choice' => $choices, 'reason' => 'Asked for by the parent']);
    }

    private function pay(float $amount, FeeCategory $on): Payment
    {
        return app(PaymentRecorder::class)->record(['student_enrollment_id' => $this->place->id, 'target_fee_id' => $this->fee($on)->id, 'amount' => $amount, 'payment_method' => 'cash', 'payment_date' => '2026-10-01']);
    }

    private function fees(): array
    {
        return StudentFee::with('feeCategory')->get()->mapWithKeys(fn ($f) => [$f->feeCategory->name => (float) $f->net_amount])->sortKeys()->all();
    }

    // ── Telling ─────────────────────────────────────────────────────────

    public function test_a_day_pupil_who_becomes_a_boarder_is_put_before_whoever_keeps_the_fees(): void
    {
        $this->assertSame(['Tuition' => 60000.0], $this->fees());

        $page = $this->edit(['residence_type' => 'boarding'])->assertSessionHasNoErrors()->assertRedirect(route('admin.bill-review.edit', $this->place));
        $this->assertSame(['Tuition' => 60000.0], $this->fees(), 'nothing is billed before somebody decides');

        $this->followRedirects($page)->assertSuccessful()
            ->assertSee('Boarding')->assertSee(format_amount(150000))->assertSee('P3A')->assertDontSee('data-line="Tuition"', false);

        foreach ([route('admin.student-fees', $this->bih), route('admin.assignment-history.index'), route('admin.students.show', $this->bih)] as $url) {
            $this->get($url)->assertSuccessful()->assertSee(route('admin.bill-review.edit', $this->place), false);
        }
        $this->get(route('admin.configuration-health.index'))->assertSuccessful()->assertSee('Bih');
    }

    public function test_somebody_who_may_not_change_fees_is_told_and_the_bill_waits(): void
    {
        $clerk = User::create(['first_name' => 'Rose', 'last_name' => 'Clerk', 'email' => 'rose@example.test', 'password' => 'password', 'role' => 'staff', 'is_active' => true]);
        $clerk->branches()->attach($this->branch->id, ['is_default' => true]);
        $role = Role::firstOrCreate(['name' => 'receptionist'], ['display_name' => 'Receptionist', 'is_system' => true]);
        $role->permissions()->sync(collect(['student.view', 'student.edit'])->map(fn ($name) => Permission::firstOrCreate(['name' => $name], ['group_name' => 'students', 'display_name' => $name])->id));
        $clerk->roles()->attach($role);
        $this->actingAs($clerk);

        $this->edit(['class_section_id' => $this->p4->id])->assertRedirect(route('admin.students.show', $this->bih))
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'bill'));
        $this->get(route('admin.bill-review.edit', $this->place))->assertForbidden();
        $this->assertNotNull($this->place->fresh()->bill_review);
        $this->assertSame(['Tuition' => 60000.0], $this->fees());
    }

    public function test_moving_back_before_a_decision_leaves_nothing_to_decide(): void
    {
        $this->edit(['class_section_id' => $this->p4->id]);
        $this->assertNotNull($this->place->fresh()->bill_review);
        $this->edit(['class_section_id' => $this->p3->id])->assertRedirect(route('admin.students.show', $this->bih));
        $this->assertNull($this->place->fresh()->bill_review);
    }

    // ── Deciding ────────────────────────────────────────────────────────

    public function test_the_new_price_is_applied_with_a_reason(): void
    {
        $this->edit(['class_section_id' => $this->p4->id, 'residence_type' => 'boarding']);
        $this->decide(['tuition' => 'new'])->assertSessionHasErrors('choice');   // every line is answered
        $this->decide([$this->tuition->id => 'new', $this->boarding->id => 'new'])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(['Boarding' => 150000.0, 'Tuition' => 90000.0], $this->fees());
        $this->assertStringContainsString('Asked for by the parent', $this->fee($this->tuition)->notes);
        $this->assertStringContainsString('Asked for by the parent', $this->fee($this->boarding)->notes);
        $this->assertNull($this->place->fresh()->bill_review, 'decided');
        $this->get(route('admin.student-fees', $this->bih))->assertDontSee('bill-review');
    }

    public function test_the_year_is_shared_by_terms(): void
    {
        $this->edit(['class_section_id' => $this->p4->id, 'residence_type' => 'boarding']);
        $this->get(route('admin.bill-review.edit', ['enrollment' => $this->place, 'from_term' => 2]))->assertSuccessful()
            ->assertSee(format_amount(80000))->assertSee(format_amount(100000));

        // One term at 60 000 a year and two at 90 000; two terms of boarding out of three.
        $this->decide([$this->tuition->id => 'share', $this->boarding->id => 'share'], 2)->assertSessionHasNoErrors();
        $this->assertSame(['Boarding' => 100000.0, 'Tuition' => 80000.0], $this->fees());
    }

    public function test_keeping_the_bill_is_a_decision_too(): void
    {
        $this->edit(['class_section_id' => $this->p4->id]);
        $this->decide([$this->tuition->id => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame(['Tuition' => 60000.0], $this->fees());
        $this->assertNull($this->place->fresh()->bill_review);
        $this->assertDatabaseHas('audit_logs', ['action' => 'bill_reviewed', 'model_id' => $this->place->id]);
    }

    public function test_a_boarder_who_becomes_a_day_pupil_keeps_every_franc_paid(): void
    {
        $this->edit(['residence_type' => 'boarding']);
        $this->decide([$this->boarding->id => 'new']);
        $this->pay(100000, $this->boarding);

        $this->edit(['residence_type' => 'day']);
        $this->decide([$this->boarding->id => 'new'])->assertSessionHasNoErrors()->assertSessionMissing('error');

        // 60 000 of the 100 000 pays the tuition, the rest is the family's credit.
        $this->assertSame(['Tuition' => 60000.0], $this->fees());
        $this->assertEquals(0, (float) $this->fee($this->tuition)->balance);
        $this->assertEquals(40000, StudentCredit::availableFor($this->place->id));
    }

    public function test_a_lower_price_keeps_what_was_paid_up_to_it(): void
    {
        $this->edit(['class_section_id' => $this->p4->id]);
        $this->decide([$this->tuition->id => 'new']);
        $this->pay(75000, $this->tuition);
        $this->edit(['class_section_id' => $this->p3->id]);
        $this->decide([$this->tuition->id => 'new'])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $fee = $this->fee($this->tuition);
        $this->assertEquals([60000, 60000, 0], [(float) $fee->net_amount, (float) $fee->paid_amount, (float) $fee->balance]);
        $this->assertEquals(15000, StudentCredit::availableFor($this->place->id));
    }

    public function test_a_percentage_discount_follows_the_new_price(): void
    {
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'percentage', 'value' => 50, 'reason' => 'staff_child', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        $this->assertSame(['Tuition' => 30000.0], $this->fees());
        $this->edit(['class_section_id' => $this->p4->id]);
        $this->decide([$this->tuition->id => 'new'])->assertSessionHasNoErrors();
        $this->assertSame(['Tuition' => 45000.0], $this->fees());
    }

    public function test_a_fee_given_to_one_pupil_is_not_touched(): void
    {
        StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $this->place->id, 'fee_category_id' => $this->transport->id, 'original_amount' => 20000, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => 20000, 'paid_amount' => 0, 'balance' => 20000, 'status' => 'unpaid', 'notes' => 'Bus from Mile 4']);
        $this->edit(['class_section_id' => $this->p4->id]);
        $this->get(route('admin.bill-review.edit', $this->place))->assertDontSee('data-line="Transport"', false);
        $this->decide([$this->tuition->id => 'new']);
        $this->assertSame(['Transport' => 20000.0, 'Tuition' => 90000.0], $this->fees());
    }

    public function test_an_open_question_follows_the_pupil_into_the_next_term(): void
    {
        $this->edit(['residence_type' => 'boarding']);
        $second = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $this->bih->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->terms[2]->id, 'class_section_id' => $this->p3->id, 'residence_type' => 'boarding', 'enrollment_date' => '2027-01-04', 'status' => 'active']);
        $this->place->update(['status' => 'completed']);

        $this->assertSame(['Tuition' => 60000.0], $this->fees(), 'the full boarding fee is not billed behind the question');
        $this->assertNotNull($second->fresh()->bill_review);
        $this->assertNull($this->place->fresh()->bill_review);
        $this->decide([$this->boarding->id => 'share'], 2);
        $this->assertSame(['Boarding' => 100000.0, 'Tuition' => 60000.0], $this->fees());
    }

    public function test_a_new_class_at_the_new_term_is_a_question_too(): void
    {
        $second = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $this->bih->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->terms[2]->id, 'class_section_id' => $this->p4->id, 'residence_type' => 'day', 'enrollment_date' => '2027-01-04', 'status' => 'active']);
        $this->assertNotNull($second->fresh()->bill_review);
        $this->get(route('admin.bill-review.edit', $second))->assertSuccessful()->assertSee('P3A')->assertSee('P4A');
    }

    // ── Subjects (A10) ──────────────────────────────────────────────────

    public function test_the_subjects_follow_the_class(): void
    {
        $subject = fn ($name) => Subject::create(['branch_id' => $this->branch->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3)), 'is_active' => true]);
        [$english, $history, $science] = [$subject('English'), $subject('History'), $subject('Science')];
        $teach = fn ($class, $s, $coefficient) => DB::table('form_subject')->insert(['form_id' => $class->form_id, 'subject_id' => $s->id, 'coefficient' => $coefficient, 'type' => 'core']);
        $teach($this->p3, $english, 5);
        $teach($this->p3, $history, 3);
        $teach($this->p4, $english, 2);
        $teach($this->p4, $science, 4);
        $this->place->syncCoreSubjects();

        $this->edit(['class_section_id' => $this->p4->id])->assertSessionHas('success', fn ($m) => str_contains($m, 'History') && str_contains($m, 'Science'));

        $this->assertSame(['English' => 2.0, 'Science' => 4.0], StudentSubject::with('subject')->where('student_enrollment_id', $this->place->id)->get()
            ->mapWithKeys(fn ($s) => [$s->subject->name => (float) $s->coefficient])->sortKeys()->all());
    }


    public function test_a_subject_left_over_from_an_earlier_move_can_be_seen_and_dropped(): void
    {
        $history = Subject::create(['branch_id' => $this->branch->id, 'name' => 'History', 'code' => 'HIS', 'is_active' => true]);
        StudentSubject::create(['student_enrollment_id' => $this->place->id, 'subject_id' => $history->id, 'coefficient' => 3]);

        $subjects = $this->getJson(route('admin.subject-add-drop.load', $this->bih))->assertSuccessful()->json('enrolled_subjects');
        $this->assertSame(['History', 'left_over'], [$subjects[0]['subject_name'], $subjects[0]['type']]);
        $this->postJson(route('admin.subject-add-drop.drop'), ['enrollment_id' => $this->place->id, 'subject_id' => $history->id])->assertSuccessful();
        $this->assertDatabaseMissing('student_subjects', ['subject_id' => $history->id]);
    }


    // ── What the review of the first version found (24 Dec) ─────────────

    private function halfOffAll(): void
    {
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'percentage', 'value' => 50, 'reason' => 'staff_child', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
    }

    public function test_a_percentage_off_all_fees_is_off_the_fees_billed_later_too(): void
    {
        $this->halfOffAll();

        // Billed from the review of a move,
        $this->edit(['residence_type' => 'boarding']);
        $this->decide([$this->boarding->id => 'new'])->assertSessionHasNoErrors();
        // by a price added to the class,
        $this->price($this->p3, $this->transport, 20000);
        StudentEnrollment::syncFeesForClass($this->p3->id, $this->year->id);
        $this->assertSame(['Boarding' => 75000.0, 'Transport' => 10000.0, 'Tuition' => 30000.0], $this->fees());

        // and by hand.
        $exam = $this->category('Exam');
        $this->post(route('admin.quick-assign.store'), ['student_enrollment_id' => $this->place->id, 'fee_category_id' => $exam->id, 'amount' => 8000, 'due_date' => null, 'notes' => null])
            ->assertSessionHas('success', fn ($m) => str_contains($m, format_amount(4000)));
        $this->assertEquals([8000, 4000, 4000], [(float) $this->fee($exam)->original_amount, (float) $this->fee($exam)->discount_amount, (float) $this->fee($exam)->balance]);
    }

    public function test_a_sum_off_the_fees_of_the_day_is_not_given_again(): void
    {
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'fixed', 'value' => 10000, 'reason' => 'sibling', 'apply_to' => 'all_fees'])->assertSessionHasNoErrors();
        $this->price($this->p3, $this->transport, 20000);
        $this->travel(1)->minutes();
        StudentEnrollment::syncFeesForClass($this->p3->id, $this->year->id);
        $this->assertSame(['Transport' => 20000.0, 'Tuition' => 50000.0], $this->fees());

        // One given for a fee not billed yet waits for it.
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->place->id, 'discount_type' => 'fixed', 'value' => 30000, 'reason' => 'sibling', 'apply_to' => 'specific_category', 'fee_category_id' => $this->boarding->id])->assertSessionHasNoErrors();
        $this->edit(['residence_type' => 'boarding']);
        $this->decide([$this->boarding->id => 'new']);
        $this->assertSame(['Boarding' => 120000.0, 'Transport' => 20000.0, 'Tuition' => 50000.0], $this->fees());
    }

    public function test_a_fee_both_classes_charge_and_nobody_billed_is_asked_about_too(): void
    {
        $this->price($this->p3, $this->transport, 5000);
        $this->price($this->p4, $this->transport, 5000);

        $this->edit(['class_section_id' => $this->p4->id]);
        $this->get(route('admin.bill-review.edit', $this->place))->assertSee('data-line="Transport"', false);
        $this->decide([$this->tuition->id => 'new', $this->transport->id => 'new'])->assertSessionHasNoErrors();
        $this->assertSame(['Transport' => 5000.0, 'Tuition' => 90000.0], $this->fees());
    }

    public function test_the_review_counts_from_the_term_now_running(): void
    {
        // The class was never moved on to the second term; it is running.
        $this->terms[1]->update(['is_current' => false]);
        $this->terms[2]->update(['is_current' => true]);
        $this->edit(['class_section_id' => $this->p4->id]);

        $this->get(route('admin.bill-review.edit', $this->place))->assertViewHas('fromTerm', 2)
            ->assertViewHas('lines', fn ($lines) => $lines->sole()['chosen'] === 'share');
    }

    public function test_the_review_shows_the_bill_before_and_after_and_what_is_owed(): void
    {
        $this->halfOffAll();
        $this->pay(20000, $this->tuition);
        $this->edit(['class_section_id' => $this->p4->id, 'residence_type' => 'boarding']);

        // Half of 60 000 before; half of 90 000 and of 150 000 after.
        $this->get(route('admin.bill-review.edit', $this->place))->assertViewHas('bill', fn ($b) => [$b['before'], $b['owes']] === [30000.0, 10000.0])
            ->assertViewHas('lines', fn ($lines) => $lines[$this->tuition->id]['net'] === ['keep' => 30000.0, 'share' => 45000.0, 'new' => 45000.0]
                && $lines[$this->boarding->id]['net']['new'] === 75000.0)
            ->assertSee('data-bill-after', false)->assertSee(format_amount(120000))->assertSee(format_amount(100000));
    }


    /** Second review: nobody can pay 73 333 francs in coins. */
    public function test_a_year_shared_by_terms_comes_out_in_coins(): void
    {
        $this->assertSame(73325.0, BillReview::share(60000, 80000, 2, collect($this->terms)));
        $this->assertSame(80000.0, BillReview::share(60000, 90000, 2, collect($this->terms)));
        $this->assertSame(66675.0, BillReview::share(60000, 80000, 3, collect($this->terms)));
        // A price that is not in coins itself is left alone.
        $this->assertSame(90010.0, BillReview::share(60000, 90010, 1, collect($this->terms)));
    }

    /** Second review: the discount is for the school fees, not for a broken window. */
    public function test_the_discount_can_be_kept_off_a_charge_added_by_hand(): void
    {
        $this->halfOffAll();
        $window = $this->category('Broken window');
        $this->get(route('admin.quick-assign.create'))->assertOk()->assertSee('name="with_discount"', false);
        $this->post(route('admin.quick-assign.store'), ['student_enrollment_id' => $this->place->id, 'fee_category_id' => $window->id, 'amount' => 10000, 'with_discount' => '0'])
            ->assertSessionHas('success', fn ($m) => ! str_contains($m, 'discount'));
        $this->assertEquals(10000, $this->fee($window)->balance);

        // It stays off when the amount is corrected and when another discount goes.
        app(\App\Services\FeeAdjustment::class)->correctAmount($this->fee($window), 12000, 'The bill of the glazier');
        $this->assertEquals([12000, 0], [(float) $this->fee($window)->net_amount, (float) $this->fee($window)->discount_amount]);
        $this->halfOffAll();
        $this->assertEquals(12000, $this->fee($window)->net_amount);
    }
}
