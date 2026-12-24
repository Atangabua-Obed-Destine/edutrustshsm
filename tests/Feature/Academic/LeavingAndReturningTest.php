<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\FeeStructure;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentCredit;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Subject;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\ConfigurationHealthService;
use App\Services\FeeAdjustment;
use App\Services\PaymentRecorder;
use App\Services\PaymentReversalService;
use App\Services\PromotionEligibilityService;
use App\Services\StudentCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pupils who leave, and pupils who come back (round 4, review of A5, A9, M1).
 *
 * The year 2025/2026 is ending and next year's places are already made.
 */
class LeavingAndReturningTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private AcademicSession $year;
    private AcademicSession $next;
    /** @var array<int, Term> */
    private array $terms = [];
    private ClassSection $f1;
    private ClassSection $f2;
    private FeeCategory $tuition;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-08-10 09:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'promotion_threshold' => 10.0]);

        foreach (['year' => 2025, 'next' => 2026] as $key => $y) {
            $this->$key = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => $y.'/'.($y + 1), 'start_date' => $y.'-09-01', 'end_date' => ($y + 1).'-07-31', 'status' => $key === 'year' ? 'active' : 'upcoming', 'is_current' => $key === 'year']);
        }
        foreach ([1 => 'First Term', 2 => 'Second Term', 3 => 'Third Term'] as $n => $name) {
            $this->terms[$n] = Term::create(['branch_id' => $this->branch->id, 'term_number' => $n, 'name' => $name, 'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => $n === 3]);
        }
        $this->tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true]);
        $maths = Subject::create(['branch_id' => $this->branch->id, 'name' => 'Mathematics', 'code' => 'MAT', 'is_active' => true]);
        foreach (['f1' => 1, 'f2' => 2] as $key => $n) {
            $form = Form::create(['branch_id' => $this->branch->id, 'name' => "Form $n", 'short_name' => "F$n", 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => $n, 'is_active' => true]);
            $this->$key = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => "Form {$n}A", 'max_students' => 40, 'is_active' => true]);
            DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $maths->id, 'coefficient' => 4, 'type' => 'core']);
            foreach (['year' => 100000, 'next' => 130000] as $of => $amount) {
                FeeStructure::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->$of->id, 'fee_category_id' => $this->tuition->id, 'form_id' => $form->id, 'amount' => $amount + ($n - 1) * 10000]);
            }
        }
    }

    /** A pupil of this year, one enrolment per term, passing. Owes 100 000. */
    private function pupil(string $name, float $average = 14, int $upTo = 3): Student
    {
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS'.str_pad((string) (Student::count() + 1), 4, '0', STR_PAD_LEFT), 'first_name' => $name, 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01']);
        for ($n = 1; $n <= $upTo; $n++) {
            $e = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->terms[$n]->id, 'class_section_id' => $this->f1->id, 'residence_type' => 'day', 'enrollment_date' => '2025-09-01', 'status' => 'active']);
            if ($n < $upTo) {
                $e->update(['status' => 'completed']);
            }
            $e->syncCoreSubjects();
            TermResult::create(['student_enrollment_id' => $e->id, 'term_id' => $this->terms[$n]->id, 'term_average' => $average]);
        }

        return $student;
    }

    private function promote(Student $student): StudentEnrollment
    {
        $this->post(route('admin.promotion.process'), ['decisions' => [['enrollment_id' => $this->row($student)->id, 'action' => 'promote', 'target_class_id' => $this->f2->id]]])->assertSessionMissing('error');

        return $this->row($student, $this->next);
    }

    private function row(Student $student, ?AcademicSession $year = null): ?StudentEnrollment
    {
        return StudentEnrollment::where('student_id', $student->id)->where('academic_session_id', ($year ?? $this->year)->id)->latestOfYear()->first();
    }

    private function fee(Student $student, ?AcademicSession $year = null): ?StudentFee
    {
        return StudentFee::whereHas('enrollment', fn ($q) => $q->where('student_id', $student->id)->where('academic_session_id', ($year ?? $this->year)->id))->first();
    }

    private function pay(Student $student, float $amount, ?StudentFee $on = null): Payment
    {
        return app(PaymentRecorder::class)->record(['student_enrollment_id' => $student->fresh()->payingEnrollment()->id, 'target_fee_id' => $on?->id, 'amount' => $amount, 'payment_method' => 'cash', 'payment_date' => '2026-08-01']);
    }

    private function leaves(Student $student, string $type = 'withdrawn', string $on = '2026-08-10')
    {
        return $this->post(route('admin.students.exit.store', $student), ['type' => $type, 'left_on' => $on, 'reason' => 'Family moved', 'destination_school' => 'GBHS Buea']);
    }

    private function comesBack(Student $student, ?ClassSection $class = null, string $residence = 'day')
    {
        return $this->post(route('admin.students.readmit', $student), ['class_section_id' => ($class ?? $this->f1)->id, 'residence_type' => $residence]);
    }

    private function register(ClassSection $class): array
    {
        return $this->get(route('admin.attendance.index', ['class_section_id' => $class->id, 'date' => now()->toDateString()]))
            ->assertSuccessful()->viewData('enrollments')->map(fn ($e) => $e->student->first_name)->sort()->values()->all();
    }

    // ── A year never started is not owed ────────────────────────────────

    public function test_leaving_in_the_holidays_takes_next_years_fee_off_the_bill(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $this->assertEquals(140000, (float) $this->fee($ann, $this->next)->balance);

        // Said before anything is confirmed.
        $this->get(route('admin.students.exit', $ann))->assertSuccessful()->assertSee('data-billed-ahead', false)
            ->assertSee('2026/2027')->assertSee(format_amount(140000));
        $this->leaves($ann)->assertSessionHas('success', fn ($m) => str_contains($m, 'Tuition 2026/2027') && str_contains($m, format_amount(100000)));

        $this->assertNull($this->fee($ann, $this->next), 'no fee for a year never attended');
        $this->assertSame('withdrawn', $this->row($ann, $this->next)->status);
        $this->assertEquals(100000, (float) $this->fee($ann)->balance, 'this year is still owed');
        $this->assertDatabaseHas('audit_logs', ['action' => 'fee_removed']);

        // The new year opens: on the list for last year's debt and no more.
        $this->year->update(['is_current' => false, 'status' => 'past']);
        $this->next->update(['is_current' => true, 'status' => 'active']);
        $rows = $this->get(route('admin.fee-reports.defaulters'))->assertSuccessful()->viewData('rows');
        $this->assertSame([100000.0], collect($rows)->pluck('balance')->map(fn ($v) => (float) $v)->values()->all());
        $this->assertSame([], $this->register($this->f2));
    }

    public function test_money_paid_early_settles_the_debt_and_the_rest_is_the_familys(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $this->pay($ann, 125000, $this->fee($ann, $this->next));

        $this->get(route('admin.students.exit', $ann))->assertSee(format_amount(125000));
        $this->leaves($ann);

        $this->assertNull($this->fee($ann, $this->next));
        $this->assertEquals(0, (float) $this->fee($ann)->balance, 'this year was still owing 100 000');
        $this->assertEquals(25000, StudentCredit::availableFor($this->row($ann)->id));
        $this->assertEquals(125000, (float) Payment::sum('amount'), 'the receipt is untouched');
    }

    public function test_a_year_that_had_begun_stays_owed(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $this->travelTo('2026-09-20 09:00:00');

        $this->leaves($ann, on: '2026-09-18');

        $this->assertEquals(140000, (float) $this->fee($ann, $this->next)->balance);
        $this->assertSame('withdrawn', $this->row($ann, $this->next)->status);
    }

    public function test_a_fee_that_cannot_come_off_is_named_and_does_not_stop_the_leaving(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        \App\Models\PaymentPlan::create(['branch_id' => $this->branch->id, 'student_fee_id' => $this->fee($ann, $this->next)->id, 'number_of_installments' => 2, 'total_amount' => 140000, 'status' => 'active', 'start_date' => '2026-09-01', 'created_by' => auth()->id()]);

        $this->get(route('admin.students.exit', $ann))->assertSee(__('This one stays on the bill.'));
        $this->leaves($ann)->assertSessionHas('warning', fn ($m) => str_contains($m, 'Tuition 2026/2027'));
        $this->assertSame('withdrawn', $ann->fresh()->status);
        $this->assertNotNull($this->fee($ann, $this->next));
    }

    // ── Off today's lists, still in the year's results ──────────────────

    public function test_a_promoted_pupil_who_leaves_is_off_todays_lists_and_keeps_the_rank(): void
    {
        $ann = $this->pupil('Ann', 16);
        $ben = $this->pupil('Ben', 12);
        $this->promote($ann);
        $this->assertSame(['Ann', 'Ben'], $this->register($this->f1));

        $this->leaves($ann);

        $this->assertSame(['Ben'], $this->register($this->f1));
        $this->assertSame(1, $this->f1->fresh()->student_count);
        $this->assertNull($ann->fresh()->currentEnrollment);
        $this->get(route('admin.students.index'))->assertViewHas('students', fn ($s) => $s->pluck('first_name')->all() === ['Ben']);
        $this->get(route('admin.students.index', ['status' => 'withdrawn']))->assertSee('Ann')->assertSee('Form 2A');

        // The year she finished: decision kept, ranks still of the whole class.
        $this->assertSame('promoted', $this->row($ann)->status);
        app(PromotionEligibilityService::class)->recordAnnualResults($this->f1->id, $this->year->id);
        $this->assertSame([1, 2], [(int) $this->row($ann)->final_rank, (int) $this->row($ben)->final_rank]);

        // Once the year is over its class list is how the year ended.
        $this->year->update(['is_current' => false, 'status' => 'past']);
        $this->next->update(['is_current' => true, 'status' => 'active']);
        $this->assertSame(2, StudentEnrollment::where('class_section_id', $this->f1->id)->onRoll($this->year->id)->count());

        // The decision cannot be undone behind the back of the leaving.
        $this->post(route('admin.promotion.undo', $this->row($ann)), ['reason' => 'Wrong pupil'])->assertSessionHas('error');
        $this->assertSame('promoted', $this->row($ann)->status);
    }

    public function test_a_graduate_is_never_left_in_a_class_of_next_year(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $this->leaves($ann, 'graduated');

        $this->assertSame('withdrawn', $this->row($ann, $this->next)->status);
        $this->assertSame(0, StudentEnrollment::where('class_section_id', $this->f2->id)->onRoll($this->next->id)->count());
    }

    // ── Coming back ─────────────────────────────────────────────────────

    public function test_a_pupil_who_comes_back_is_asked_for_a_class_and_is_on_its_register(): void
    {
        $ann = $this->pupil('Ann');
        $this->pupil('Ben');
        $this->leaves($ann);
        TermResult::query()->update(['marks_changed_at' => null]);

        $this->get(route('admin.students.returning', $ann))->assertSuccessful()->assertSee('Form 1A')->assertSee('2025/2026');
        $this->post(route('admin.students.readmit', $ann))->assertSessionHasErrors(['class_section_id', 'residence_type']);
        $this->assertSame('withdrawn', $ann->fresh()->status, 'nothing happens without a class');

        $this->comesBack($ann)->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'Form 1A'));

        $ann = $ann->fresh();
        $this->assertSame(['active', null, null], [$ann->status, $ann->withdrawal_date, $ann->withdrawal_reason]);
        $this->assertSame(['Ann', 'Ben'], $this->register($this->f1));
        $this->assertSame(3, StudentEnrollment::where('student_id', $ann->id)->count(), 'the same enrolment, opened again');
        $this->assertSame(1, StudentFee::whereHas('enrollment', fn ($q) => $q->where('student_id', $ann->id))->count(), 'the year is not billed twice');
        $this->assertNotNull(TermResult::where('student_enrollment_id', $this->row($ann)->id)->sole()->marks_changed_at, 'the cards of the class are out of date');
    }

    public function test_coming_back_in_a_later_term_opens_that_term(): void
    {
        $ann = $this->pupil('Ann', upTo: 1);
        $this->leaves($ann, on: '2025-12-01');
        $this->assertSame('withdrawn', $this->row($ann)->status);

        $this->comesBack($ann, $this->f1, 'day');

        $now = $this->row($ann);
        $this->assertSame([$this->terms[3]->id, 'active'], [$now->term_id, $now->status]);
        $this->assertSame('completed', StudentEnrollment::where('student_id', $ann->id)->where('term_id', $this->terms[1]->id)->sole()->status, 'the term they sat counts again');
        $this->assertSame(['Mathematics'], $now->studentSubjects->map(fn ($s) => $s->subject->name)->all());
        $this->assertEquals(100000, (float) StudentFee::where('student_enrollment_id', $now->id)->sole()->balance);
    }

    public function test_coming_back_before_the_new_year_gives_next_years_place_and_bill_again(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $this->leaves($ann);

        $this->get(route('admin.students.returning', $ann))->assertSuccessful()->assertSee('2026/2027');
        $this->comesBack($ann, $this->f2);

        $this->assertSame('promoted', $this->row($ann)->status);
        $this->assertSame('active', $this->row($ann, $this->next)->status);
        $this->assertEquals(140000, (float) $this->fee($ann, $this->next)->balance);
        $this->assertSame(['Ann'], $this->register($this->f1), 'still this year\'s pupil');
    }

    public function test_another_class_than_before_leaves_the_bill_to_be_decided(): void
    {
        $ann = $this->pupil('Ann');
        $this->leaves($ann);
        $this->comesBack($ann, $this->f2)->assertRedirect(route('admin.bill-review.edit', $this->row($ann)));

        $this->assertSame($this->f2->id, (int) $this->row($ann)->class_section_id);
        $this->assertNotNull($this->row($ann)->bill_review);
        $this->assertEquals(100000, (float) $this->fee($ann)->net_amount, 'nothing changes by itself');
    }

    public function test_a_full_class_takes_nobody_back(): void
    {
        $ann = $this->pupil('Ann');
        $this->pupil('Ben');
        $this->leaves($ann);
        $this->f1->update(['max_students' => 1]);

        $this->comesBack($ann)->assertSessionHasErrors('class_section_id');
        $this->assertSame('withdrawn', $ann->fresh()->status);
    }

    public function test_an_active_pupil_in_no_class_is_found_and_placed(): void
    {
        $ann = $this->pupil('Ann');
        $ben = $this->pupil('Ben');
        // Brought back before the class was asked for.
        $this->row($ann)->update(['status' => 'withdrawn']);

        $this->get(route('admin.students.index'))->assertSee('data-no-class', false)
            ->assertViewHas('students', fn ($s) => $s->pluck('first_name')->sort()->values()->all() === ['Ann', 'Ben']);
        $this->get(route('admin.students.index', ['class_section_id' => 'none']))->assertViewHas('students', fn ($s) => $s->pluck('first_name')->all() === ['Ann']);
        $this->get(route('admin.students.show', $ann))->assertSee('data-put-in-class', false);
        $this->assertStringContainsString('Ann Pupil', collect(app(ConfigurationHealthService::class)->report()['warnings'])->pluck('message')->implode(' '));
        $this->get(route('admin.students.returning', $ben))->assertNotFound();

        $this->comesBack($ann);
        $this->assertSame(['Ann', 'Ben'], $this->register($this->f1));
    }

    public function test_leaving_is_recorded_on_its_own_screen_only(): void
    {
        $ann = $this->pupil('Ann');
        $form = ['first_name' => 'Ann', 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'emergency_contact_name' => 'Pat', 'emergency_contact_phone' => '677000000'];

        $this->get(route('admin.students.edit', $ann))->assertSuccessful()->assertDontSee('value="expelled"', false);
        $this->put(route('admin.students.update', $ann), $form + ['status' => 'expelled'])->assertSessionHasErrors('status');
        $this->assertSame('active', $ann->fresh()->status);

        // A former pupil's details can still be corrected.
        $this->leaves($ann);
        $this->get(route('admin.students.edit', $ann))->assertSuccessful()->assertSee(route('admin.students.returning', $ann));
        $this->put(route('admin.students.update', $ann), ['first_name' => 'Anne', 'status' => 'active'] + $form)->assertSessionHasErrors('status');
        $this->put(route('admin.students.update', $ann), ['first_name' => 'Anne', 'status' => 'withdrawn'] + $form)->assertSessionHasNoErrors();
        $this->assertSame(['Anne', 'withdrawn'], [$ann->fresh()->first_name, $ann->fresh()->status]);
    }

    // ── Credit, and words on paper ──────────────────────────────────────

    public function test_the_same_credit_cannot_pay_twice(): void
    {
        $ann = $this->pupil('Ann');
        $credit = StudentCredit::create(['student_enrollment_id' => $this->row($ann)->id, 'amount' => 30000, 'used_amount' => 0, 'balance' => 30000, 'source' => 'overpayment']);
        // Somebody else spends it between the look and the write.
        Payment::created(fn (Payment $p) => $p->payment_method === 'student_credit'
            ? StudentCredit::whereKey($credit->id)->update(['used_amount' => 30000, 'balance' => 0]) : null);

        try {
            app(StudentCreditService::class)->apply($this->row($ann));
            $this->fail('the credit was spent twice');
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, Payment::count(), 'no receipt for money that was not there');
        $this->assertEquals(100000, (float) $this->fee($ann)->balance);
    }

    public function test_the_receipt_says_in_advance_for_next_year_and_arrears_for_last(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $early = $this->pay($ann, 40000, $this->fee($ann, $this->next));
        $this->get(route('admin.collect-fees.receipt', $early))->assertSuccessful()
            ->assertSee(__('in advance for :year', ['year' => '2026/2027']))
            ->assertDontSee(__('Arrears :year', ['year' => '2026/2027']));

        $this->year->update(['is_current' => false, 'status' => 'past']);
        $this->next->update(['is_current' => true, 'status' => 'active']);
        $late = $this->pay($ann, 10000, $this->fee($ann));
        $this->get(route('admin.collect-fees.receipt', $late))->assertSee(__('Arrears :year', ['year' => '2025/2026']));
    }

    public function test_the_parent_sees_next_year_apart(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $pat = Guardian::create(['branch_id' => $this->branch->id, 'father_name' => 'Pat', 'emergency_contact_name' => 'Pat', 'emergency_contact_phone' => '677000111', 'email' => 'pat@example.test', 'password' => 'password', 'portal_access' => true]);
        $ann->update(['guardian_id' => $pat->id]);
        $pat->students()->syncWithoutDetaching([$ann->id => ['is_primary' => true, 'can_access_portal' => true]]);

        $this->actingAs($pat->refresh(), 'guardians')->get(route('parent.fees.index', $ann))->assertSuccessful()
            ->assertViewHas('totals', fn ($t) => (float) $t['balance'] === 100000.0)
            ->assertSee(__(':year, not due yet', ['year' => '2026/2027']))->assertSee(format_amount(140000));
    }

    // ── Screens that must stay quick with a full school ─────────────────

    public function test_the_defaulters_and_promotion_screens_do_not_ask_once_per_pupil(): void
    {
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertSuccessful();

            return count(DB::getQueryLog());
        };
        $owing = route('admin.fee-reports.defaulters');
        $promotion = route('admin.promotion.index', ['class_section_id' => $this->f1->id, 'from_session_id' => $this->year->id]);

        $this->promote($this->pupil('Zoe'));
        $this->pupil('Ann');
        $count($owing);
        [$fewOwing, $fewPromotion] = [$count($owing), $count($promotion)];
        foreach (range(1, 6) as $i) {
            $this->promote($this->pupil('Decided'.$i));
            $this->pupil('Waiting'.$i);
        }
        $this->assertLessThanOrEqual($fewOwing + 1, $count($owing), 'defaulters');
        $this->assertLessThanOrEqual($fewPromotion + 1, $count($promotion), 'promotion');
    }

    public function test_a_parent_whose_access_is_withdrawn_is_out_at_once(): void
    {
        $pat = Guardian::create(['branch_id' => $this->branch->id, 'father_name' => 'Pat', 'emergency_contact_name' => 'Pat', 'emergency_contact_phone' => '677000111', 'email' => 'pat@example.test', 'password' => 'password', 'portal_access' => true]);
        $this->actingAs($pat, 'guardians')->get(route('parent.payments.index'))->assertSuccessful();

        $pat->update(['portal_access' => false]);
        foreach (['parent.dashboard', 'parent.payments.index', 'parent.notices.index'] as $page) {
            $this->actingAs($pat, 'guardians')->get(route($page))->assertRedirect(route('parent.login'))->assertSessionHasErrors('email');
        }
    }


    // ── What the review of the first version found (24 Dec) ─────────────

    public function test_next_years_fee_comes_back_with_the_pupil_even_when_a_receipt_on_it_was_reversed(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        app(PaymentReversalService::class)->reverse($this->pay($ann, 20000, $this->fee($ann, $this->next)), 'Typed on the wrong pupil');

        $this->leaves($ann)->assertSessionHas('success', fn ($m) => str_contains($m, 'Tuition 2026/2027: 140 000'));
        $this->assertEquals(0, (float) $this->fee($ann, $this->next)->balance, 'the receipt keeps the row, at nothing');

        $this->comesBack($ann, $this->f2);
        $this->assertEquals(140000, (float) $this->fee($ann, $this->next)->balance);
    }

    public function test_a_pupil_who_comes_back_into_another_class_of_next_year_owes_its_price(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        app(PaymentReversalService::class)->reverse($this->pay($ann, 20000, $this->fee($ann, $this->next)), 'Typed on the wrong pupil');
        $this->leaves($ann);

        $this->comesBack($ann, $this->f1)->assertRedirect(route('admin.students.show', $ann));
        $this->assertEquals(130000, (float) $this->fee($ann, $this->next)->balance);
        $this->assertNull($this->row($ann, $this->next)->bill_review, 'nothing was owed, so there is nothing to decide');
    }

    public function test_credit_used_on_next_year_is_credit_again(): void
    {
        $ann = $this->pupil('Ann');
        $this->pay($ann, 240000);
        $exam = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Exam', 'code' => 'EXA', 'is_active' => true]);
        StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $this->row($ann)->id, 'fee_category_id' => $exam->id, 'original_amount' => 30000, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => 30000, 'paid_amount' => 0, 'balance' => 30000, 'status' => 'unpaid']);
        $this->promote($ann);
        app(StudentCreditService::class)->apply($this->row($ann));
        $this->assertEquals([0, 110000], [StudentCredit::availableFor($this->row($ann)->id), (float) $this->fee($ann, $this->next)->paid_amount]);

        $this->leaves($ann)->assertSessionMissing('warning');

        $this->assertEquals(0, (float) ($this->fee($ann, $this->next)?->net_amount ?? 0));
        $this->assertEquals(110000, StudentCredit::availableFor($this->row($ann)->id), 'what next year had taken is the family\'s again');
        $this->assertEquals(0, (float) StudentFee::where('fee_category_id', $exam->id)->sole()->balance, 'the rest of that receipt stands');
        $this->assertEquals(30000, (float) Payment::where('payment_method', 'student_credit')->where('verification_status', 'verified')->sum('amount'));
        $this->assertEquals(240000, (float) Payment::where('payment_method', 'cash')->sum('amount'));
    }

    public function test_money_that_came_from_credit_can_go_back_to_it_by_hand(): void
    {
        $ann = $this->pupil('Ann');
        $this->pay($ann, 130000);
        $this->promote($ann);
        app(StudentCreditService::class)->apply($this->row($ann));
        $fee = $this->fee($ann, $this->next);

        app(FeeAdjustment::class)->move($fee, null, 20000, 'Keep it for the uniform');

        $this->assertEquals(10000, (float) $fee->fresh()->paid_amount);
        $this->assertEquals(20000, StudentCredit::availableFor($this->row($ann)->id));
    }

    public function test_a_pupil_who_has_left_is_not_enrolled_from_an_old_page(): void
    {
        $ann = $this->pupil('Ann', upTo: 2);
        $this->leaves($ann, on: '2026-04-01');

        $this->post(route('admin.group-enrol.enrol'), ['student_ids' => [$ann->id], 'target_session_id' => $this->year->id, 'target_form_id' => $this->f1->form_id, 'target_section_id' => $this->f1->id, 'target_term_id' => $this->terms[3]->id])
            ->assertSessionMissing('success')->assertSessionHas('warning', fn ($m) => str_contains($m, 'Ann Pupil') && str_contains($m, __('Bring back into a class')));

        $this->assertSame(2, StudentEnrollment::where('student_id', $ann->id)->count());
        $this->assertSame('withdrawn', $this->row($ann)->status);
    }

    public function test_the_form_does_not_guess_why_a_pupil_leaves(): void
    {
        $ann = $this->pupil('Ann');
        $this->get(route('admin.students.exit', $ann))->assertSuccessful()
            ->assertSee(__('Choose why'))->assertDontSee("type: 'graduated'", false)
            // Form 1 is not where anybody graduates.
            ->assertSee(__(':class is not the last class of its level. Someone who leaves from it has usually been withdrawn or transferred.', ['class' => 'Form 1A']));
        $this->post(route('admin.students.exit.store', $ann), ['type' => '', 'left_on' => '2026-08-10'])->assertSessionHasErrors('type');

        $ben = $this->pupil('Ben');
        $this->row($ben)->update(['class_section_id' => $this->f2->id]);
        $this->get(route('admin.students.exit', $ben))->assertDontSee('data-not-last-class', false);
    }

    public function test_the_form_says_what_will_be_owed_after(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $this->pay($ann, 30000, $this->fee($ann, $this->next));

        // 100 000 of this year; the 30 000 paid early on next year goes to it.
        $this->get(route('admin.students.exit', $ann))->assertViewHas('ahead', fn ($places) => $places->sole()['owes_after'] === 70000.0 && $places->sole()['credit_after'] === 0.0)
            ->assertSee(format_amount(70000));
        $this->leaves($ann);
        $this->assertEquals(70000, (float) $this->fee($ann)->balance);
        $this->assertEquals(0, StudentCredit::availableFor($this->row($ann)->id));
    }

    public function test_the_form_says_how_a_year_that_has_begun_comes_off(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $this->travelTo('2026-09-20 09:00:00');

        $this->get(route('admin.students.exit', $ann))->assertSee('data-year-begun', false)
            ->assertSee(__('The fees of :year stay owed, because it began on :date. If they never came to class that year, put their real last day, before that date: the fees then come off.', ['year' => '2026/2027', 'date' => '01/09/2026']));
        $this->leaves($ann, on: '2026-08-25');
        $this->assertNull($this->fee($ann, $this->next));
    }
}
