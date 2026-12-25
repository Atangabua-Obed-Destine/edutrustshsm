<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\Form;
use App\Models\GradeScale;
use App\Models\Guardian;
use App\Models\Mark;
use App\Models\MarkCorrection;
use App\Models\MarksEntryDeadline;
use App\Models\MarksSubmission;
use App\Models\ResultHold;
use App\Models\SchoolSetting;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\TeacherSubjectAssignment;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\TermResultCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What the school keeps in hand once results leave the teacher, as the
 * reference system has it: who may send report cards to parents and take
 * them back, holding one pupil's card back, correcting a mark after approval
 * without sending the sheet back, and a date after which teachers can no
 * longer enter marks.
 */
class ResultsControlTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private User $teacher;
    private AcademicSession $year;
    private Term $term;
    private ClassSection $section;
    private Subject $maths;
    private Sequence $sequence;
    private StudentEnrollment $ann;
    private StudentEnrollment $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->teacher = User::create(['first_name' => 'Tom', 'last_name' => 'Teacher', 'email' => 'teacher@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);
        $this->teacher->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $this->section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $this->maths = Subject::create(['branch_id' => $this->branch->id, 'name' => 'Maths', 'code' => 'MTH', 'is_active' => true]);
        DB::table('form_subject')->insert(['form_id' => $form->id, 'subject_id' => $this->maths->id, 'coefficient' => 1, 'type' => 'core']);
        $this->sequence = Sequence::create(['branch_id' => $this->branch->id, 'name' => 'First Sequence', 'sequence_number' => 1, 'weight' => 1]);
        DB::table('form_sequence')->insert(['form_id' => $form->id, 'term_id' => $this->term->id, 'sequence_id' => $this->sequence->id]);
        GradeScale::create(['branch_id' => $this->branch->id, 'grade' => 'B', 'min_mark' => 10, 'max_mark' => 20, 'description' => 'Pass', 'display_order' => 1]);
        GradeScale::create(['branch_id' => $this->branch->id, 'grade' => 'D', 'min_mark' => 0, 'max_mark' => 9.99, 'description' => 'Fail', 'display_order' => 2]);

        $this->ann = $this->pupil('Ann', 'TS260001');
        $this->ben = $this->pupil('Ben', 'TS260002');
        TeacherSubjectAssignment::create(['branch_id' => $this->branch->id, 'academic_session_id' => $this->year->id, 'user_id' => $this->teacher->id, 'subject_id' => $this->maths->id, 'class_section_id' => $this->section->id]);
    }

    private function pupil(string $name, string $matricule): StudentEnrollment
    {
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => $matricule, 'first_name' => $name, 'last_name' => 'TEST', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-07']);
        $enrollment = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->year->id, 'term_id' => $this->term->id, 'class_section_id' => $this->section->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
        StudentSubject::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'subject_id' => $this->maths->id, 'coefficient' => 1]);

        return $enrollment;
    }

    /** An approved Maths sheet: Ann 8, Ben 14. */
    private function approvedSheet(string $status = 'approved'): MarksSubmission
    {
        $submission = MarksSubmission::create(['branch_id' => $this->branch->id, 'class_section_id' => $this->section->id, 'academic_session_id' => $this->year->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->sequence->id, 'teacher_id' => $this->teacher->id, 'status' => $status, 'marks_entered' => 2]);
        foreach ([[$this->ann, 8], [$this->ben, 14]] as [$enrollment, $score]) {
            Mark::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->sequence->id, 'score' => $score, 'is_absent' => false, 'status' => $status]);
        }

        return $submission;
    }

    private function cards(): void
    {
        app(TermResultCalculator::class)->persist($this->section, $this->term, $this->year->id);
    }

    private function cardOf(StudentEnrollment $enrollment): TermResult
    {
        return TermResult::where('student_enrollment_id', $enrollment->id)->where('term_id', $this->term->id)->firstOrFail();
    }

    private function parentOf(StudentEnrollment $enrollment): Guardian
    {
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'portal_access' => true, 'emergency_contact_name' => 'Mami', 'emergency_contact_phone' => '677000111']);
        $guardian->students()->attach($enrollment->student_id, ['relationship' => 'Mother', 'is_primary' => true, 'can_access_portal' => true]);

        return $guardian;
    }

    private function classFilter(): array
    {
        return ['class_section_id' => $this->section->id, 'term_id' => $this->term->id, 'academic_session_id' => $this->year->id];
    }

    // ── Publishing ────────────────────────────────────────────────────────

    public function test_a_teacher_cannot_publish_report_cards_to_parents(): void
    {
        $this->approvedSheet();
        $this->cards();

        $this->actingAs($this->teacher)->post(route('admin.report-cards.publish'), $this->classFilter())->assertForbidden();
        $this->assertSame(0, TermResult::where('is_published', true)->count());

        // A teacher who also works the front desk passes the office screens'
        // door, and holds "view report cards" as a teacher. Viewing is not
        // publishing.
        $this->teacher->roles()->attach(\App\Models\Role::where('name', 'receptionist')->value('id'));
        $deskTeacher = User::find($this->teacher->id);
        $this->assertTrue($deskTeacher->holdsRole('receptionist'));
        $this->actingAs($deskTeacher)->post(route('admin.report-cards.publish'), $this->classFilter())->assertForbidden();
        $this->assertSame(0, TermResult::where('is_published', true)->count());

        $this->actingAs($this->admin)->post(route('admin.report-cards.publish'), $this->classFilter())->assertRedirect();
        $this->assertSame(2, TermResult::where('is_published', true)->count());
    }

    public function test_report_cards_are_taken_back_with_a_reason(): void
    {
        $this->approvedSheet();
        $this->cards();
        TermResult::query()->update(['is_published' => true]);

        $this->post(route('admin.report-cards.unpublish'), $this->classFilter())->assertSessionHasErrors('reason');
        $this->assertSame(2, TermResult::where('is_published', true)->count());

        $this->post(route('admin.report-cards.unpublish'), $this->classFilter() + ['reason' => 'Maths marks being re-checked'])->assertRedirect();
        $this->assertSame(0, TermResult::where('is_published', true)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'unpublished', 'model_type' => 'report-cards']);
    }

    // ── Withholding ───────────────────────────────────────────────────────

    public function test_a_withheld_card_is_kept_from_the_parent_until_released(): void
    {
        $this->approvedSheet();
        $this->cards();
        TermResult::query()->update(['is_published' => true]);
        $card = $this->cardOf($this->ann);
        $parent = $this->parentOf($this->ann);

        $this->post(route('admin.report-cards.withhold'), ['term_result_ids' => [$card->id]])->assertSessionHasErrors('reason');
        $this->post(route('admin.report-cards.withhold'), ['term_result_ids' => [$card->id], 'reason' => 'Second-term fees unpaid'])->assertRedirect();
        $hold = ResultHold::sole();
        $this->assertSame($this->admin->id, $hold->held_by);

        // The school still sees it, marked.
        $this->get(route('admin.report-cards.index', ['academic_session_id' => $this->year->id, 'form_id' => $this->section->form_id] + $this->classFilter()))
            ->assertOk()->assertSee('data-withheld', false)->assertSee(__('Release'));

        // The family sees that it exists and is withheld, and no figures.
        $this->actingAs($parent, 'guardians')
            ->get(route('parent.report-cards.index', $this->ann->student_id))
            ->assertOk()->assertSee(__('Withheld by the school'))->assertDontSee(number_format($card->term_average, 2));
        $this->actingAs($parent, 'guardians')
            ->get(route('parent.report-cards.show', [$this->ann->student_id, $card]))
            ->assertForbidden();

        $this->actingAs($this->admin)->post(route('admin.report-cards.release', $hold), ['release_reason' => 'Paid in full'])->assertRedirect();
        $this->assertNotNull($hold->fresh()->released_at);

        $this->actingAs($parent, 'guardians')
            ->get(route('parent.report-cards.show', [$this->ann->student_id, $card]))
            ->assertOk();
    }

    private function bill(StudentEnrollment $enrollment, int $amount, ?string $due, string $code = 'TUI'): \App\Models\StudentFee
    {
        $category = \App\Models\FeeCategory::firstOrCreate(['branch_id' => $this->branch->id, 'code' => $code], ['name' => $code, 'is_active' => true]);
        $fee = new \App\Models\StudentFee(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'fee_category_id' => $category->id, 'original_amount' => $amount, 'due_date' => $due]);
        $fee->recalculate()->save();

        return $fee;
    }

    private function publishedCard(): TermResult
    {
        $this->approvedSheet();
        $this->cards();
        TermResult::query()->update(['is_published' => true]);

        return $this->cardOf($this->ann);
    }

    /** What the family of Ann finds: the page of her cards, and the card itself. */
    private function familyLooks(Guardian $parent, TermResult $card): array
    {
        $list = $this->actingAs($parent, 'guardians')->get(route('parent.report-cards.index', $this->ann->student_id))->assertOk();
        $open = $this->actingAs($parent, 'guardians')->get(route('parent.report-cards.show', [$this->ann->student_id, $card]));

        return [$list, $open];
    }

    /** Each school decides whether a family that owes sees the results (review list, question 7). */
    public function test_results_are_shown_whatever_is_owed_unless_the_school_says_otherwise(): void
    {
        $this->travelTo('2026-12-20');
        $card = $this->publishedCard();
        $this->bill($this->ann, 50000, '2026-10-01');

        [$list, $open] = $this->familyLooks($this->parentOf($this->ann), $card);
        $list->assertSee(number_format($card->term_average, 2))->assertDontSee('data-until-paid', false);
        $open->assertOk();
    }

    public function test_a_school_can_show_results_once_what_is_due_is_paid(): void
    {
        $this->travelTo('2026-12-20');
        $card = $this->publishedCard();
        $fee = $this->bill($this->ann, 50000, '2026-10-01');
        $parent = $this->parentOf($this->ann);
        $this->put(route('admin.settings.group.update', 'results'), ['results_when_owing' => 'never'])->assertSessionHasErrors('results_when_owing');
        $this->put(route('admin.settings.group.update', 'results'), ['results_when_owing' => 'hold'])->assertSessionHasNoErrors();
        $this->get(route('admin.settings.index'))->assertOk()->assertSee('value="hold" class="mt-1" checked', false);

        // The family reads that the card is ready and what is due, and no figures.
        [$list, $open] = $this->familyLooks($parent, $card);
        $list->assertSee('data-until-paid', false)->assertSee(format_currency(50000))->assertDontSee(number_format($card->term_average, 2));
        $open->assertForbidden()->assertSee('once the fees that are due are paid');

        // The office sees whose card waits, and still opens it; a teacher is not told who owes.
        $screen = route('admin.report-cards.index', ['form_id' => $this->section->form_id] + $this->classFilter());
        $this->actingAs($this->admin)->get($screen)->assertOk()->assertSee('data-until-paid', false);
        $this->get(route('admin.report-cards.show', $card))->assertOk();
        $this->actingAs($this->teacher)->get($screen)->assertOk()->assertDontSee('data-until-paid', false);

        // Paid: it opens by itself.
        $fee->paid_amount = 50000;
        $fee->recalculate()->save();
        [$list, $open] = $this->familyLooks($parent, $card);
        $list->assertSee(number_format($card->term_average, 2))->assertDontSee('data-until-paid', false);
        $open->assertOk();
    }

    public function test_only_what_is_already_due_keeps_results_back(): void
    {
        $this->travelTo('2026-12-20');
        $this->publishedCard();
        $kept = fn () => \App\Support\ResultsWhenOwing::keptFor([$this->ann->student_id]);
        $later = $this->bill($this->ann, 30000, '2027-01-15');
        \App\Models\Setting::put(\App\Support\ResultsWhenOwing::SETTING, 'hold', 'results');
        $this->assertSame([], $kept(), 'a part whose day has not come');

        // The same fee in two parts, the first late.
        $later->instalments = [['due' => '2026-10-01', 'amount' => 20000], ['due' => '2027-01-15', 'amount' => 10000]];
        $later->recalculate()->save();
        $this->assertSame([$this->ann->student_id => 20000.0], $kept());

        // Next year's fees, billed early, are no debt yet.
        $next = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2027/2028', 'start_date' => '2027-09-01', 'end_date' => '2028-07-31', 'status' => 'upcoming', 'is_current' => false]);
        $place = $this->ann->replicate()->fill(['academic_session_id' => $next->id]);
        $place->save();
        $this->bill($place, 90000, null);
        $this->assertSame([$this->ann->student_id => 20000.0], $kept());

        // A fee with no day is owed from the day it is billed.
        $this->bill($this->ann, 5000, null, 'EXM');
        $this->assertSame([$this->ann->student_id => 25000.0], $kept());

        // Money of the family the school already holds counts as paid.
        \App\Models\StudentCredit::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $this->ann->id, 'amount' => 25000, 'used_amount' => 0, 'refunded_amount' => 0, 'balance' => 25000, 'source' => 'overpayment']);
        $this->assertSame([], $kept());
    }

    private function holdOn(): void
    {
        $this->put(route('admin.settings.group.update', 'results'), ['results_when_owing' => 'hold'])->assertSessionHasNoErrors();
    }

    /** Ann's bill: tuition of 150,000 in three parts (1 October, 10 January, 1 April) and a PTA levy of 10,000 with no day. */
    private function twoFees(): array
    {
        $tuition = $this->bill($this->ann, 150000, null, 'TUI');
        $tuition->instalments = [['due' => '2026-10-01', 'amount' => 50000], ['due' => '2027-01-10', 'amount' => 50000], ['due' => '2027-04-01', 'amount' => 50000]];
        $tuition->recalculate()->save();

        return [$tuition, $this->bill($this->ann, 10000, null, 'PTA')];
    }

    private function cash(\App\Models\StudentFee $fee, int $amount): void
    {
        $this->actingAs($this->admin)->postJson(route('admin.collect-fees.store-payment'), ['student_fee_id' => $fee->id, 'amount' => $amount, 'payment_method' => 'cash', 'payment_date' => now()->toDateString()])->assertOk();
    }

    /** The cashier's order fills the tuition first: the money on January's part counts for the levy (review, 25 December 2026). */
    public function test_a_family_that_pays_the_amount_shown_on_the_portal_sees_the_report_card(): void
    {
        $this->travelTo('2026-12-20');
        \Illuminate\Support\Facades\Storage::fake('local');
        $card = $this->publishedCard();
        $this->holdOn();
        [$tuition, $pta] = $this->twoFees();
        $parent = $this->parentOf($this->ann);

        [$list, $open] = $this->familyLooks($parent, $card);
        $list->assertSee('data-until-paid', false)->assertSee(format_currency(60000));
        $open->assertForbidden();

        // The family sends exactly that, on no fee in particular, and the office approves it.
        $this->actingAs($parent, 'guardians')->post(route('parent.payments.store'), ['student_id' => $this->ann->student_id, 'fee_id' => '', 'amount' => 60000, 'payment_method' => 'mtn_momo', 'transaction_ref' => 'MP261220.1010.A12345', 'payment_date' => '2026-12-20', 'receipt' => \Illuminate\Http\UploadedFile::fake()->create('r.pdf', 20, 'application/pdf')])
            ->assertSessionHasNoErrors()->assertRedirect(route('parent.payments.index'));
        $this->actingAs($this->admin)->post(route('admin.parent-payments.approve', \App\Models\ParentPaymentSubmission::sole()), [])->assertSessionHas('success');
        $this->assertSame(['60000.00', '0.00'], [$tuition->fresh()->paid_amount, $pta->fresh()->paid_amount], 'the order the money was put in is not changed');

        [$list, $open] = $this->familyLooks($parent, $card);
        $list->assertDontSee('data-until-paid', false)->assertSee(number_format($card->term_average, 2));
        $open->assertOk();
    }

    public function test_cash_for_the_amount_shown_taken_on_one_fee_opens_the_report_card_until_the_next_part_is_late(): void
    {
        $this->travelTo('2026-12-20');
        $card = $this->publishedCard();
        $this->holdOn();
        [$tuition] = $this->twoFees();
        $parent = $this->parentOf($this->ann);
        $kept = fn () => \App\Support\ResultsWhenOwing::keptFor([$this->ann->student_id]);
        $this->assertSame([$this->ann->student_id => 60000.0], $kept());

        $this->cash($tuition, 60000);
        $this->assertSame([], $kept());
        [, $open] = $this->familyLooks($parent, $card);
        $open->assertOk();

        // Money ahead is ahead only until its day: after 10 January the rest of that part and the levy are late.
        $this->travelTo('2027-01-11');
        $this->assertSame([$this->ann->student_id => 50000.0], $kept());
    }

    public function test_a_fee_paid_in_full_before_its_day_counts_for_what_is_due_on_another(): void
    {
        $this->travelTo('2026-12-20');
        $this->publishedCard();
        $this->holdOn();
        $kept = fn () => \App\Support\ResultsWhenOwing::keptFor([$this->ann->student_id]);
        $april = $this->bill($this->ann, 40000, '2027-04-01');
        $this->bill($this->ann, 10000, null, 'PTA');
        $this->assertSame([$this->ann->student_id => 10000.0], $kept());

        $this->cash($april, 40000);
        $this->assertSame('0.00', $april->fresh()->balance);
        $this->assertSame([], $kept());

        // Once its own day has passed it is simply a paid fee, and the levy is still owed.
        $this->travelTo('2027-04-02');
        $this->assertSame([$this->ann->student_id => 10000.0], $kept());
    }

    public function test_paying_a_payment_plan_to_the_end_early_does_not_close_the_report_card(): void
    {
        $this->travelTo('2026-09-20');
        $this->publishedCard();
        $this->holdOn();
        $fee = $this->bill($this->ann, 150000, '2026-10-01');
        $this->bill($this->ann, 10000, null, 'PTA');
        $this->post(route('admin.payment-plans.store'), ['student_fee_id' => $fee->id, 'installments' => [['amount' => 50000, 'due_date' => '2026-10-01'], ['amount' => 50000, 'due_date' => '2027-01-10'], ['amount' => 50000, 'due_date' => '2027-04-01']]])->assertSessionHasNoErrors();
        $kept = fn () => \App\Support\ResultsWhenOwing::keptFor([$this->ann->student_id]);

        $this->travelTo('2026-12-20');
        $this->assertSame([$this->ann->student_id => 60000.0], $kept());
        $this->cash($fee, 140000);
        $this->assertSame('active', $fee->fresh()->paymentPlan->status);
        $this->assertSame([], $kept());

        $this->cash($fee, 10000);
        $this->assertSame('completed', $fee->fresh()->paymentPlan->status);
        $this->assertSame([], $kept(), 'the last instalment, paid before its day, still counts');
    }

    public function test_money_moved_off_a_plan_paid_to_the_end_no_longer_counts_as_ahead(): void
    {
        $this->travelTo('2026-09-20');
        $this->publishedCard();
        $this->holdOn();
        $fee = $this->bill($this->ann, 150000, '2027-04-01');
        $exam = $this->bill($this->ann, 100000, '2026-10-01', 'EXM');
        $this->bill($this->ann, 80000, null, 'PTA');
        $this->post(route('admin.payment-plans.store'), ['student_fee_id' => $fee->id, 'installments' => [['amount' => 50000, 'due_date' => '2026-10-01'], ['amount' => 50000, 'due_date' => '2027-01-10'], ['amount' => 50000, 'due_date' => '2027-04-01']]])->assertSessionHasNoErrors();
        $this->cash($fee, 150000);
        $this->travelTo('2026-12-20');
        $kept = fn () => \App\Support\ResultsWhenOwing::keptFor([$this->ann->student_id]);
        $this->assertSame([$this->ann->student_id => 80000.0], $kept());

        // 100,000 is moved to the examination fee: 150,000 paid in all, 180,000 already due.
        $this->post(route('admin.assignment-history.transfer', $fee), ['target' => $exam->id, 'amount' => 100000, 'reason' => 'Paid on the wrong fee'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['50000.00', '100000.00'], [$fee->fresh()->paid_amount, $exam->fresh()->paid_amount]);
        $this->assertSame([$this->ann->student_id => 30000.0], $kept());
    }

    /** What the plan does not cover is due with the fee itself, not at once. */
    public function test_a_payment_plan_kept_on_time_holds_nothing_back_when_a_discount_is_taken_away(): void
    {
        $this->travelTo('2026-09-20');
        $card = $this->publishedCard();
        $this->holdOn();
        $fee = $this->bill($this->ann, 150000, '2027-04-01');
        $this->post(route('admin.payment-plans.store'), ['student_fee_id' => $fee->id, 'installments' => [['amount' => 50000, 'due_date' => '2026-10-01'], ['amount' => 50000, 'due_date' => '2027-01-10'], ['amount' => 50000, 'due_date' => '2027-04-01']]])->assertSessionHasNoErrors();
        $this->post(route('admin.fee-discounts.store'), ['student_enrollment_id' => $this->ann->id, 'discount_type' => 'fixed', 'value' => 30000, 'reason' => 'merit', 'apply_to' => 'specific_category', 'fee_category_id' => $fee->fee_category_id])->assertSessionHasNoErrors();
        $this->cash($fee, 50000);
        $this->travelTo('2026-12-20');
        $kept = fn () => \App\Support\ResultsWhenOwing::keptFor([$this->ann->student_id]);
        $this->assertSame([], $kept());

        $this->delete(route('admin.fee-discounts.destroy', \App\Models\FeeDiscount::sole()))->assertSessionHas('success');
        $fee->refresh();
        $this->assertSame(['100000.00', '2027-04-01', 0.0], [$fee->balance, $fee->due_date->toDateString(), $fee->lateAmount()]);
        $this->assertSame([], $kept(), 'the 30,000 outside the plan is due on 1 April with the fee');
        [, $open] = $this->familyLooks($this->parentOf($this->ann), $card);
        $open->assertOk();

        // After the fee's own day, it is owed like the rest.
        $this->travelTo('2027-04-02');
        $this->assertSame([$this->ann->student_id => 100000.0], $kept());
    }

    public function test_a_whole_class_is_looked_up_in_as_many_questions_as_one_pupil(): void
    {
        $this->travelTo('2026-12-20');
        \App\Models\Setting::put(\App\Support\ResultsWhenOwing::SETTING, 'hold', 'results');
        foreach ([$this->ann, $this->ben] as $enrollment) {
            $this->bill($enrollment, 50000, '2026-10-01');
            $this->bill($enrollment, 20000, '2027-04-01', 'EXM')->forceFill(['paid_amount' => 20000])->recalculate()->save();
            \App\Models\StudentCredit::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'amount' => 5000, 'used_amount' => 0, 'refunded_amount' => 0, 'balance' => 5000, 'source' => 'overpayment']);
        }
        $asked = function (array $pupils) use (&$kept): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $kept = \App\Support\ResultsWhenOwing::keptFor($pupils);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $asked([$this->ann->student_id]);   // the settings are read once and kept
        $one = $asked([$this->ann->student_id]);
        $this->assertSame([$this->ann->student_id => 25000.0], $kept);
        $this->assertSame($one, $asked([$this->ann->student_id, $this->ben->student_id]));
        $this->assertSame([$this->ann->student_id => 25000.0, $this->ben->student_id => 25000.0], $kept);
    }

    // ── The year-end decision is a result too ─────────────────────────────

    private function decidedToRepeat(): AcademicSession
    {
        $next = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2027/2028', 'start_date' => '2027-09-01', 'end_date' => '2028-07-31', 'status' => 'upcoming', 'is_current' => false]);
        $this->actingAs($this->admin)->post(route('admin.promotion.process'), ['decisions' => [['enrollment_id' => $this->ann->id, 'action' => 'repeat', 'target_class_id' => null]]])->assertSessionHas('success');
        $this->assertSame('repeated', $this->ann->fresh()->status);

        return $next;
    }

    private function childsPage(Guardian $parent)
    {
        return $this->actingAs($parent, 'guardians')->get(route('parent.student.show', $this->ann->student_id))->assertOk();
    }

    public function test_the_childs_page_does_not_tell_the_year_end_decision_while_results_wait_for_the_fees(): void
    {
        $this->travelTo('2027-06-20');
        $card = $this->publishedCard();
        $this->holdOn();
        $fee = $this->bill($this->ann, 50000, '2026-10-01');
        $parent = $this->parentOf($this->ann);
        $this->decidedToRepeat();

        [$list, $open] = $this->familyLooks($parent, $card);
        $list->assertSee('data-until-paid', false);
        $open->assertForbidden();
        $this->childsPage($parent)->assertSee('2026/2027')->assertSee('Form 1A')->assertSee('Enrolled')
            ->assertDontSee('Repeated')->assertDontSee('2027/2028');

        // The office still reads the decision on its own screens.
        $this->actingAs($this->admin)->get(route('admin.promotion.index', ['academic_session_id' => $this->year->id, 'class_section_id' => $this->section->id]))->assertOk()->assertSee('Ann');

        // Paid: the decision is read with the results. The place for the year to come waits for that year.
        $this->cash($fee, 50000);
        $this->childsPage($parent)->assertSee('Repeated')->assertDontSee('2027/2028');
        $this->travelTo('2027-09-01');
        $this->childsPage($parent)->assertSee('Repeated')->assertSee('2027/2028');
    }

    public function test_a_pupil_who_finished_school_is_not_called_graduated_while_results_wait_for_the_fees(): void
    {
        $this->travelTo('2027-06-20');
        $this->publishedCard();
        $this->holdOn();
        $fee = $this->bill($this->ann, 50000, '2026-10-01');
        $parent = $this->parentOf($this->ann);
        AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2027/2028', 'start_date' => '2027-09-01', 'end_date' => '2028-07-31', 'status' => 'upcoming', 'is_current' => false]);
        $this->post(route('admin.promotion.process'), ['decisions' => [['enrollment_id' => $this->ann->id, 'action' => 'graduate', 'target_class_id' => null]]])->assertSessionHas('success');
        $this->assertSame('graduated', $this->ann->student->fresh()->status);

        $this->childsPage($parent)->assertSee('Form 1A')->assertDontSee('Graduated')->assertDontSee('Not enrolled');
        $this->actingAs($parent, 'guardians')->get(route('parent.dashboard'))->assertOk()->assertSee('Form 1A')->assertDontSee('Not enrolled');

        $this->cash($fee, 50000);
        // The card asked for is the last term's: published, the page says it.
        TermResult::query()->update(['term_id' => \App\Models\Term::orderByDesc('term_number')->value('id'), 'is_published' => true]);
        $this->childsPage($parent)->assertSee('Graduated');
    }

    public function test_the_childs_page_does_not_tell_the_year_end_decision_before_the_results_are_published_or_while_a_card_is_withheld(): void
    {
        $this->travelTo('2027-06-20');
        $this->approvedSheet();
        $this->cards();
        $parent = $this->parentOf($this->ann);
        $this->decidedToRepeat();
        $this->childsPage($parent)->assertSee('Enrolled')->assertDontSee('Repeated')->assertDontSee('2027/2028');

        TermResult::query()->update(['is_published' => true]);
        $this->childsPage($parent)->assertSee('Repeated');

        $this->actingAs($this->admin)->post(route('admin.report-cards.withhold'), ['term_result_ids' => [$this->cardOf($this->ann)->id], 'reason' => 'A mark is disputed'])->assertRedirect();
        $this->childsPage($parent)->assertSee('Enrolled')->assertDontSee('Repeated');

        $this->actingAs($this->admin)->post(route('admin.report-cards.release', ResultHold::sole()), ['release_reason' => 'Settled'])->assertRedirect();
        $this->childsPage($parent)->assertSee('Repeated');
    }

    public function test_a_teacher_cannot_withhold_results(): void
    {
        $this->approvedSheet();
        $this->cards();

        $this->actingAs($this->teacher)
            ->post(route('admin.report-cards.withhold'), ['term_result_ids' => [$this->cardOf($this->ann)->id], 'reason' => 'Not allowed'])
            ->assertForbidden();
        $this->assertSame(0, ResultHold::count());
    }

    // ── Correcting one mark ───────────────────────────────────────────────

    public function test_a_mark_is_corrected_after_approval_with_a_reason_and_the_cards_follow(): void
    {
        $submission = $this->approvedSheet('published');
        $this->cards();
        TermResult::query()->update(['is_published' => true]);
        $this->assertEquals(8, (float) $this->cardOf($this->ann)->term_average);

        $this->post(route('admin.marks.correct', $submission), ['enrollment_id' => $this->ann->id, 'score' => 12, 'reason' => 'too short'])
            ->assertSessionHas('error');
        $this->assertSame(0, MarkCorrection::count());

        $this->post(route('admin.marks.correct', $submission), [
            'enrollment_id' => $this->ann->id, 'score' => 12, 'reason' => 'Script re-marked: question 4 had not been added in.',
        ])->assertSessionHas('success');

        $mark = Mark::where('student_enrollment_id', $this->ann->id)->sole();
        $this->assertEquals(12, (float) $mark->score);
        $this->assertSame('B', $mark->grade);
        $this->assertSame('published', $mark->status);
        $this->assertSame('published', $submission->fresh()->status, 'the sheet does not go back to the teacher');
        $this->assertEquals(13, (float) $submission->fresh()->class_average);

        $correction = MarkCorrection::sole();
        $this->assertEquals(8, (float) $correction->old_score);
        $this->assertEquals(12, (float) $correction->new_score);
        $this->assertSame($this->admin->id, $correction->corrected_by);

        $card = $this->cardOf($this->ann);
        $this->assertEquals(12, (float) $card->term_average, 'the report card is recalculated');
        $this->assertTrue((bool) $card->is_published, 'and stays published');

        $this->get(route('admin.marks.index', ['academic_session_id' => $this->year->id, 'form_id' => $this->section->form_id, 'class_section_id' => $this->section->id, 'subject_id' => $this->maths->id, 'term_id' => $this->term->id, 'sequence_id' => $this->sequence->id]))
            ->assertOk()->assertSee('data-corrections', false)->assertSee('question 4 had not been added in');
    }

    public function test_a_draft_sheet_is_not_corrected_this_way_and_a_teacher_cannot_correct(): void
    {
        $submission = $this->approvedSheet('draft');

        $this->post(route('admin.marks.correct', $submission), ['enrollment_id' => $this->ann->id, 'score' => 12, 'reason' => 'Script re-marked properly'])
            ->assertSessionHas('error', __('These marks have not been approved yet. Change them on the sheet itself.'));

        $submission->update(['status' => 'approved']);
        $this->actingAs($this->teacher)
            ->post(route('admin.marks.correct', $submission), ['enrollment_id' => $this->ann->id, 'score' => 12, 'reason' => 'Script re-marked properly'])
            ->assertForbidden();
        $this->assertSame(0, MarkCorrection::count());
    }

    public function test_a_pupil_can_be_corrected_to_absent(): void
    {
        $submission = $this->approvedSheet();

        $this->post(route('admin.marks.correct', $submission), ['enrollment_id' => $this->ben->id, 'is_absent' => '1', 'reason' => 'Was sick that day; another pupil\'s script was entered.'])
            ->assertSessionHas('success');

        $mark = Mark::where('student_enrollment_id', $this->ben->id)->sole();
        $this->assertTrue($mark->is_absent);
        $this->assertNull($mark->score);
        $this->assertSame(2, (int) $submission->fresh()->marks_entered, 'still two entered: one mark, one absence');
    }

    // ── The mark-entry deadline ───────────────────────────────────────────

    public function test_after_the_deadline_a_teacher_cannot_enter_or_submit_but_the_principal_can(): void
    {
        $this->post(route('admin.sequences.deadline', $this->sequence), ['closes_on' => now()->subDay()->toDateString()])->assertRedirect();
        $deadline = MarksEntryDeadline::sole();
        $this->assertSame($this->year->id, $deadline->academic_session_id);

        $marks = ['class_section_id' => $this->section->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->sequence->id,
            'marks' => [['enrollment_id' => $this->ann->id, 'score' => 11]]];

        $this->actingAs($this->teacher)->post(route('admin.marks.save'), $marks)
            ->assertSessionHas('error', fn ($m) => str_contains($m, __('Ask the principal or deputy to enter these marks or to move the deadline.')));
        $this->assertSame(0, Mark::count());

        $this->actingAs($this->admin)->post(route('admin.marks.save'), $marks)->assertSessionHas('success');
        $this->assertSame(1, Mark::count());

        $submission = MarksSubmission::sole();
        $this->actingAs($this->teacher)->post(route('admin.marks.submit', $submission))->assertSessionHas('error');
        $this->assertSame('draft', $submission->fresh()->status);
    }

    public function test_the_deadline_day_itself_is_still_open_and_a_cleared_deadline_closes_nothing(): void
    {
        $this->post(route('admin.sequences.deadline', $this->sequence), ['closes_on' => now()->toDateString()]);
        $marks = ['class_section_id' => $this->section->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->sequence->id,
            'marks' => [['enrollment_id' => $this->ann->id, 'score' => 11]]];

        $this->actingAs($this->teacher)->post(route('admin.marks.save'), $marks)->assertSessionHas('success');

        $this->actingAs($this->admin)->post(route('admin.sequences.deadline', $this->sequence), ['closes_on' => ''])->assertRedirect();
        $this->assertSame(0, MarksEntryDeadline::count());
    }

    public function test_a_teacher_cannot_move_the_deadline(): void
    {
        $this->actingAs($this->teacher)
            ->post(route('admin.sequences.deadline', $this->sequence), ['closes_on' => '2030-01-01'])
            ->assertForbidden();
    }

    public function test_the_new_permissions_reach_admins_but_not_teachers(): void
    {
        $admin = User::create(['first_name' => 'Deputy', 'last_name' => 'Head', 'email' => 'deputy@example.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);

        foreach (['results-control.withhold', 'results-control.correct', 'results-control.deadline'] as $permission) {
            $this->assertTrue($admin->can($permission), $permission);
            $this->assertFalse($this->teacher->can($permission), $permission);
        }
    }

    /** A mark changed after the results were calculated: publishing waits for a recalculation (paxhitestbed round 4, U8). */
    public function test_results_older_than_the_marks_are_not_published(): void
    {
        $this->approvedSheet();
        $this->cards();

        $this->travel(2)->hours();
        Mark::where('student_enrollment_id', $this->ann->id)->update(['score' => 16, 'updated_at' => now()]);

        $this->post(route('admin.report-cards.publish'), $this->classFilter())
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'after these results were calculated'));
        $this->assertSame(0, TermResult::where('is_published', true)->count());

        $this->travel(1)->minutes();
        $this->cards();   // Generate again
        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('success');
        $this->assertEquals(16, (float) $this->cardOf($this->ann)->term_average);
        $this->assertTrue((bool) $this->cardOf($this->ann)->is_published);
    }

    /** "Publish All" says which year it publishes: on last year's screen it published this year's cards (U8). */
    public function test_publish_all_carries_the_year_on_screen(): void
    {
        $this->approvedSheet();
        $this->cards();

        $html = $this->get(route('admin.report-cards.index', ['academic_session_id' => $this->year->id, 'form_id' => $this->section->form_id,
            'class_section_id' => $this->section->id, 'term_id' => $this->term->id]))
            ->assertOk()->assertSee('Publish All')->getContent();

        // Every form that publishes names the year it publishes.
        preg_match_all('#<form[^>]*action="'.preg_quote(route('admin.report-cards.publish'), '#').'"[^>]*>(.*?)</form>#s', $html, $forms);
        $this->assertNotEmpty($forms[1], 'a publish form is on the page');
        foreach ($forms[1] as $form) {
            $this->assertStringContainsString('name="academic_session_id" value="'.$this->year->id.'"', $form);
        }
    }

    /** Remarks saved after Generate move updated_at; they do not make old averages fresh (paxhitestbed round 4, R1). */
    public function test_remarks_saved_after_a_mark_change_do_not_let_old_averages_out(): void
    {
        $this->approvedSheet();
        $this->cards();
        $this->travel(1)->hours();
        Mark::where('student_enrollment_id', $this->ann->id)->update(['score' => 16, 'updated_at' => now()]);
        $this->travel(1)->hours();
        foreach (TermResult::all() as $card) {
            $card->update(['class_teacher_remark' => 'Works hard.']);   // the class teacher's remarks, for everybody
        }

        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('error', fn ($m) => str_contains($m, 'after these results were calculated'));
        $this->assertSame(0, TermResult::where('is_published', true)->count());
    }

    /** Published, a mark changed, cards taken back: republishing waits for Generate (R1). */
    public function test_cards_taken_back_after_a_mark_change_are_not_republished_stale(): void
    {
        $this->approvedSheet();
        $this->cards();
        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('success');
        $this->travel(1)->hours();
        Mark::where('student_enrollment_id', $this->ann->id)->update(['score' => 16, 'updated_at' => now()]);
        $this->travel(1)->hours();
        $this->post(route('admin.report-cards.unpublish'), $this->classFilter() + ['reason' => 'A mark was wrong'])->assertSessionHas('success');

        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('error');
        $this->assertSame(0, TermResult::where('is_published', true)->count());
    }

    /** Results from before calculated_at existed are "not known": generate again (R1). */
    public function test_results_with_no_calculation_time_are_generated_again_first(): void
    {
        $this->approvedSheet();
        $this->cards();
        TermResult::query()->update(['calculated_at' => null]);

        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('error', fn ($m) => str_contains($m, 'Generate again'));
        $this->cards();
        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('success');
    }

    // ── Cards out of date (round 4, A1/A2) ────────────────────────────────

    private function englishSheet(string $status, array $scores): MarksSubmission
    {
        $english = Subject::create(['branch_id' => $this->branch->id, 'name' => 'English', 'code' => 'ENG', 'is_active' => true]);
        DB::table('form_subject')->insert(['form_id' => $this->section->form_id, 'subject_id' => $english->id, 'coefficient' => 1, 'type' => 'core']);
        $submission = MarksSubmission::create(['branch_id' => $this->branch->id, 'class_section_id' => $this->section->id, 'academic_session_id' => $this->year->id, 'subject_id' => $english->id, 'sequence_id' => $this->sequence->id, 'teacher_id' => $this->teacher->id, 'status' => $status, 'marks_entered' => 2]);
        foreach ([[$this->ann, $scores[0]], [$this->ben, $scores[1]]] as [$enrollment, $score]) {
            StudentSubject::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'subject_id' => $english->id, 'coefficient' => 1]);
            Mark::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'subject_id' => $english->id, 'sequence_id' => $this->sequence->id, 'score' => $score, 'is_absent' => false, 'status' => $status]);
        }

        return $submission;
    }

    /** Returning a subject after the cards were calculated marks them out of date; publish names why; generating again clears it. */
    public function test_returning_a_subject_marks_the_cards_out_of_date_until_generated_again(): void
    {
        $maths = $this->approvedSheet();
        $this->cards();
        app(\App\Services\MarksWorkflowService::class)->apply($maths, 'returned', 'Question 3 was marked out of 5, not 4.');

        $this->assertNotNull($this->cardOf($this->ann)->marks_changed_at);
        $this->post(route('admin.report-cards.publish'), $this->classFilter())
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Maths marks returned'));
        $this->assertSame(0, TermResult::where('is_published', true)->count());

        app(\App\Services\MarksWorkflowService::class)->apply($maths->fresh(), 'submitted');
        app(\App\Services\MarksWorkflowService::class)->apply($maths->fresh(), 'approved');
        $this->cards();
        $this->assertNull($this->cardOf($this->ann)->marks_changed_at, 'calculated again: up to date');
        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('success');
    }

    /** Changing the sequences of a term, or a pupil's subjects, marks the cards concerned out of date. */
    public function test_sequence_set_up_and_subject_changes_mark_cards_out_of_date(): void
    {
        $this->approvedSheet();
        $this->cards();
        $second = Sequence::create(['branch_id' => $this->branch->id, 'name' => 'Second Sequence', 'sequence_number' => 2, 'weight' => 1]);

        // Saving the same sequences again changes nothing.
        $this->postJson(route('admin.sequence-enrollments.save', $this->section->form_id), ['term_id' => $this->term->id, 'assignments' => [['sequence_id' => $this->sequence->id]]])->assertOk();
        $this->assertNull($this->cardOf($this->ann)->marks_changed_at);

        $this->postJson(route('admin.sequence-enrollments.save', $this->section->form_id), ['term_id' => $this->term->id, 'assignments' => [['sequence_id' => $this->sequence->id], ['sequence_id' => $second->id]]])->assertOk();
        $this->assertStringContainsString('Sequences of First Term changed', $this->cardOf($this->ann)->marks_changed_reason);
        $this->assertNotNull($this->cardOf($this->ben)->marks_changed_at);

        $this->cards();
        $art = Subject::create(['branch_id' => $this->branch->id, 'name' => 'Art', 'code' => 'ART', 'is_active' => true]);
        DB::table('form_subject')->insert(['form_id' => $this->section->form_id, 'subject_id' => $art->id, 'coefficient' => 1, 'type' => 'elective']);
        $this->postJson(route('admin.subject-add-drop.add'), ['enrollment_id' => $this->ann->id, 'subject_id' => $art->id])->assertOk();
        $this->assertStringContainsString('Art added', $this->cardOf($this->ann)->marks_changed_reason);
        $this->assertNull($this->cardOf($this->ben)->marks_changed_at, 'only that pupil');
    }

    /** English taken back from a published class, then a Maths mark corrected: refused, the cards keep English (A2). */
    public function test_a_correction_is_refused_while_another_subject_of_the_class_is_back_with_the_teacher(): void
    {
        $maths = $this->approvedSheet('published');
        $english = $this->englishSheet('published', [16, 10]);
        $this->cards();
        TermResult::query()->update(['is_published' => true]);
        $withEnglish = (float) $this->cardOf($this->ben)->term_average;

        $this->post(route('admin.exam-publishing.unpublish-subject'), ['submission_id' => $english->id])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'out of date'));
        app(\App\Services\MarksWorkflowService::class)->apply($english->fresh(), 'returned', 'Two scripts not counted.');

        $this->post(route('admin.marks.correct', $maths), ['enrollment_id' => $this->ann->id, 'score' => 12, 'reason' => 'Script re-marked: question 4 had not been added in.'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'English (First Sequence, returned)'));
        $this->assertSame(0, MarkCorrection::count());
        $this->assertEquals($withEnglish, (float) $this->cardOf($this->ben)->term_average, 'the published cards still count English');
    }

    /** Before the cards go out, a correction goes through: the averages wait for the other subject. */
    public function test_an_unpublished_class_can_be_corrected_while_another_subject_is_out(): void
    {
        $maths = $this->approvedSheet();
        $english = $this->englishSheet('approved', [16, 10]);
        $this->cards();
        $average = (float) $this->cardOf($this->ann)->term_average;
        app(\App\Services\MarksWorkflowService::class)->apply($english, 'returned', 'Two scripts not counted.');

        $this->post(route('admin.marks.correct', $maths), ['enrollment_id' => $this->ann->id, 'score' => 12, 'reason' => 'Script re-marked: question 4 had not been added in.'])
            ->assertSessionHas('success')
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'English (First Sequence, returned)'));
        $this->assertEquals(12, (float) Mark::where('student_enrollment_id', $this->ann->id)->where('subject_id', $this->maths->id)->sole()->score);
        $this->assertEquals($average, (float) $this->cardOf($this->ann)->term_average, 'not recalculated without English');
        $this->assertStringContainsString('Maths mark corrected', $this->cardOf($this->ann)->marks_changed_reason);
        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('error');
    }

    /** A pupil gone after the calculation: every rank is of another class. Their old card must not hold the class back. */
    public function test_a_pupil_who_leaves_or_changes_class_marks_the_cards_out_of_date(): void
    {
        $this->approvedSheet();
        $this->cards();
        app(\App\Services\StudentExitService::class)->record($this->ben->student, 'withdrawn', '2026-12-01', 'Moved town');

        $this->assertStringContainsString('left the class', $this->cardOf($this->ann)->marks_changed_reason);
        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('error', fn ($m) => str_contains($m, 'left the class'));
        $this->cards();
        $this->assertSame(1, (int) $this->cardOf($this->ann)->class_rank);
        $this->post(route('admin.report-cards.publish'), $this->classFilter())->assertSessionHas('success');
        $this->assertFalse((bool) $this->cardOf($this->ben)->is_published, 'worked out for a class he is no longer in');
    }

    public function test_a_class_change_marks_both_classes_but_not_cards_already_published(): void
    {
        $other = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->section->form_id, 'section' => 'B', 'name' => 'Form 1B', 'max_students' => 40, 'is_active' => true]);
        $this->approvedSheet();
        $this->cards();
        $form = ['first_name' => 'Ben', 'last_name' => 'TEST', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'status' => 'active', 'emergency_contact_name' => 'Mami', 'emergency_contact_phone' => '677000111', 'residence_type' => 'day'];
        $this->put(route('admin.students.update', $this->ben->student_id), $form + ['class_section_id' => $other->id])->assertSessionHasNoErrors();
        $this->assertStringContainsString('changed class', $this->cardOf($this->ann)->marks_changed_reason);
        $this->assertStringContainsString('changed class', $this->cardOf($this->ben)->marks_changed_reason);

        $this->cards();
        TermResult::where('student_enrollment_id', $this->ann->id)->update(['is_published' => true]);
        $this->put(route('admin.students.update', $this->ben->student_id), $form + ['class_section_id' => $this->section->id])->assertSessionHasNoErrors();
        $this->assertNull($this->cardOf($this->ann)->marks_changed_at, 'what the parents were told stands');
    }


    /** Dropped, calculated again, and still printed with its old mark (round 4, A12). */
    public function test_a_dropped_subject_leaves_the_card(): void
    {
        $this->approvedSheet();
        $this->cards();
        $this->assertSame(1, $this->cardOf($this->ann)->subjectResults()->where('subject_id', $this->maths->id)->count());

        \App\Models\StudentSubject::where('student_enrollment_id', $this->ann->id)->where('subject_id', $this->maths->id)->delete();
        $this->cards();
        $this->assertSame(0, $this->cardOf($this->ann)->subjectResults()->where('subject_id', $this->maths->id)->count());
        $this->assertSame(1, $this->cardOf($this->ben)->subjectResults()->where('subject_id', $this->maths->id)->count());
    }

    // ── How finely marks are entered: each school decides (24 December 2026)

    private function sheet(array $scores): array
    {
        return ['class_section_id' => $this->section->id, 'subject_id' => $this->maths->id, 'sequence_id' => $this->sequence->id,
            'marks' => collect($scores)->map(fn ($score, $id) => ['enrollment_id' => $id, 'score' => $score])->all()];
    }

    private function scoreOf(StudentEnrollment $enrollment): ?string
    {
        $score = Mark::where('student_enrollment_id', $enrollment->id)->where('subject_id', $this->maths->id)->value('score');

        return $score === null ? null : rtrim(rtrim((string) $score, '0'), '.');
    }

    private function marksPage()
    {
        return $this->get(route('admin.marks.index', ['academic_session_id' => $this->year->id, 'form_id' => $this->section->form_id, 'class_section_id' => $this->section->id, 'subject_id' => $this->maths->id, 'term_id' => $this->term->id, 'sequence_id' => $this->sequence->id]));
    }

    public function test_a_school_that_has_not_chosen_takes_any_mark_with_two_decimals(): void
    {
        $this->assertSame('0.01', \App\Support\MarkStep::current());
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 12.37, $this->ben->id => 9.5]))->assertSessionHas('success', 'Marks saved successfully.');
        $this->assertSame(['12.37', '9.5'], [$this->scoreOf($this->ann), $this->scoreOf($this->ben)]);
        $this->marksPage()->assertOk()->assertSee('step="0.01"', false)->assertDontSee('step="any"', false);
        $this->get(route('admin.settings.index'))->assertOk()->assertSee('How marks are entered')->assertSee('Halves');
    }

    public function test_a_mark_that_does_not_fit_the_schools_choice_is_named_and_the_others_are_saved(): void
    {
        $this->put(route('admin.settings.group.update', 'marks'), ['marks_step' => '7'])->assertSessionHasErrors('marks_step');
        $this->put(route('admin.settings.group.update', 'marks'), ['marks_step' => '0.5'])->assertSessionHas('success');
        \App\Models\Setting::forget();
        \App\Models\Setting::forget($this->branch->id);

        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 12.3, $this->ben->id => 9.5]))
            ->assertSessionHas('error', fn ($said) => str_contains($said, 'Ann TEST 12.3') && str_contains($said, 'Halves (12, 12.5, 13)') && ! str_contains($said, 'Ben'))
            ->assertSessionHas('success', 'The other marks are saved.');
        $this->assertSame([null, '9.5'], [$this->scoreOf($this->ann), $this->scoreOf($this->ben)]);

        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 12.5, $this->ben->id => 9.5]))->assertSessionHas('success', 'Marks saved successfully.');
        $this->assertSame('12.5', $this->scoreOf($this->ann));
        $this->marksPage()->assertOk()->assertSee('step="0.5"', false)->assertDontSee('step="0.01"', false)->assertDontSee('step="any"', false);

        foreach (['1' => [[12, 0, 20], [12.5, 0.25]], '0.25' => [[12.25, 12.75, 13], [12.3, 12.1]], '0.01' => [[12.37, 0.01], [12.375]]] as $step => [$taken, $refused]) {
            foreach ($taken as $mark) {
                $this->assertTrue(\App\Support\MarkStep::fits($mark, (string) $step), $mark.' with a step of '.$step);
            }
            foreach ($refused as $mark) {
                $this->assertFalse(\App\Support\MarkStep::fits($mark, (string) $step), $mark.' with a step of '.$step);
            }
        }
    }

    public function test_a_mark_saved_before_the_choice_stays_and_does_not_block_the_sheet(): void
    {
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 12.37, $this->ben->id => 9]))->assertSessionHas('success');
        \App\Models\Setting::put(\App\Support\MarkStep::SETTING, '1', 'marks', 'string');

        // Ann's box keeps its old mark and lets the form through; Ben's is changed.
        $this->marksPage()->assertOk()->assertSee('value="12.37"', false)->assertSee('step="0.01"', false)->assertSee('step="1"', false);
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 12.37, $this->ben->id => 10]))->assertSessionHas('success', 'Marks saved successfully.');
        $this->assertSame(['12.37', '10'], [$this->scoreOf($this->ann), $this->scoreOf($this->ben)]);

        // Touched, it has to fit.
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 12.5, $this->ben->id => 10]))->assertSessionHas('error');
        $this->assertSame('12.37', $this->scoreOf($this->ann));
    }

    public function test_a_correction_after_approval_follows_the_same_choice(): void
    {
        \App\Models\Setting::put(\App\Support\MarkStep::SETTING, '0.25', 'marks', 'string');
        $submission = $this->approvedSheet();

        $this->post(route('admin.marks.correct', $submission), ['enrollment_id' => $this->ann->id, 'score' => 12.3, 'reason' => 'Script re-marked properly'])
            ->assertSessionHas('error', fn ($said) => str_contains($said, '12.3') && str_contains($said, 'Quarters'));
        $this->assertSame([0, '8'], [MarkCorrection::count(), $this->scoreOf($this->ann)]);

        $this->post(route('admin.marks.correct', $submission), ['enrollment_id' => $this->ann->id, 'score' => 12.25, 'reason' => 'Script re-marked properly'])->assertSessionHas('success');
        $this->assertSame('12.25', $this->scoreOf($this->ann));
    }

    private function marksPageUrl(): string
    {
        return route('admin.marks.index', ['academic_session_id' => $this->year->id, 'form_id' => $this->section->form_id, 'class_section_id' => $this->section->id, 'subject_id' => $this->maths->id, 'term_id' => $this->term->id, 'sequence_id' => $this->sequence->id]);
    }

    public function test_a_mark_with_a_third_decimal_is_named_and_the_others_are_saved(): void
    {
        // The box itself stops at two decimals.
        $this->marksPage()->assertOk()->assertSee('step="0.01"', false)->assertDontSee('step="any"', false);

        $this->from($this->marksPageUrl())->post(route('admin.marks.save'), $this->sheet([$this->ann->id => '13.333', $this->ben->id => '9.5']))
            ->assertRedirect($this->marksPageUrl())->assertSessionHasNoErrors()
            ->assertSessionHas('error', fn ($said) => str_contains($said, 'Ann TEST 13.333') && str_contains($said, 'Any mark with up to two decimals') && ! str_contains($said, 'Ben'))
            ->assertSessionHas('success', 'The other marks are saved.');
        $this->assertSame([null, '9.5'], [$this->scoreOf($this->ann), $this->scoreOf($this->ben)]);
        $this->marksPage()->assertOk()->assertSee('value="9.5"', false);

        // Typed over the same mark already saved, it is still not taken for it.
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => '13.33', $this->ben->id => '9.5']))->assertSessionHas('success', 'Marks saved successfully.');
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => '13.333', $this->ben->id => '9.5']))
            ->assertSessionHas('error', fn ($said) => str_contains($said, 'Ann TEST 13.333'));
        $this->assertSame('13.33', $this->scoreOf($this->ann));
    }

    public function test_a_third_decimal_over_a_mark_saved_before_the_choice_does_not_lose_the_sheet(): void
    {
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 12.37]))->assertSessionHas('success');
        $this->put(route('admin.settings.group.update', 'marks'), ['marks_step' => '0.5'])->assertSessionHas('success');

        // Ann's box keeps its old mark and takes two decimals, never more; Ben's takes halves.
        $html = $this->marksPage()->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="score-'.$this->ann->id.'"\s+value="12.37"\s+min="0" max="20" step="0.01"/', $html);
        $this->assertMatchesRegularExpression('/id="score-'.$this->ben->id.'"\s+value=""\s+min="0" max="20" step="0.5"/', $html);

        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => '13.333', $this->ben->id => '9.5']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('error', fn ($said) => str_contains($said, 'Ann TEST 13.333') && str_contains($said, 'Halves'))
            ->assertSessionHas('success', 'The other marks are saved.');
        $this->assertSame(['12.37', '9.5'], [$this->scoreOf($this->ann), $this->scoreOf($this->ben)]);
    }

    public function test_an_old_mark_the_teacher_did_not_touch_is_passed_over_when_a_colleague_changed_it(): void
    {
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 12.37, $this->ben->id => 9]))->assertSessionHas('success');
        $this->put(route('admin.settings.group.update', 'marks'), ['marks_step' => '0.5'])->assertSessionHas('success');
        // A colleague changes Ann.
        $this->post(route('admin.marks.save'), $this->sheet([$this->ann->id => 13]))->assertSessionHas('success', 'Marks saved successfully.');

        // The teacher, whose page was drawn before, changes only Ben.
        $sheet = $this->sheet([$this->ann->id => '12.37', $this->ben->id => '10']);
        $sheet['marks'][$this->ann->id]['was'] = '12.37';
        $sheet['marks'][$this->ben->id]['was'] = '9';
        session()->flush();
        $this->actingAs($this->teacher)->post(route('admin.marks.save'), $sheet)
            ->assertSessionMissing('error')->assertSessionMissing('mark_conflicts')
            ->assertSessionHas('success', 'Marks saved successfully.');
        $this->assertSame(['13', '10'], [$this->scoreOf($this->ann), $this->scoreOf($this->ben)]);

        // Typed by the teacher, the same old mark has to fit.
        $sheet['marks'][$this->ann->id]['was'] = '13';
        $this->post(route('admin.marks.save'), $sheet)->assertSessionHas('error', fn ($said) => str_contains($said, 'Ann TEST 12.37'));
        $this->assertSame('13', $this->scoreOf($this->ann));
    }
}
