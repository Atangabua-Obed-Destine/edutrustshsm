<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\IssuedDocument;
use App\Models\Payment;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Services\PaymentRecorder;
use App\Services\PromotionEligibilityService;
use App\Services\StudentExitService;
use App\Support\EnrolmentRemoval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * From June to September: next year's places are made, this year is still the
 * current one, and parents come to clear what they owe (round 4, review of A6).
 *
 * The terms are created in the wrong order on purpose: "the latest term" is
 * the one with the highest number, not the one typed in last.
 */
class BetweenYearsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private AcademicSession $last;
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

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'promotion_threshold' => 10.0]);

        foreach (['last' => 2024, 'year' => 2025, 'next' => 2026] as $key => $y) {
            $this->$key = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => $y.'/'.($y + 1), 'start_date' => $y.'-09-01', 'end_date' => ($y + 1).'-07-31', 'status' => $key === 'year' ? 'active' : ($key === 'last' ? 'past' : 'upcoming'), 'is_current' => $key === 'year']);
        }
        foreach ([1 => 'First Term', 3 => 'Third Term', 2 => 'Second Term'] as $n => $name) {
            $this->terms[$n] = Term::create(['branch_id' => $this->branch->id, 'term_number' => $n, 'name' => $name, 'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => $n === 3]);
        }
        foreach (['f1' => 1, 'f2' => 2] as $key => $n) {
            $form = Form::create(['branch_id' => $this->branch->id, 'name' => "Form $n", 'short_name' => "F$n", 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => $n, 'is_active' => true]);
            $this->$key = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => "Form {$n}A", 'max_students' => 40, 'is_active' => true]);
        }
        $this->tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true]);
    }

    /** A pupil of this year, with one enrolment per term and passing results. */
    private function pupil(string $name, float $average = 14): StudentEnrollment
    {
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS'.str_pad((string) (Student::count() + 1), 4, '0', STR_PAD_LEFT), 'first_name' => $name, 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01']);
        $enrollment = null;
        foreach ([1, 2, 3] as $n) {
            $enrollment = $this->enrol($student, $this->year, $n, $this->f1, $n === 3 ? 'active' : 'completed');
            TermResult::create(['student_enrollment_id' => $enrollment->id, 'term_id' => $this->terms[$n]->id, 'term_average' => $average]);
        }

        return $enrollment;
    }

    private function enrol(Student $student, AcademicSession $year, int $term, ClassSection $class, string $status): StudentEnrollment
    {
        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $year->id, 'term_id' => $this->terms[$term]->id, 'class_section_id' => $class->id, 'residence_type' => 'day', 'enrollment_date' => $year->start_date, 'status' => $status]);
    }

    private function owes(StudentEnrollment $enrollment, float $amount = 120000): StudentFee
    {
        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'fee_category_id' => $this->tuition->id, 'original_amount' => $amount, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid']);
    }

    private function promote(StudentEnrollment $enrollment): StudentEnrollment
    {
        $this->post(route('admin.promotion.process'), ['decisions' => [['enrollment_id' => $enrollment->id, 'action' => 'promote', 'target_class_id' => $this->f2->id]]])
            ->assertSessionMissing('error');

        return StudentEnrollment::where('student_id', $enrollment->student_id)->where('academic_session_id', $this->next->id)->sole();
    }

    private function undo(StudentEnrollment $enrollment)
    {
        return $this->post(route('admin.promotion.undo', $enrollment), ['reason' => 'Ticked the wrong pupil']);
    }

    private function deskFor(array $filter = [])
    {
        return $this->get(route('admin.collect-fees.index', $filter + ['session_id' => $this->year->id, 'form_id' => $this->f1->form_id]))->assertSuccessful();
    }

    // ── A promoted pupil can still pay for this year ──────────────────────

    public function test_a_promoted_pupil_pays_this_years_debt_at_every_counter(): void
    {
        $ann = $this->pupil('Ann');
        $fee = $this->owes($ann);
        $place = $this->promote($ann);

        $this->deskFor()->assertViewHas('studentFees', fn ($fees) => $fees->pluck('id')->contains($fee->id));
        $this->get(route('admin.collect-fees.index', ['pupil' => 'Ann']))->assertSuccessful()
            ->assertViewHas('studentFees', fn ($fees) => (float) $fees->firstWhere('id', $fee->id)?->balance === 120000.0);

        $this->post(route('admin.collect-fees.store-payment'), ['student_fee_id' => $fee->id, 'amount' => 50000, 'payment_method' => 'cash', 'payment_date' => now()->toDateString()])
            ->assertSessionHasNoErrors();
        $this->assertSame($ann->id, Payment::sole()->student_enrollment_id, 'the receipt belongs to this year\'s class, not to next year\'s place');
        $this->assertNotSame($place->id, Payment::sole()->student_enrollment_id);
        $this->assertEquals(70000, (float) $fee->fresh()->balance);
    }

    public function test_the_parent_of_a_promoted_pupil_sees_the_class_and_the_debt(): void
    {
        $ann = $this->pupil('Ann');
        $this->owes($ann);
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'father_name' => 'Papa Ann', 'emergency_contact_name' => 'Papa Ann', 'emergency_contact_phone' => '677000111', 'email' => 'papa@example.test', 'password' => 'password', 'portal_access' => true]);
        $ann->student->update(['guardian_id' => $guardian->id]);
        $guardian->students()->syncWithoutDetaching([$ann->student_id => ['is_primary' => true, 'can_access_portal' => true]]);
        $this->promote($ann);
        $this->owes(StudentEnrollment::where('academic_session_id', $this->next->id)->sole(), 150000);

        $this->assertSame($ann->id, $ann->student->fresh()->currentEnrollment?->id);
        $this->actingAs($guardian, 'guardians')->get(route('parent.dashboard'))->assertSuccessful()
            ->assertSee('Form 1A')->assertDontSee(__('Not enrolled'))
            // What is due today: this year's debt, not next year's tuition.
            ->assertViewHas('feeSnapshots', fn ($s) => (float) $s[$ann->student_id]['balance'] === 120000.0);
        $this->actingAs($guardian, 'guardians')->get(route('parent.payments.index'))->assertSuccessful()
            ->assertViewHas('feesByChild', fn ($f) => (float) $f[$ann->student_id]['totals']['balance'] === 120000.0)
            // This year's fee is not an arrear because the decision is taken.
            ->assertDontSee(__('Arrears :year', ['year' => $this->year->name]));
    }

    public function test_the_list_shows_this_years_class_and_where_the_pupil_goes(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);

        $this->get(route('admin.students.index'))->assertSuccessful()->assertSee('Form 1A')
            ->assertSee(__('promoted to :class for :year', ['class' => 'Form 2A', 'year' => '2026/2027']))
            ->assertDontSee('data-awaiting-promotion', false);
        $this->get(route('admin.students.index', ['class_section_id' => $this->f1->id]))->assertViewHas('students', fn ($s) => $s->total() === 1);
        $this->get(route('admin.students.index', ['class_section_id' => $this->f2->id]))->assertViewHas('students', fn ($s) => $s->total() === 0);
        $this->get(route('admin.students.show', $ann->student_id))->assertSuccessful()->assertDontSee(__('Not enrolled in the current academic session.'));
    }

    public function test_a_pupil_registered_for_next_year_only_is_not_lost_from_the_list(): void
    {
        $new = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS9001', 'first_name' => 'Nia', 'last_name' => 'Newcomer', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-06-20']);
        $this->enrol($new, $this->next, 1, $this->f1, 'active');

        $this->get(route('admin.students.index'))->assertSee('Newcomer')
            ->assertSee(__('starts in :class for :year', ['class' => 'Form 1A', 'year' => '2026/2027']));
    }

    public function test_the_registers_never_mix_two_years(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);

        $names = fn ($class) => $this->get(route('admin.attendance.index', ['class_section_id' => $class->id, 'date' => now()->toDateString()]))
            ->assertSuccessful()->viewData('enrollments')->map(fn ($e) => $e->student->first_name)->values()->all();
        $this->assertSame(['Ann'], $names($this->f1), 'still this year\'s Form 1 pupil');
        $this->assertSame([], $names($this->f2), 'next year\'s place is not on this year\'s register');
    }

    public function test_class_and_subjects_cannot_change_once_the_decision_is_taken(): void
    {
        $ann = $this->pupil('Ann');
        $this->promote($ann);
        $other = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->f1->form_id, 'section' => 'B', 'name' => 'Form 1B', 'max_students' => 40, 'is_active' => true]);
        $form = fn (array $change) => $change + ['first_name' => 'Ann', 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'emergency_contact_name' => 'Papa', 'emergency_contact_phone' => '677000111', 'class_section_id' => $this->f1->id, 'residence_type' => 'day'];

        $this->put(route('admin.students.update', $ann->student_id), $form(['class_section_id' => $other->id]))->assertSessionHasErrors('class_section_id');
        $this->put(route('admin.students.update', $ann->student_id), $form(['residence_type' => 'boarding']))->assertSessionHasErrors('class_section_id');
        $this->assertSame($this->f1->id, $ann->fresh()->class_section_id);
        // Correcting the name is not a class change.
        $this->put(route('admin.students.update', $ann->student_id), $form(['first_name' => 'Anne']))->assertSessionHasNoErrors();

        $subject = \App\Models\Subject::create(['branch_id' => $this->branch->id, 'name' => 'Art', 'code' => 'ART', 'is_active' => true]);
        DB::table('form_subject')->insert(['form_id' => $this->f1->form_id, 'subject_id' => $subject->id, 'coefficient' => 1, 'type' => 'elective']);
        $this->postJson(route('admin.subject-add-drop.add'), ['enrollment_id' => $ann->id, 'subject_id' => $subject->id])->assertStatus(422)
            ->assertJsonPath('error', fn ($m) => str_contains($m, 'decision'));
    }

    // ── Debts nobody could see (with M3) ──────────────────────────────────

    public function test_a_pupil_who_owes_only_for_last_year_is_on_the_fee_desk(): void
    {
        $ann = $this->pupil('Ann');
        $old = $this->owes($this->enrol($ann->student, $this->last, 3, $this->f1, 'promoted'), 30000);

        $this->deskFor()->assertViewHas('studentFees', fn ($fees) => $fees->pluck('id')->all() === [$old->id]);
    }

    public function test_a_pupil_who_left_owing_can_pay_and_is_on_the_defaulters_list(): void
    {
        $ann = $this->pupil('Ann');
        $fee = $this->owes($ann);
        app(StudentExitService::class)->record($ann->student, StudentExitService::WITHDRAWN, '2026-02-01', 'Moved town');

        $this->deskFor()->assertViewHas('studentFees', fn ($fees) => $fees->pluck('id')->all() === [$fee->id])->assertSee('data-left-school', false);
        $this->get(route('admin.collect-fees.index', ['pupil' => 'Ann']))->assertViewHas('studentFees', fn ($f) => (float) $f->sum('balance') === 120000.0);
        $this->get(route('admin.fee-reports.defaulters'))->assertViewHas('rows', fn ($r) => $r->count() === 1 && $r->first()['left'] === true && (float) $r->first()['balance'] === 120000.0);

        $this->post(route('admin.collect-fees.store-payment'), ['student_fee_id' => $fee->id, 'amount' => 120000, 'payment_method' => 'cash', 'payment_date' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertEquals(0, (float) $fee->fresh()->balance);
        $this->deskFor()->assertViewHas('studentFees', fn ($fees) => $fees->isEmpty());
    }

    public function test_next_years_fees_are_not_counted_as_a_debt_today(): void
    {
        $ann = $this->pupil('Ann');
        $this->owes($this->promote($ann), 150000);

        $this->get(route('admin.fee-reports.defaulters'))->assertViewHas('rows', fn ($r) => $r->isEmpty());
        $this->deskFor()->assertViewHas('studentFees', fn ($fees) => $fees->isEmpty());
    }

    // ── The latest term is the highest number, not the highest id ─────────

    public function test_a_pupil_who_left_in_the_third_term_is_off_the_roll_whatever_order_terms_were_typed_in(): void
    {
        $this->assertGreaterThan($this->terms[3]->id, $this->terms[2]->id, 'the fixture: Second Term was created after Third');
        $this->pupil('Ann');
        $ben = $this->pupil('Ben', 18);
        $ben->update(['status' => 'withdrawn']);

        $roll = app(PromotionEligibilityService::class)->forClass($this->f1->id, $this->year->id, StudentEnrollment::YEAR_ROLL_STATUSES);
        $this->assertSame(['Ann'], $roll->map(fn ($a) => $a->student->first_name)->all());
        $this->assertNull($ben->student->fresh()->currentEnrollment);
    }

    // ── Undo deletes an enrolment, and the database deletes what hangs on it

    public function test_undo_names_and_keeps_every_kind_of_record_on_the_new_place(): void
    {
        $record = [
            'payments' => fn ($e) => app(PaymentRecorder::class)->record(['student_enrollment_id' => $e->id, 'amount' => 5000, 'payment_method' => 'cash', 'payment_date' => now()->toDateString()]),
            'student_credits' => fn ($e) => DB::table('student_credits')->insert(['student_enrollment_id' => $e->id, 'amount' => 50000, 'used_amount' => 0, 'balance' => 50000, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]),
            'fee_discounts' => fn ($e) => DB::table('fee_discounts')->insert(['student_enrollment_id' => $e->id, 'discount_type' => 'percentage', 'value' => 50, 'apply_to' => 'all_fees', 'reason' => 'other', 'created_at' => now(), 'updated_at' => now()]),
            'parent_payment_submissions' => function ($e) {
                $g = Guardian::create(['branch_id' => $this->branch->id, 'emergency_contact_name' => 'X', 'emergency_contact_phone' => '677000222']);
                DB::table('parent_payment_submissions')->insert(['guardian_id' => $g->id, 'student_enrollment_id' => $e->id, 'amount' => 25000, 'payment_method' => 'mtn_momo', 'payment_date' => now()->toDateString(), 'receipt_path' => 'x.pdf', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            },
            'nursery_assessments' => function ($e) {
                $area = DB::table('nursery_learning_areas')->insertGetId(['branch_id' => $this->branch->id, 'name' => 'Language', 'created_at' => now(), 'updated_at' => now()]);
                $c = DB::table('nursery_competences')->insertGetId(['branch_id' => $this->branch->id, 'nursery_learning_area_id' => $area, 'description' => 'Listens', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('nursery_assessments')->insert(['student_enrollment_id' => $e->id, 'term_id' => $this->terms[1]->id, 'nursery_competence_id' => $c, 'rating' => 'acquired', 'created_at' => now(), 'updated_at' => now()]);
            },
        ];

        foreach ($record as $table => $make) {
            $pupil = $this->pupil(ucfirst(str_replace('_', '', $table)));
            $place = $this->promote($pupil);
            $make($place);

            $this->undo($pupil)->assertSessionHas('error', fn ($m) => str_contains($m, EnrolmentRemoval::labels()[$table]));
            $this->assertSame(1, DB::table($table)->where('student_enrollment_id', $place->id)->count(), "$table must survive a refused undo");
            $this->assertSame('promoted', $pupil->fresh()->status);
        }
    }

    public function test_every_table_that_hangs_on_an_enrolment_is_checked_or_known_to_be_safe(): void
    {
        $hanging = [];
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $key) {
                if ($key['foreign_table'] === 'student_enrollments') {
                    $hanging[] = $table['name'];
                }
            }
        }
        sort($hanging);
        $this->assertContains('payments', $hanging);

        $known = array_merge(array_keys(EnrolmentRemoval::labels()), EnrolmentRemoval::MAY_GO_WITH_IT);
        $this->assertSame([], array_values(array_diff(array_unique($hanging), $known)),
            'A new table points at student_enrollments. Deleting an enrolment would silently delete or orphan its rows: add it to EnrolmentRemoval.');
    }

    public function test_undoing_a_graduation_says_when_a_leaving_certificate_is_out(): void
    {
        $ann = $this->pupil('Ann');
        StudentEnrollment::where('student_id', $ann->student_id)->update(['class_section_id' => $this->f2->id]);
        $this->post(route('admin.promotion.process'), ['decisions' => [['enrollment_id' => $ann->id, 'action' => 'graduate', 'target_class_id' => null]]])->assertSessionMissing('error');
        $paper = IssuedDocument::issue(IssuedDocument::LEAVING_CERTIFICATE, $ann->student->fresh(), []);

        $this->undo($ann)->assertSessionHas('warning', fn ($m) => str_contains($m, $paper->serial));
        $this->assertSame('active', $ann->fresh()->status);
    }

    // ── A finished term is not empty because the class moved on (A9), and a
    //    screen never mixes two years (A5) ──────────────────────────────────

    public function test_the_first_terms_remarks_are_written_on_the_first_terms_card(): void
    {
        $ann = $this->pupil('Ann');
        $first = StudentEnrollment::where('student_id', $ann->student_id)->where('term_id', $this->terms[1]->id)->sole();
        $filter = ['class_section_id' => $this->f1->id, 'term_id' => $this->terms[1]->id];

        $this->get(route('admin.report-cards.remarks', $filter))->assertSuccessful()
            ->assertViewHas('rows', fn ($rows) => $rows->count() === 1 && $rows->first()['enrollment']->id === $first->id && $rows->first()['result'] !== null);

        $this->post(route('admin.report-cards.remarks.save'), $filter + ['remarks' => [
            $first->id => ['class_teacher_remark' => 'Good start.'],
            $ann->id => ['class_teacher_remark' => 'Not this card.'],
        ]])->assertSessionHas('success');
        $this->assertSame(1, TermResult::where('term_id', $this->terms[1]->id)->count(), 'no second, empty First Term card');
        $this->assertSame('Good start.', TermResult::where('term_id', $this->terms[1]->id)->sole()->class_teacher_remark);
    }

    public function test_a_class_never_moved_on_is_still_listed_for_the_later_term(): void
    {
        $student = $this->pupil('Ann')->student;
        StudentEnrollment::where('student_id', $student->id)->where('term_id', '!=', $this->terms[1]->id)->delete();
        $only = StudentEnrollment::where('student_id', $student->id)->sole();
        $only->update(['status' => 'active']);

        $this->assertSame([$only->id], StudentEnrollment::inTerm($this->terms[2])->pluck('id')->all());
    }

    public function test_analytics_and_readiness_are_of_this_year_only(): void
    {
        $ann = $this->pupil('Ann', 14);
        $old = $this->enrol($ann->student, $this->last, 1, $this->f1, 'promoted');
        TermResult::create(['student_enrollment_id' => $old->id, 'term_id' => $this->terms[1]->id, 'term_average' => 4]);
        TermResult::query()->update(['is_published' => true]);

        $report = app(\App\Services\AcademicAnalyticsService::class)->report($this->terms[1]->id);
        $this->assertEquals(14, $report['headline']['average']);
        $this->assertSame(1, $report['headline']['students']);
        $this->assertEquals(14, collect($report['term_trend'])->firstWhere('label', 'First Term')['average']);
        $this->assertSame(1, $report['coverage']['enrolled']);

        $sequence = \App\Models\Sequence::create(['branch_id' => $this->branch->id, 'name' => 'First Sequence', 'sequence_number' => 1, 'weight' => 1]);
        DB::table('form_sequence')->insert(['form_id' => $this->f1->form_id, 'term_id' => $this->terms[1]->id, 'sequence_id' => $sequence->id]);
        $ready = app(\App\Services\ExamReadinessService::class)->report($this->terms[1]->id);
        $this->assertCount(1, $ready['students_without_marks'], 'one pupil, not one per year or per term');
    }

    // ── What else could reach the wrong place ─────────────────────────────

    public function test_a_register_never_takes_a_place_made_for_next_year(): void
    {
        $ann = $this->pupil('Ann');
        $place = $this->promote($ann);
        $post = fn ($class, $id) => $this->post(route('admin.attendance.store'), ['class_section_id' => $class->id, 'date' => now()->toDateString(), 'attendance' => [$id => ['status' => 'present']]]);

        $post($this->f2, $place->id)->assertSessionHas('error');
        $post($this->f1, $ann->id)->assertSessionHas('success');
        $this->assertSame([$ann->id], \App\Models\Attendance::pluck('student_enrollment_id')->all());
    }

    public function test_group_enrolment_does_not_reopen_a_year_already_decided(): void
    {
        // Decided at the end of the Second Term: the Third is still free.
        $ann = $this->pupil('Ann');
        $ann->delete();
        $second = StudentEnrollment::where('student_id', $ann->student_id)->where('term_id', $this->terms[2]->id)->sole();
        $second->update(['status' => 'promoted']);

        $this->post(route('admin.group-enrol.enrol'), ['student_ids' => [$ann->student_id], 'target_session_id' => $this->year->id, 'target_form_id' => $this->f1->form_id, 'target_section_id' => $this->f1->id, 'target_term_id' => $this->terms[3]->id])
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'decision'));
        $this->assertSame(0, StudentEnrollment::where('term_id', $this->terms[3]->id)->count());
        $this->assertSame('promoted', $second->fresh()->status);
    }

    public function test_pupils_who_left_are_found_by_their_status_with_their_last_class(): void
    {
        $ann = $this->pupil('Ann');
        app(StudentExitService::class)->record($ann->student, StudentExitService::WITHDRAWN, '2026-02-01', 'Moved town');

        $this->get(route('admin.students.index', ['status' => 'withdrawn']))->assertSuccessful()
            ->assertViewHas('students', fn ($s) => $s->total() === 1)->assertSee('Form 1A');
        $this->get(route('admin.students.index', ['status' => 'withdrawn', 'class_section_id' => $this->f2->id]))->assertViewHas('students', fn ($s) => $s->total() === 0);
        $this->get(route('admin.students.index', ['status' => 'active']))->assertViewHas('students', fn ($s) => $s->total() === 0);
    }

    /** Next year made current too early, then the change undone: it was called "past" and closed to admissions. */
    public function test_a_year_still_to_come_is_not_past_after_a_mistake(): void
    {
        $this->post(route('admin.sessions.activate', $this->next))->assertSessionHas('success', '2026/2027 is now the current school year.');
        $this->assertSame(['past', 'past', 'active'], [$this->last->fresh()->status, $this->year->fresh()->status, $this->next->fresh()->status]);

        $this->post(route('admin.sessions.activate', $this->year))->assertSessionHas('success');
        $this->assertSame(['past', 'active', 'upcoming'], [$this->last->fresh()->status, $this->year->fresh()->status, $this->next->fresh()->status]);
        $this->assertSame([$this->year->id, $this->next->id], AcademicSession::openForAdmission()->modelKeys());

        // A school that did it before this was put right.
        $this->next->update(['status' => 'past']);
        $this->assertSame([$this->year->id, $this->next->id], AcademicSession::openForAdmission()->modelKeys());
        $this->get(route('admin.sessions.index'))->assertOk()->assertSeeInOrder(['2026/2027', 'Upcoming', '2025/2026', 'Active', '2024/2025', 'Past']);
    }
}
