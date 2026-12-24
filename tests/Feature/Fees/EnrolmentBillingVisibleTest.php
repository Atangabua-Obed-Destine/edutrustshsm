<?php

namespace Tests\Feature\Fees;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\FeeCategory;
use App\Models\FeeStructure;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\ConfigurationHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A pupil enrolled but not billed must not pass unseen (paxhitestbed round 4,
 * point 3). The enrolment observer used to catch any billing failure and only
 * write it to the log; and a class with no fee structure for the year billed
 * nothing and said nothing. Both now warn whoever enrols or promotes, and
 * Configuration Health lists every active enrolment of the year with no fee
 * at all, so one missed is found later.
 */
class EnrolmentBillingVisibleTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private AcademicSession $year;
    private Term $term;
    private ClassSection $priced;
    private ClassSection $unpriced;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20, 'school_level_mode' => 'secondary']);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $this->year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $mk = function (string $name, int $order) {
            $form = Form::create(['branch_id' => $this->branch->id, 'name' => $name, 'short_name' => $name, 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => $order, 'is_active' => true]);

            return ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => $name.'A', 'max_students' => 40, 'is_active' => true]);
        };
        $this->priced = $mk('Form 1', 1);
        $this->unpriced = $mk('Form 2', 2);
        $tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true, 'is_mandatory' => true]);
        FeeStructure::create(['branch_id' => $this->branch->id, 'form_id' => $this->priced->form_id, 'fee_category_id' => $tuition->id, 'amount' => 100000, 'academic_session_id' => $this->year->id]);
    }

    /**
     * Enrol through a web request, as a person does; the warning is for them,
     * so it is not raised outside a request (an import, a seeder, a setUp).
     */
    private function enrolByHand(array $pupils): \Illuminate\Testing\TestResponse
    {
        \Illuminate\Support\Facades\Route::middleware('web')->post('/_test/enrol', function () use ($pupils) {
            foreach ($pupils as [$first, $section]) {
                $this->enrol($first, $section);
            }

            return redirect('/');
        });

        return $this->post('/_test/enrol');
    }

    private function enrol(string $first, ClassSection $section): StudentEnrollment
    {
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Parent '.$first, 'guardian_phone' => '677000000', 'emergency_contact_name' => 'Parent', 'emergency_contact_phone' => '677000000']);
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS'.random_int(1000, 9999), 'first_name' => $first, 'last_name' => 'PUPIL',
            'date_of_birth' => '2014-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2026-09-07']);

        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $this->year->id,
            'term_id' => $this->term->id, 'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
    }

    public function test_a_billing_that_fails_is_told_to_whoever_enrols(): void
    {
        StudentFee::creating(function () {
            throw new \RuntimeException('database went away');
        });

        $this->enrolByHand([['Bih', $this->priced]]);

        $this->assertSame(0, StudentFee::count(), 'the forced failure billed nothing');
        $this->assertStringContainsString('Bih PUPIL', (string) session('warning'));
        $this->assertStringContainsString('not billed', (string) session('warning'));
    }

    public function test_a_class_with_no_fee_structure_is_told_too(): void
    {
        $this->enrolByHand([['Ada', $this->unpriced], ['Che', $this->unpriced]]);

        $warning = (string) session('warning');
        $this->assertStringContainsString('Ada PUPIL', $warning);
        $this->assertStringContainsString('Che PUPIL', $warning);
        $this->assertStringContainsString('Form 2', $warning);
        $this->assertStringContainsString('2 students', $warning);
    }

    public function test_a_pupil_billed_normally_raises_no_warning(): void
    {
        $this->enrolByHand([['Bih', $this->priced]]);

        $this->assertSame(1, StudentFee::count());
        $this->assertNull(session('warning'));
    }

    public function test_an_enrolment_outside_a_request_raises_no_toast_but_is_still_listed(): void
    {
        $this->enrol('Ada', $this->unpriced); // as an import or a seeder would

        $this->assertNull(session('warning'), 'nobody to tell');
        $this->assertStringContainsString('Ada PUPIL', json_encode(app(ConfigurationHealthService::class)->report()['warnings']));
    }

    public function test_configuration_health_lists_this_years_enrolments_with_no_fee(): void
    {
        $this->enrol('Bih', $this->priced);
        $this->enrol('Ada', $this->unpriced);

        $warnings = collect(app(ConfigurationHealthService::class)->report()['warnings']);
        $found = $warnings->first(fn ($w) => str_contains(json_encode($w), 'no fee'));
        $this->assertNotNull($found, 'listed in Configuration Health: '.json_encode($warnings->all()));
        $this->assertStringContainsString('Ada PUPIL', json_encode($found));
        $this->assertStringNotContainsString('Bih PUPIL', json_encode($found));
    }

    /** The clerk never sees raw SQL; it stays in the log (review A3). */
    public function test_the_clerk_is_not_shown_the_raw_error(): void
    {
        StudentFee::creating(function () {
            throw new \RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        });

        $this->enrolByHand([['Bih', $this->priced]]);

        $warning = (string) session('warning');
        $this->assertStringContainsString('see Configuration Health', $warning);
        $this->assertStringNotContainsString('SQLSTATE', $warning);
    }

    /** A whole class moved at once: grouped by reason, ten names then "and N more" (review A4). */
    public function test_a_whole_class_is_summed_up_not_listed_in_full(): void
    {
        $this->enrolByHand(array_map(fn ($i) => ['Pupil'.$i, $this->unpriced], range(1, 12)));

        $warning = (string) session('warning');
        $this->assertStringContainsString('12 students enrolled but not billed', $warning);
        $this->assertSame(1, substr_count($warning, 'No fee structure for Form 2'), 'the reason once, not twelve times');
        $this->assertStringContainsString('Pupil10 PUPIL', $warning);
        $this->assertStringNotContainsString('Pupil11 PUPIL', $warning);
        $this->assertStringContainsString('and 2 more', $warning);
    }
}
