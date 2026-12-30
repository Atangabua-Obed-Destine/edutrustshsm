<?php

namespace Tests\Feature\Admin;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ClassSection;
use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPaySetting;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * How months get filed: never the unfinished one, never twice when nothing
 * changed, and a conflict refiled openly rather than left failed in the outbox.
 */
class EdutrustPayReportCommandTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-07 10:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'ST JEROME', 'is_active' => true]);

        EdutrustPaySetting::create([
            'branch_id' => $this->branch->id,
            'enabled' => true,
            'endpoint' => 'https://console.example.test',
            'institution_ref' => '11111111-1111-4111-8111-111111111111',
            'key_id' => 'etp_test',
            'secret_ciphertext' => 'a-test-secret-of-sufficient-length',
        ]);
    }

    public function test_months_end_at_the_last_complete_month(): void
    {
        Http::fake(['*' => Http::response(['status' => 'accepted'], 202)]);

        $this->artisan('edutrustpay:report --months=2 --send');

        $this->assertSame(
            ['2026-09', '2026-10'],
            EdutrustPayOutbox::where('kind', 'report')->orderBy('period')->pluck('period')->all(),
            'November has not finished and must not be filed.'
        );
    }

    public function test_to_date_files_the_month_in_progress_as_provisional_then_final(): void
    {
        Http::fake(['*' => Http::response(['status' => 'accepted'], 202)]);

        $this->artisan('edutrustpay:report --months=2 --to-date --send');

        $this->assertSame(
            ['2026-09', '2026-10', '2026-11'],
            EdutrustPayOutbox::where('kind', 'report')->orderBy('period')->pluck('period')->all()
        );
        $november = EdutrustPayOutbox::where('kind', 'report')->where('period', '2026-11')->sole();
        $this->assertSame('provisional', json_decode($november->payload, true)['status']);

        // Once November is well over, the nightly run files it again as final.
        $this->travelTo('2026-12-15 03:00:00');
        $this->artisan('edutrustpay:report --months=3 --to-date --send');

        $latest = EdutrustPayOutbox::where('kind', 'report')->where('period', '2026-11')->orderByDesc('sequence')->first();
        $this->assertSame(2, (int) $latest->sequence);
        $this->assertSame('final', json_decode($latest->payload, true)['status']);
        $this->assertSame(EdutrustPayOutbox::DELIVERED, $latest->status);
    }

    public function test_an_unchanged_month_is_not_filed_again(): void
    {
        Http::fake(['*' => Http::response(['status' => 'accepted'], 202)]);

        $this->artisan('edutrustpay:report 2026-10 --send');
        $this->travel(1)->days();
        $this->artisan('edutrustpay:report 2026-10 --send');

        $this->assertSame(1, EdutrustPayOutbox::where('period', '2026-10')->count());
    }

    public function test_a_conflict_is_refiled_at_the_next_sequence(): void
    {
        // A system with nothing in it does not take the console's figures away
        // (EdutrustPayNightlyTest); this one has a fee of October.
        $this->billAFee();

        Http::fakeSequence()
            ->push(['error' => 'sequence_conflict', 'current_sequence' => 3], 409)
            ->push(['status' => 'accepted'], 202);

        $this->artisan('edutrustpay:report 2026-10 --send');

        $latest = EdutrustPayOutbox::where('period', '2026-10')->orderByDesc('sequence')->first();

        $this->assertSame(4, (int) $latest->sequence);
        $this->assertSame(EdutrustPayOutbox::DELIVERED, $latest->status);
    }

    public function test_a_rejected_month_is_sent_again_on_the_next_run(): void
    {
        Http::fakeSequence()
            ->push(['error' => 'unauthorized'], 401)
            ->push(['status' => 'accepted'], 202);

        $this->artisan('edutrustpay:report 2026-10 --send');
        $this->assertSame(EdutrustPayOutbox::FAILED, EdutrustPayOutbox::where('period', '2026-10')->first()->status);

        // The key has been fixed since: the same month goes through at the same sequence.
        $this->artisan('edutrustpay:report 2026-10 --send');

        $row = EdutrustPayOutbox::where('period', '2026-10')->sole();
        $this->assertSame(EdutrustPayOutbox::DELIVERED, $row->status);
        $this->assertSame(1, (int) $row->sequence);
    }

    public function test_a_second_run_does_not_repeat_what_the_first_one_said_is_missing(): void
    {
        $other = Branch::create(['code' => 'OTHER', 'name' => 'OTHER CAMPUS', 'is_active' => true]);
        EdutrustPaySetting::create(['branch_id' => $other->id, 'enabled' => true, 'endpoint' => 'https://console.example.test', 'institution_ref' => '22222222-2222-4222-8222-222222222222',
            'key_id' => 'etp_other', 'secret_ciphertext' => 'another-secret-of-sufficient-length']);
        $says = function (Branch $branch) {
            Artisan::call('edutrustpay:report', ['period' => '2026-10', '--branch' => $branch->id, '--dry-run' => true]);

            return Artisan::output();
        };

        $this->assertStringContainsString("Not in {$this->branch->name}'s report for 2026-10", $says($this->branch));

        // As when the hourly delivery prepares two branches again, one after the other.
        $second = $says($other);
        $this->assertStringContainsString("Not in OTHER CAMPUS's report for 2026-10", $second);
        $this->assertStringNotContainsString($this->branch->name, $second);
    }

    private function billAFee(): void
    {
        $of = ['branch_id' => $this->branch->id];
        $session = AcademicSession::create($of + ['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create($of + ['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-01', 'end_date' => '2026-12-18', 'is_current' => true]);
        $form = Form::create($of + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $class = ClassSection::create($of + ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $student = Student::create($of + ['student_id' => 'TS1', 'first_name' => 'Anne', 'last_name' => 'Pupil', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-01']);
        $enrolment = StudentEnrollment::create($of + ['student_id' => $student->id, 'academic_session_id' => $session->id, 'term_id' => $term->id, 'class_section_id' => $class->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-01', 'status' => 'active']);
        $category = FeeCategory::create($of + ['name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true, 'is_mandatory' => true]);

        $fee = StudentFee::create($of + ['student_enrollment_id' => $enrolment->id, 'fee_category_id' => $category->id, 'original_amount' => 50000, 'discount_amount' => 0,
            'waiver_amount' => 0, 'net_amount' => 50000, 'paid_amount' => 0, 'balance' => 50000, 'status' => 'unpaid']);
        $fee->forceFill(['created_at' => '2026-10-05 09:00:00'])->save();
    }
}
