<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\DefaultAccountMapping;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentCredit;
use App\Models\StudentCreditRefund;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\PaymentAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Student credit in the ledger, through the real screens: the relevant parts
 * of paxhitestbed's scripts/student_credit_ledger_test.php ported
 * (2026-11-25).
 *
 * An overpayment is held on 419, used on another fee (reviewed), that use
 * reversed and made again, a refund requested and rejected, another
 * requested, approved and paid from the till (Dr 419 / Cr 571), and a last
 * one paid from the bank (Cr 521). After every step the ledger and the cash
 * books must have moved exactly as the step should move them (LedgerSteps).
 */
class StudentCreditLedgerTest extends TestCase
{
    use LedgerSteps;
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private FiscalYear $year;
    private array $a = [];
    private PaymentAccount $bank;
    private PaymentAccount $till;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-05 10:00'));

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year = FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $this->year->generatePeriods();

        foreach ([
            ['101', 'equity', 'credit', 'Capital'], ['419', 'liability', 'credit', 'Student advances'],
            ['521', 'asset', 'debit', 'Bank'], ['571', 'asset', 'debit', 'Cash'], ['701', 'revenue', 'credit', 'Tuition'],
        ] as [$code, $type, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => (int) $code[0], 'account_type' => $type, 'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }

        $type = PaymentAccountType::firstOrCreate(['slug' => 'cash'], ['branch_id' => $this->branch->id, 'title' => 'Cash', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Bank', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        $this->till = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Till', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['571']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);

        foreach ([
            'student_credit' => ['571', '419'], 'credit_applied' => ['419', '701'], 'credit_refund' => ['419', '571'],
        ] as $mapping => [$debit, $credit]) {
            DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => $mapping, 'category_id' => null,
                'debit_account_id' => $this->a[$debit]->id, 'credit_account_id' => $this->a[$credit]->id, 'status' => 'active']);
        }
    }

    private function pupil(): StudentEnrollment
    {
        $year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Pat Parent', 'guardian_phone' => '677000000', 'emergency_contact_name' => 'Pat Parent', 'emergency_contact_phone' => '677000000']);
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS260001', 'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2026-09-07']);

        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2026-09-07', 'status' => 'active']);
    }

    private function fee(StudentEnrollment $enrollment, string $name, float $amount): StudentFee
    {
        $category = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3)), 'is_active' => true, 'is_mandatory' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $category->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['701']->id, 'status' => 'active']);

        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'fee_category_id' => $category->id,
            'original_amount' => $amount, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid']);
    }

    public function test_a_credits_life_keeps_the_ledger_and_the_cash_books_true(): void
    {
        $this->step('0. Capital paid into the bank', function () {
            app(PaymentAccountService::class)->credit($this->bank->fresh(), 100000, ['transaction_date' => '2026-01-02', 'title' => 'Capital', 'reference_type' => 'deposit']);
            $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-01-02', 'journal_type' => 'opening', 'description' => 'Capital', 'lines' => [
                ['account_id' => $this->a['521']->id, 'debit' => 100000], ['account_id' => $this->a['101']->id, 'credit' => 100000],
            ]])->assertRedirect();
            $this->post(route('admin.journal-entries.post', JournalEntry::firstOrFail()), ['reviewed' => 1])->assertSessionHas('success');
        }, ['521' => 100000, '101' => -100000], ['Bank' => 100000]);

        $pupil = $this->pupil();
        $tuition = $this->fee($pupil, 'Tuition', 200000);

        // ── An overpayment is held on 419, not earned ──
        $this->step('1. 250,000 paid in cash against a 200,000 fee: 50,000 held on 419', function () use ($tuition) {
            $this->postJson(route('admin.collect-fees.store-payment'), ['student_fee_id' => $tuition->id, 'amount' => 250000, 'payment_method' => 'cash',
                'payment_date' => '2026-10-05', 'payment_account_id' => $this->till->id, 'accept_credit' => 1])->assertOk();
        }, ['571' => 250000, '701' => -200000, '419' => -50000], ['Till' => 250000]);
        $credit = StudentCredit::firstOrFail();
        $this->assertEquals(50000, (float) $credit->balance);

        // ── Used on another fee, reviewed ──
        $exam = $this->fee($pupil, 'Exam', 30000);
        $apply = ['student_enrollment_id' => $pupil->id, 'student_fee_id' => $exam->id];
        $this->step('2a. Using the credit without the review is refused', function () use ($apply) {
            $this->post(route('admin.student-credits.apply'), $apply)->assertSessionHasErrors('reviewed');
        }, []);
        $this->step('2b. The review shows 419 releasing to income and saves nothing', function () use ($apply) {
            $this->dryRun(route('admin.student-credits.apply'), $apply)->assertOk()->assertSee('data-ok="1"', false)->assertSee('419')->assertSee('701');
        }, []);
        $this->assertEquals(50000, (float) $credit->fresh()->balance);
        $this->assertSame(0, Payment::where('payment_method', 'student_credit')->count());

        $this->step('2. 30,000 of the credit settles the exam fee: 419 to income, no cash', function () use ($apply) {
            $this->post(route('admin.student-credits.apply'), $apply + ['reviewed' => 1])->assertSessionHas('success');
        }, ['419' => 30000, '701' => -30000]);
        $this->assertEquals(20000, (float) $credit->fresh()->balance);
        $this->assertEquals(0, (float) $exam->fresh()->balance);
        $use = Payment::where('payment_method', 'student_credit')->firstOrFail();

        // ── That use undone, through the payment, then made again ──
        $this->step('3. The credit payment reversed: 419 holds 50,000 again', function () use ($use) {
            $this->post(route('admin.payments.reverse', $use), ['reason' => 'Applied to the wrong fee'])->assertSessionHas('success');
        }, ['419' => -30000, '701' => 30000]);
        $this->assertEquals(50000, (float) $credit->fresh()->balance);
        $this->assertEquals(30000, (float) $exam->fresh()->balance);

        $this->step('4. Applied again', function () use ($apply) {
            $this->post(route('admin.student-credits.apply'), $apply + ['reviewed' => 1])->assertSessionHas('success');
        }, ['419' => 30000, '701' => -30000]);
        $this->assertEquals(20000, (float) $credit->fresh()->balance);

        // ── A refund requested, then rejected: nothing moves ──
        $this->step('5. A refund of 20,000 requested, then rejected', function () use ($credit) {
            $this->post(route('admin.student-credits.refunds.request', $credit), ['amount' => 20000, 'reason' => 'Family moving away'])->assertSessionHas('success');
            $refund = StudentCreditRefund::latest('id')->firstOrFail();
            $this->post(route('admin.student-credits.refunds.reject', $refund), ['rejection_reason' => 'Wait for the end of term'])->assertSessionHas('success');
        }, []);
        $this->assertSame('rejected', StudentCreditRefund::firstOrFail()->status);
        $this->assertEquals(20000, (float) $credit->fresh()->balance);

        // ── Requested, approved, paid from the till ──
        $this->step('6. 15,000 requested and approved: still nothing moves', function () use ($credit) {
            $this->post(route('admin.student-credits.refunds.request', $credit), ['amount' => 15000, 'reason' => 'Family moving away'])->assertSessionHas('success');
            $this->post(route('admin.student-credits.refunds.approve', StudentCreditRefund::latest('id')->firstOrFail()))->assertSessionHas('success');
        }, []);
        $refund = StudentCreditRefund::latest('id')->firstOrFail();
        $this->assertSame('approved', $refund->status);

        $pay = ['method' => 'cash', 'payment_account_id' => $this->till->id, 'note' => 'Handed to the mother'];
        $this->step('7a. Paying without the review is refused', function () use ($refund, $pay) {
            $this->post(route('admin.student-credits.refunds.process', $refund), $pay)->assertSessionHasErrors('reviewed');
        }, []);
        $this->step('7b. Paying with no cash box named is refused: 571 is kept as the till\'s book', function () use ($refund) {
            $this->post(route('admin.student-credits.refunds.process', $refund), ['method' => 'cash', 'reviewed' => 1])->assertSessionHasErrors('payment_account_id');
        }, []);
        $this->assertStringContainsString('cash box', session('errors')->first('payment_account_id'));
        $this->step('7c. The review shows Dr 419 / Cr 571 and saves nothing', function () use ($refund, $pay) {
            $this->dryRun(route('admin.student-credits.refunds.process', $refund), $pay)->assertOk()->assertSee('data-ok="1"', false)->assertSee('419')->assertSee('571');
        }, []);
        $this->assertSame('approved', $refund->fresh()->status);

        $entry = $this->step('7. 15,000 paid from the till: Dr 419 / Cr 571, out of the till\'s book', function () use ($refund, $pay) {
            $this->post(route('admin.student-credits.refunds.process', $refund), $pay + ['reviewed' => 1])
                ->assertSessionHas('success')->assertSessionMissing('error');
        }, ['419' => 15000, '571' => -15000], ['Till' => -15000])->sole();
        $this->assertSame('credit_refund', $entry->reference_type);
        $this->assertSame($refund->id, (int) $entry->reference_id);
        $this->assertEquals(15000, (float) $entry->lines->firstWhere('account_id', $this->a['419']->id)->debit);
        $this->assertEquals(15000, (float) $entry->lines->firstWhere('account_id', $this->a['571']->id)->credit);
        $this->assertSame('processed', $refund->fresh()->status);
        $this->assertEquals(5000, (float) $credit->fresh()->balance);
        $this->assertSame(1, PaymentAccountTransaction::where('reference_type', 'credit_refund')->where('reference_id', $refund->id)->count());

        $this->step('8. Paying it again moves nothing', function () use ($refund, $pay) {
            $this->post(route('admin.student-credits.refunds.process', $refund), $pay + ['reviewed' => 1])->assertSessionHas('error');
        }, []);

        // ── The rest from the bank ──
        $this->step('9. The last 5,000 paid by transfer from the bank: Cr 521', function () use ($credit) {
            $this->post(route('admin.student-credits.refunds.request', $credit), ['amount' => 5000, 'reason' => 'Family moving away'])->assertSessionHas('success');
            $last = StudentCreditRefund::latest('id')->firstOrFail();
            $this->post(route('admin.student-credits.refunds.approve', $last))->assertSessionHas('success');
            $this->post(route('admin.student-credits.refunds.process', $last), ['method' => 'bank_transfer', 'reference' => 'TRF-9',
                'payment_account_id' => $this->bank->id, 'reviewed' => 1])->assertSessionHas('success')->assertSessionMissing('error');
        }, ['419' => 5000, '521' => -5000], ['Bank' => -5000]);

        // ── The money is conserved ──
        $ledger = $this->ledger();
        $this->assertEquals(0.0, $ledger['419'] ?? 0.0, '419 holds nothing once the credit is used and refunded');
        $this->assertEquals(-230000.0, $ledger['701'], 'income is what the fees were worth: 200,000 + 30,000');
        $this->assertEquals(250000.0 - 15000.0, $ledger['571'], 'the till keeps what was paid less what was handed back');
        $this->assertEquals(0.0, (float) $credit->fresh()->balance);

        $this->get(route('admin.student-credits.index'))->assertOk();
        $this->get(route('admin.student-credits.show', $credit))->assertOk()->assertSee('TRF-9');
    }

    /** A credit saved before its rule existed is posted from the Unmapped screen, as Ledger Health advises. */
    public function test_a_credit_saved_before_its_rule_is_posted_from_the_unmapped_screen(): void
    {
        $rule = DefaultAccountMapping::where('mapping_type', 'student_credit')->firstOrFail();
        $rule->update(['status' => 'inactive']);

        $pupil = $this->pupil();
        $tuition = $this->fee($pupil, 'Tuition', 200000);
        $this->postJson(route('admin.collect-fees.store-payment'), ['student_fee_id' => $tuition->id, 'amount' => 250000, 'payment_method' => 'cash',
            'payment_date' => '2026-10-05', 'payment_account_id' => $this->till->id, 'accept_credit' => 1])->assertOk();
        $credit = StudentCredit::firstOrFail();

        $unposted = fn () => collect(app(\App\Services\Accounting\LedgerHealth::class)->checks())->firstWhere('key', 'unposted_sources')['count'];
        $this->assertSame(1, $unposted(), 'the credit is listed as not in the ledger');
        $this->get(route('admin.account-mappings.unmapped'))->assertOk()->assertSee('Student credit');
        $this->assertEqualsWithDelta(0, $this->ledger()['419'] ?? 0, 0.01);

        $rule->update(['status' => 'active']);
        $this->post(route('admin.account-mappings.post-unmapped'), ['reviewed' => 1])->assertSessionHas('success');

        $this->assertEqualsWithDelta(-50000, $this->ledger()['419'], 0.01, 'the credit is held on 419');
        $this->assertEqualsWithDelta(250000, $this->ledger()['571'], 0.01, 'all the cash is in the till account');
        $entry = JournalEntry::where('reference_type', 'student_credit')->where('reference_id', $credit->id)->sole();
        $this->assertSame('2026-10-05', $entry->entry_date->toDateString(), 'posted on the day the money came in');
        $this->assertSame(0, $unposted());

        $this->post(route('admin.account-mappings.post-unmapped'), ['reviewed' => 1])->assertSessionHas('success');
        $this->assertSame(1, JournalEntry::where('reference_type', 'student_credit')->count(), 'posting again adds nothing');
    }

    /** paxhitestbed's credit audit, "fees paid with no receipt on file", as a Ledger Health check. */
    public function test_a_fee_marked_paid_beyond_its_receipts_is_flagged(): void
    {
        $pupil = $this->pupil();
        $tuition = $this->fee($pupil, 'Tuition', 200000);
        $exam = $this->fee($pupil, 'Exam', 30000);
        $this->postJson(route('admin.collect-fees.store-payment'), ['student_fee_id' => $tuition->id, 'amount' => 250000, 'payment_method' => 'cash',
            'payment_date' => '2026-10-05', 'payment_account_id' => $this->till->id, 'accept_credit' => 1])->assertOk();

        $check = fn () => collect(app(\App\Services\Accounting\LedgerHealth::class)->checks())->firstWhere('key', 'fees_without_receipts');
        $this->assertSame(0, $check()['count'], 'every paid franc has its receipt, the over-payment spread included');

        // A fee assigned later, then marked paid by hand, with no receipt behind it.
        $sports = $this->fee($pupil, 'Sports', 30000);
        \Illuminate\Support\Facades\DB::table('student_fees')->where('id', $sports->id)->update(['paid_amount' => 30000, 'balance' => 0, 'status' => 'paid']);
        $flagged = $check();
        $this->assertSame(1, $flagged['count']);
        $this->assertStringContainsString('30,000.00', $flagged['rows'][0]->detail);
        $this->get(route('admin.accounting-reports.ledger-health'))->assertOk()->assertSee('Every fee marked paid is backed by its receipts');
    }
}
