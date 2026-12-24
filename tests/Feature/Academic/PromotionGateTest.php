<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Promotion had no gate: a student with no marks at all could be moved up a
 * year. The recommendation that was supposed to inform the decision read a
 * term_results column that does not exist, so it was always null.
 *
 * Worse, the new enrollment carried no term_id and no subjects, which made
 * promoted students invisible to every marks and report-card query — promotion
 * quietly removed a student from the system it had just advanced them through.
 */
class PromotionGateTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private AcademicSession $session;
    private AcademicSession $nextSession;
    private Term $term1;
    private Term $term2;
    private Form $form;
    private ClassSection $section;
    private ClassSection $nextSection;
    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);

        $admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin',
            'email' => 'admin@example.test', 'password' => 'password',
            'role' => 'super_admin', 'is_active' => true,
        ]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        SchoolSetting::create([
            'branch_id' => $this->branch->id,
            'school_name' => 'Test School', 'school_code' => 'TS',
            'promotion_threshold' => 10.0,
        ]);

        $this->session = AcademicSession::create([
            'branch_id' => $this->branch->id, 'name' => '2025/2026',
            'start_date' => '2025-09-01', 'end_date' => '2026-07-31',
            'status' => 'active', 'is_current' => true,
        ]);
        $this->nextSession = AcademicSession::create([
            'branch_id' => $this->branch->id, 'name' => '2026/2027',
            'start_date' => '2026-09-01', 'end_date' => '2027-07-31',
            'status' => 'upcoming', 'is_current' => false,
        ]);

        // Two terms, so "the year is incomplete" is a state the test can reach.
        $this->term1 = Term::create([
            'branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term',
            'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true,
        ]);
        $this->term2 = Term::create([
            'branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term',
            'start_date' => '2026-01-05', 'end_date' => '2026-04-10', 'is_current' => false,
        ]);

        $this->form = Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1',
            'level' => 'first_cycle', 'school_level' => 'secondary',
            'has_streams' => false, 'display_order' => 1, 'is_active' => true,
        ]);
        $nextForm = Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Form 2', 'short_name' => 'F2',
            'level' => 'first_cycle', 'school_level' => 'secondary',
            'has_streams' => false, 'display_order' => 2, 'is_active' => true,
        ]);

        $this->section = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $this->form->id,
            'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true,
        ]);
        $this->nextSection = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $nextForm->id,
            'section' => 'A', 'name' => 'Form 2A', 'max_students' => 40, 'is_active' => true,
        ]);

        $this->subject = Subject::create([
            'branch_id' => $this->branch->id, 'name' => 'Maths', 'code' => 'MTH', 'is_active' => true,
        ]);

        // Form 2's curriculum — what a promoted student should be registered for.
        DB::table('form_subject')->insert([
            'form_id' => $nextForm->id, 'subject_id' => $this->subject->id,
            'coefficient' => 4, 'type' => 'core',
        ]);
    }

    /**
     * A student's year is spread across one enrollment per term.
     *
     * @param  array<int, float|null>  $termAverages  indexed by term number
     */
    private function student(string $name, string $id, array $termAverages): StudentEnrollment
    {
        $student = Student::create([
            'branch_id' => $this->branch->id, 'student_id' => $id,
            'first_name' => $name, 'last_name' => 'Test',
            'date_of_birth' => '2012-01-01', 'gender' => 'female',
            'status' => 'active', 'admission_date' => '2025-09-01',
        ]);

        $last = null;

        foreach ([1 => $this->term1, 2 => $this->term2] as $number => $term) {
            $last = StudentEnrollment::create([
                'branch_id' => $this->branch->id, 'student_id' => $student->id,
                'academic_session_id' => $this->session->id, 'term_id' => $term->id,
                'class_section_id' => $this->section->id, 'residence_type' => 'day',
                // Moving a class on to the next term completes the term
                // before (GroupEnrolController): only the latest row is active.
                'enrollment_date' => '2025-09-01', 'status' => $number < 2 ? 'completed' : 'active',
            ]);

            if (array_key_exists($number, $termAverages) && $termAverages[$number] !== null) {
                TermResult::create([
                    'student_enrollment_id' => $last->id,
                    'term_id' => $term->id,
                    'term_average' => $termAverages[$number],
                ]);
            }
        }

        return $last;
    }

    /** @param array<int, array<string, mixed>> $decisions */
    private function process(array $decisions)
    {
        return $this->post(route('admin.promotion.process'), ['decisions' => $decisions]);
    }

    private function promote(StudentEnrollment $enrollment): array
    {
        return [
            'enrollment_id' => $enrollment->id,
            'action' => 'promote',
            'target_class_id' => $this->nextSection->id,
        ];
    }

    public function test_a_student_with_no_results_at_all_is_not_promoted(): void
    {
        $enrollment = $this->student('Ann', 'MAIN0001', []);

        $this->process([$this->promote($enrollment)])->assertSessionHas('error');

        // Regression: this student used to be advanced a year on no evidence.
        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame(0, StudentEnrollment::where('academic_session_id', $this->nextSession->id)->count());
    }

    public function test_a_student_missing_a_term_is_not_promoted(): void
    {
        $enrollment = $this->student('Ben', 'MAIN0002', [1 => 15.0]);

        $this->process([$this->promote($enrollment)])->assertSessionHas('error');

        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame(0, StudentEnrollment::where('academic_session_id', $this->nextSession->id)->count());
    }

    public function test_a_student_below_the_threshold_is_not_promoted(): void
    {
        $enrollment = $this->student('Cid', 'MAIN0003', [1 => 8.0, 2 => 9.0]);

        $this->process([$this->promote($enrollment)])->assertSessionHas('error');

        $this->assertSame('active', $enrollment->fresh()->status);
    }

    public function test_a_complete_passing_year_is_promoted_with_a_term_and_subjects(): void
    {
        $enrollment = $this->student('Dee', 'MAIN0004', [1 => 11.0, 2 => 13.0]);

        $this->process([$this->promote($enrollment)])->assertSessionHasNoErrors();

        $this->assertSame('promoted', $enrollment->fresh()->status);

        $new = StudentEnrollment::where('academic_session_id', $this->nextSession->id)->firstOrFail();

        // Regression: term_id was never set, so promoted students were invisible
        // to every marks and report-card query.
        $this->assertSame($this->term1->id, $new->term_id);
        $this->assertSame($this->nextSection->id, $new->class_section_id);
        $this->assertSame($this->branch->id, $new->branch_id);

        // Regression: syncCoreSubjects was never called, so they arrived
        // registered for nothing.
        $this->assertSame(1, StudentSubject::where('student_enrollment_id', $new->id)->count());
    }

    public function test_the_annual_average_is_the_mean_of_the_term_averages(): void
    {
        $enrollment = $this->student('Eve', 'MAIN0005', [1 => 11.0, 2 => 14.0]);

        $this->process([$this->promote($enrollment)])->assertSessionHasNoErrors();

        // final_average and final_rank have been displayed on the student page
        // from the start and written by nothing at all.
        $this->assertEquals(12.5, (float) $enrollment->fresh()->final_average);
        $this->assertSame(1, $enrollment->fresh()->final_rank);
    }

    public function test_the_annual_rank_is_dense_across_the_class(): void
    {
        $top = $this->student('Fay', 'MAIN0006', [1 => 16.0, 2 => 16.0]);
        $tied = $this->student('Gus', 'MAIN0007', [1 => 12.0, 2 => 12.0]);
        $alsoTied = $this->student('Hal', 'MAIN0008', [1 => 11.0, 2 => 13.0]);

        $this->process([$this->promote($top)])->assertSessionHasNoErrors();

        $this->assertSame(1, $top->fresh()->final_rank);
        // Both average 12.00 — a tie must share a rank.
        $this->assertSame(2, $tied->fresh()->final_rank);
        $this->assertSame(2, $alsoTied->fresh()->final_rank);
    }

    public function test_a_graduate_leaves_school_dated_and_listed_among_former_students(): void
    {
        $enrollment = $this->student('Precious', 'MAIN0010', [1 => 13.0, 2 => 14.0]);
        // Graduating is only from the last class of a level (round 4, A8): Form 2 here.
        StudentEnrollment::where('student_id', $enrollment->student_id)->update(['class_section_id' => $this->nextSection->id]);

        $this->process([['enrollment_id' => $enrollment->id, 'action' => 'graduate', 'target_class_id' => null]])
            ->assertSessionHasNoErrors();

        $student = $enrollment->student->fresh();
        $this->assertSame('graduated', $student->status);
        $this->assertSame($this->session->end_date->toDateString(), $student->withdrawal_date->toDateString());
        $this->assertSame(0, StudentEnrollment::where('student_id', $student->id)->where('status', 'active')->count());
        $this->get(route('admin.students.archive', ['year' => $this->session->end_date->year]))->assertSuccessful()->assertSee('Precious');
    }

    public function test_a_repeating_student_stays_in_their_own_class_by_default(): void
    {
        $enrollment = $this->student('Ivy', 'MAIN0009', [1 => 6.0, 2 => 7.0]);

        $this->process([[
            'enrollment_id' => $enrollment->id,
            'action' => 'repeat',
            'target_class_id' => null,
        ]])->assertSessionHasNoErrors();

        $new = StudentEnrollment::where('academic_session_id', $this->nextSession->id)->firstOrFail();

        // The fallback used to pick whichever section of the form sorted first.
        $this->assertSame($this->section->id, $new->class_section_id);
        $this->assertSame($this->term1->id, $new->term_id);
    }

    public function test_running_the_same_promotion_twice_does_not_duplicate_the_enrollment(): void
    {
        $enrollment = $this->student('Joy', 'MAIN0010', [1 => 12.0, 2 => 12.0]);

        $this->process([$this->promote($enrollment)])->assertSessionHasNoErrors();
        $this->process([$this->promote($enrollment)]);

        // The unique key is (student, session, term): a second run must not blow
        // up halfway through a batch.
        $this->assertSame(1, StudentEnrollment::where('academic_session_id', $this->nextSession->id)->count());
    }

    public function test_the_screen_says_why_a_student_cannot_be_promoted(): void
    {
        $this->student('Kim', 'MAIN0011', [1 => 15.0]);

        $students = $this->get(route('admin.promotion.index', [
            'from_session_id' => $this->session->id,
            'class_section_id' => $this->section->id,
        ]))->assertSuccessful()->viewData('students');

        $this->assertCount(1, $students);
        $this->assertFalse($students->first()->is_eligible);
        $this->assertStringContainsString('missing', $students->first()->ineligible_reason);
    }

    // ── Round 4, A7: a decided pupil keeps their place on the year's roll ──

    public function test_the_last_pupil_decided_keeps_their_rank_after_others_are_promoted(): void
    {
        $top = $this->student('Lea', 'MAIN0020', [1 => 16.0, 2 => 16.0]);
        $middle = $this->student('Max', 'MAIN0021', [1 => 12.0, 2 => 12.0]);
        $last = $this->student('Ned', 'MAIN0022', [1 => 8.0, 2 => 8.0]);

        $this->process([$this->promote($top), $this->promote($middle)])->assertSessionHasNoErrors();
        $this->process([['enrollment_id' => $last->id, 'action' => 'repeat', 'target_class_id' => null]])->assertSessionHasNoErrors();

        // Ranking only the pupils still waiting made Ned first of one.
        $this->assertSame(1, $top->fresh()->final_rank);
        $this->assertSame(2, $middle->fresh()->final_rank);
        $this->assertSame(3, $last->fresh()->final_rank);
    }

    public function test_a_pupil_who_left_in_the_last_term_is_not_on_the_years_roll(): void
    {
        $stays = $this->student('Ian', 'MAIN0035', [1 => 11.0, 2 => 11.0]);
        $left = $this->student('Jo', 'MAIN0036', [1 => 17.0, 2 => 17.0]);
        $left->update(['status' => 'withdrawn']);

        $students = $this->get(route('admin.promotion.index', [
            'from_session_id' => $this->session->id, 'class_section_id' => $this->section->id,
        ]))->assertSuccessful()->viewData('students');
        $this->assertSame(['Ian'], $students->map(fn ($e) => $e->student->first_name)->values()->all());

        $this->process([$this->promote($stays)])->assertSessionHasNoErrors();

        // Jo's completed first term must not put her on the roll, above Ian.
        $this->assertSame(1, $stays->fresh()->final_rank);
        $this->assertNull($left->fresh()->final_rank);
    }

    // ── Round 4, A8: no results, no suggestion; graduate only at the end ──

    public function test_a_pupil_without_results_gets_no_suggested_decision(): void
    {
        $this->student('Ola', 'MAIN0023', []);
        $this->student('Pam', 'MAIN0024', [1 => 14.0]);

        $students = $this->get(route('admin.promotion.index', [
            'from_session_id' => $this->session->id, 'class_section_id' => $this->section->id,
        ]))->assertSuccessful()->viewData('students');

        // Repeat used to be ticked for every pupil with nothing on file.
        $this->assertSame(['skip', 'skip'], $students->pluck('recommended_decision')->values()->all());
    }

    public function test_graduating_is_refused_below_the_last_class_of_a_level(): void
    {
        $enrollment = $this->student('Quin', 'MAIN0025', [1 => 13.0, 2 => 14.0]);

        $this->get(route('admin.promotion.index', ['from_session_id' => $this->session->id, 'class_section_id' => $this->section->id]))
            ->assertSuccessful()->assertViewHas('canGraduate', false);

        $this->process([['enrollment_id' => $enrollment->id, 'action' => 'graduate', 'target_class_id' => null]])
            ->assertSessionHas('error');

        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame('active', $enrollment->student->fresh()->status);
    }

    public function test_a_promotion_made_by_mistake_is_undone_with_its_place_subjects_and_fees(): void
    {
        $enrollment = $this->student('Rose', 'MAIN0026', [1 => 13.0, 2 => 14.0]);
        $this->process([$this->promote($enrollment)])->assertSessionHasNoErrors();
        $new = StudentEnrollment::where('academic_session_id', $this->nextSession->id)->sole();
        $this->nextYearFee($new, 0);

        $this->get(route('admin.promotion.index', ['from_session_id' => $this->session->id, 'class_section_id' => $this->section->id]))
            ->assertSuccessful()->assertSee('data-decided-pupils', false)->assertSee('Rose');

        $this->post(route('admin.promotion.undo', $enrollment), ['reason' => 'Ticked the wrong pupil'])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame(0, StudentEnrollment::where('academic_session_id', $this->nextSession->id)->count());
        $this->assertSame(0, StudentSubject::where('student_enrollment_id', $new->id)->count());
        $this->assertSame(0, StudentFee::where('student_enrollment_id', $new->id)->count());
        $this->assertTrue(AuditLog::where('action', 'year_decision_undone')->where('model_id', $enrollment->id)->exists());
    }

    public function test_an_undo_is_refused_once_money_or_results_exist_next_year(): void
    {
        $enrollment = $this->student('Sam', 'MAIN0027', [1 => 13.0, 2 => 14.0]);
        $this->process([$this->promote($enrollment)])->assertSessionHasNoErrors();
        $new = StudentEnrollment::where('academic_session_id', $this->nextSession->id)->sole();
        $this->nextYearFee($new, 5000);
        TermResult::create(['student_enrollment_id' => $new->id, 'term_id' => $this->term1->id, 'term_average' => 12.0]);

        $this->post(route('admin.promotion.undo', $enrollment), ['reason' => 'Ticked the wrong pupil'])->assertSessionHas('error');

        $error = session('error');
        $this->assertStringContainsString('Money has been received', $error);
        $this->assertStringContainsString('report cards', $error);
        $this->assertSame('promoted', $enrollment->fresh()->status);
        $this->assertSame(1, StudentEnrollment::where('academic_session_id', $this->nextSession->id)->count());
        $this->assertSame(1, StudentFee::where('student_enrollment_id', $new->id)->count());
    }

    public function test_an_undo_needs_a_reason(): void
    {
        $enrollment = $this->student('Tess', 'MAIN0028', [1 => 13.0, 2 => 14.0]);
        $this->process([$this->promote($enrollment)])->assertSessionHasNoErrors();

        $this->post(route('admin.promotion.undo', $enrollment), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame('promoted', $enrollment->fresh()->status);
    }

    public function test_a_graduation_made_by_mistake_is_undone_and_the_pupil_readmitted(): void
    {
        $enrollment = $this->student('Uma', 'MAIN0029', [1 => 13.0, 2 => 14.0]);
        StudentEnrollment::where('student_id', $enrollment->student_id)->update(['class_section_id' => $this->nextSection->id]);
        $this->process([['enrollment_id' => $enrollment->id, 'action' => 'graduate', 'target_class_id' => null]])->assertSessionHasNoErrors();
        $this->assertSame('graduated', $enrollment->student->fresh()->status);

        $this->post(route('admin.promotion.undo', $enrollment), ['reason' => 'She is repeating Form 2'])->assertSessionMissing('error');

        $this->assertSame('active', $enrollment->fresh()->status);
        $student = $enrollment->student->fresh();
        $this->assertSame('active', $student->status);
        $this->assertNull($student->withdrawal_date);
    }

    // ── Round 4, A6: the new year may already be current ──

    public function test_the_next_year_is_not_made_current_while_pupils_await_a_decision(): void
    {
        $this->student('Vic', 'MAIN0030', [1 => 13.0, 2 => 14.0]);

        $this->post(route('admin.sessions.activate', $this->nextSession))
            ->assertSessionHas('error')->assertSessionHas('activate_unpromoted');
        $this->assertTrue($this->session->fresh()->is_current);
        $this->assertFalse($this->nextSession->fresh()->is_current);

        // A deliberate second step still allows it.
        $this->post(route('admin.sessions.activate', $this->nextSession), ['activate_anyway' => 1])->assertSessionMissing('error');
        $this->assertTrue($this->nextSession->fresh()->is_current);
    }

    public function test_promotion_goes_into_the_year_after_the_pupils_year_when_the_new_year_is_current(): void
    {
        $enrollment = $this->student('Wes', 'MAIN0031', [1 => 13.0, 2 => 14.0]);
        $this->makeNextYearCurrent();

        $this->get(route('admin.promotion.index'))->assertSuccessful()
            ->assertViewHas('fromSessionId', $this->session->id)
            ->assertViewHas('nextSession', fn ($next) => $next?->id === $this->nextSession->id);

        $this->process([$this->promote($enrollment)])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame('promoted', $enrollment->fresh()->status);
        $this->assertTrue(StudentEnrollment::where('student_id', $enrollment->student_id)
            ->where('academic_session_id', $this->nextSession->id)->where('class_section_id', $this->nextSection->id)->exists());
    }

    public function test_pupils_of_two_years_are_not_promoted_in_one_run(): void
    {
        $old = $this->student('Xan', 'MAIN0032', [1 => 13.0, 2 => 14.0]);
        $other = $this->student('Yul', 'MAIN0033', [1 => 13.0, 2 => 14.0]);
        $other->update(['academic_session_id' => $this->nextSession->id]);
        AcademicSession::create([
            'branch_id' => $this->branch->id, 'name' => '2027/2028',
            'start_date' => '2027-09-01', 'end_date' => '2028-07-31', 'status' => 'upcoming', 'is_current' => false,
        ]);

        $this->process([$this->promote($old), $this->promote($other)])->assertSessionHas('error');

        $this->assertSame('active', $old->fresh()->status);
        $this->assertSame('active', $other->fresh()->status);
    }

    public function test_a_pupil_awaiting_promotion_stays_on_the_student_list_and_in_search(): void
    {
        $this->student('Zed', 'MAIN0034', [1 => 13.0, 2 => 14.0]);
        $this->makeNextYearCurrent();

        $this->get(route('admin.students.index'))->assertSuccessful()
            ->assertSee('Zed')->assertSee('data-awaiting-promotion', false)->assertSee('2025/2026');
        $this->getJson(route('admin.palette.pupils', ['q' => 'Zed']))->assertOk()
            ->assertJsonPath('0.name', fn ($name) => str_contains($name, 'Zed'));
    }

    private function makeNextYearCurrent(): void
    {
        $this->session->update(['is_current' => false, 'status' => 'past']);
        $this->nextSession->update(['is_current' => true, 'status' => 'active']);
    }

    private function nextYearFee(StudentEnrollment $enrollment, float $paid): StudentFee
    {
        $category = FeeCategory::firstOrCreate(['code' => 'TUI'], ['branch_id' => $this->branch->id, 'name' => 'Tuition', 'is_tuition' => true, 'is_active' => true]);

        return StudentFee::create([
            'branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'fee_category_id' => $category->id,
            'original_amount' => 60000, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => 60000,
            'paid_amount' => $paid, 'balance' => 60000 - $paid, 'status' => $paid > 0 ? 'partial' : 'unpaid',
        ]);
    }

    public function test_an_undo_never_deletes_a_receipt_taken_in_the_new_year(): void
    {
        $enrollment = $this->student('Abi', 'MAIN0040', [1 => 13.0, 2 => 14.0]);
        $this->process([$this->promote($enrollment)])->assertSessionHasNoErrors();
        $new = StudentEnrollment::where('academic_session_id', $this->nextSession->id)->sole();
        $this->nextYearFee($new, 0);
        // Last year's arrears, paid at the counter in the new year: the
        // receipt sits on the new enrolment and settles none of its fees.
        $arrears = $this->nextYearFee($enrollment, 0);
        $receipt = app(\App\Services\PaymentRecorder::class)->record([
            'student_enrollment_id' => $new->id, 'amount' => 60000, 'payment_method' => 'cash',
            'payment_date' => now()->toDateString(), 'target_fee_id' => $arrears->id,
        ]);

        $this->post(route('admin.promotion.undo', $enrollment), ['reason' => 'Ticked the wrong pupil'])->assertSessionHas('error');

        $this->assertNotNull($receipt->fresh(), 'the receipt must survive');
        $this->assertSame('promoted', $enrollment->fresh()->status);
    }
}
