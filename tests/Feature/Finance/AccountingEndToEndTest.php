<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\DefaultAccountMapping;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\SchoolSetting;
use App\Models\StaffBankAccount;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\TaxSetting;
use App\Models\Term;
use App\Models\User;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\LedgerHealth;
use App\Services\CashFlowStatementService;
use App\Services\PaymentAccountService;
use App\Services\PaymentReversalService;
use App\Services\TaxRemittanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A school's year of money, step by step, through the screens and services
 * the bursar uses, with every statement checked after every step: the trial
 * balance, the balance sheet, the income statement, the cash flow, the
 * ledger health checks and each cash book against its ledger account.
 * Modelled on paxhitestbed's accounting_e2e_run (agreed 2026-11-23).
 */
class AccountingEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private array $a = [];
    private PaymentAccount $bank;
    private PaymentAccount $till;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        // The year the books below are kept in: run in another, the day's entries fall outside it.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-10 10:00'));
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();

        foreach ([
            ['101', 1, 'credit', 'Capital'], ['131', 1, 'credit', 'Result: profit'], ['139', 1, 'debit', 'Result: loss'],
            ['215', 2, 'debit', 'Equipment'], ['411', 4, 'debit', 'Pupils'], ['419', 4, 'credit', 'Student advances'],
            ['425', 4, 'debit', 'Staff advances'], ['428', 4, 'credit', 'Deductions owed'], ['431', 4, 'credit', 'CNPS'],
            ['447', 4, 'credit', 'State taxes'], ['521', 5, 'debit', 'Bank'], ['571', 5, 'debit', 'Cash'],
            ['601', 6, 'debit', 'Supplies'], ['661', 6, 'debit', 'Salaries'], ['664', 6, 'debit', 'Social charges'],
            ['701', 7, 'credit', 'Tuition'], ['758', 7, 'credit', 'Other income'],
        ] as [$code, $class, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => ['1' => 'equity', '2' => 'asset', '4' => $normal === 'debit' ? 'asset' : 'liability', '5' => 'asset', '6' => 'expense', '7' => 'revenue'][(string) $class],
                'normal_balance' => $normal, 'is_active' => true]);
        }

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Bank', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        $this->till = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Till', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['571']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);

        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'IRPP', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['447']->id]);
        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'CNPS', 'tax_type' => 1, 'percentage' => 4.2, 'employer_percentage' => 4.2, 'paid_by' => 'both', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['431']->id]);
        \App\Models\DeductionType::create(['branch_id' => $this->branch->id, 'title' => 'Union dues', 'liability_account_id' => $this->a['428']->id, 'status' => true]);
    }

    /** Every statement and check, after every step. */
    private function assertBooksHold(string $step, string $asOf = '2026-12-31'): void
    {
        $statements = app(FinancialStatements::class);
        $raw = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->selectRaw('COALESCE(SUM(l.debit), 0) as d, COALESCE(SUM(l.credit), 0) as c')->first();
        $this->assertEqualsWithDelta((float) $raw->d, (float) $raw->c, 0.01, "$step: the ledger balances");

        $tb = $statements->trialBalance(null, $asOf);
        $this->assertEqualsWithDelta($tb['totals']['closing_debit'], $tb['totals']['closing_credit'], 0.01, "$step: trial balance");

        $sheet = $statements->balanceSheet($asOf);
        $this->assertTrue($sheet['balanced'], "$step: balance sheet balances");

        $is = $statements->incomeStatement('2026-01-01', $asOf);
        $this->assertEqualsWithDelta($is['netResult'], $sheet['currentResult'], 0.01, "$step: income statement = result on the balance sheet");

        $cash = app(CashFlowStatementService::class)->statement('2026-01-01', $asOf);
        $this->assertTrue($cash['balanced'], "$step: cash flow explains the change in cash");
        $result = collect($cash['sections']['operating']['items'])->firstWhere('key', 'net_result');
        $this->assertEqualsWithDelta($is['netResult'], $result['amount'], 0.01, "$step: cash flow result line");

        foreach (app(LedgerHealth::class)->checks() as $check) {
            if ($check['key'] !== 'unposted_sources') {
                $this->assertSame(0, $check['count'], "$step: ledger health '{$check['key']}': ".json_encode($check['rows']));
            }
        }
    }

    private function feeSetup(): StudentFee
    {
        $year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => '2026-01-05', 'end_date' => '2026-03-31', 'is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true, 'is_mandatory' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $tuition->id, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['701']->id, 'status' => 'active']);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'student_credit', 'category_id' => null, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['419']->id, 'status' => 'active']);

        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Pat Parent', 'guardian_phone' => '677000000', 'emergency_contact_name' => 'Pat Parent', 'emergency_contact_phone' => '677000000']);
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS260001', 'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2025-09-07']);
        $enrollment = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2025-09-07', 'status' => 'active']);

        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'fee_category_id' => $tuition->id,
            'original_amount' => 150000, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => 150000, 'paid_amount' => 0, 'balance' => 150000, 'status' => 'unpaid']);
    }

    public function test_a_year_of_school_money_keeps_every_statement_true(): void
    {
        // 0. Opening: capital in the bank, on the book and in the ledger.
        app(PaymentAccountService::class)->credit($this->bank->fresh(), 2000000, ['transaction_date' => '2026-01-02', 'title' => 'Capital']);
        $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-01-02', 'journal_type' => 'opening', 'lines' => [
            ['account_id' => $this->a['521']->id, 'debit' => 2000000], ['account_id' => $this->a['101']->id, 'credit' => 2000000],
        ]])->assertRedirect();
        $this->post(route('admin.journal-entries.post', \App\Models\JournalEntry::firstOrFail()), ['reviewed' => 1]);
        $this->assertBooksHold('opening');

        // 1. A fee receipt into the till, paying a little more than owed.
        $fee = $this->feeSetup();
        $this->postJson(route('admin.collect-fees.store-payment'), ['student_fee_id' => $fee->id, 'amount' => 160000, 'payment_method' => 'cash',
            'payment_date' => '2026-02-10', 'payment_account_id' => $this->till->id, 'accept_credit' => 1])->assertOk();
        $this->assertEqualsWithDelta(150000, (float) $this->a['701']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(10000, (float) $this->a['419']->postedBalance(), 0.01, 'the over-payment is owed to the family');
        $this->assertBooksHold('fee receipt');

        // 2. Other income into the bank.
        $hall = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $hall->id, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);
        Income::create(['branch_id' => $this->branch->id, 'category_id' => $hall->id, 'title' => 'Hall', 'amount' => 50000, 'date' => '2026-02-20', 'status' => true, 'payment_account_id' => $this->bank->id]);
        app(PaymentAccountService::class)->credit($this->bank->fresh(), 50000, ['transaction_date' => '2026-02-20', 'title' => 'Hall', 'reference_type' => 'income']);
        $this->assertBooksHold('income');

        // 3. Supplies and equipment, paid from the bank.
        $supplies = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Supplies', 'slug' => 'supplies', 'status' => true]);
        $equipment = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Equipment', 'slug' => 'equipment', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $supplies->id, 'debit_account_id' => $this->a['601']->id, 'credit_account_id' => $this->a['571']->id, 'status' => 'active']);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $equipment->id, 'debit_account_id' => $this->a['215']->id, 'credit_account_id' => $this->a['571']->id, 'status' => 'active']);
        $chalk = Expense::create(['branch_id' => $this->branch->id, 'category_id' => $supplies->id, 'title' => 'Chalk', 'amount' => 30000, 'date' => '2026-03-01', 'status' => true, 'payment_account_id' => $this->bank->id]);
        Expense::create(['branch_id' => $this->branch->id, 'category_id' => $equipment->id, 'title' => 'Projector', 'amount' => 400000, 'date' => '2026-03-02', 'status' => true, 'payment_account_id' => $this->bank->id]);
        app(PaymentAccountService::class)->debit($this->bank->fresh(), 430000, ['transaction_date' => '2026-03-02', 'title' => 'Chalk and projector', 'reference_type' => 'expense']);
        $this->assertEqualsWithDelta(400000, (float) $this->a['215']->postedBalance(), 0.01, 'equipment is an asset, not a cost');
        $this->assertBooksHold('expenses');

        // 4. The till's takings banked.
        $this->post(route('admin.payment-account-transfer.store'), ['reviewed' => 1, 'from_account_id' => $this->till->id, 'to_account_id' => $this->bank->id, 'amount' => 100000, 'transfer_date' => '2026-03-05'])->assertRedirect();
        $this->assertBooksHold('transfer');

        // 5. A salary advance, then a payroll that repays part of it.
        $staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'email' => 'sam@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true, 'staff_id' => 'ST001', 'basic_salary' => 200000, 'salary_type' => 1]);
        StaffBankAccount::create(['user_id' => $staff->id, 'bank_name' => 'Afriland', 'account_name' => 'Sam Staff', 'account_number' => '0001']);
        $this->post(route('admin.staff-loans.store'), ['reviewed' => 1, 'user_id' => $staff->id, 'kind' => 'advance', 'amount' => 50000, 'instalment' => 20000,
            'start_month' => '2026-03', 'given_on' => '2026-03-06', 'payment_account_id' => $this->bank->id])->assertSessionHas('success');
        $loan = \App\Models\StaffLoan::firstOrFail();
        $this->assertBooksHold('advance');

        $this->post(route('admin.payroll.store', $staff), ['salary_month' => '2026-03', 'deductions' => [
            ['title' => 'Union dues', 'amount' => 3000], ['title' => $loan->title, 'amount' => 20000, 'staff_loan_id' => $loan->id],
        ]])->assertSessionHas('success');
        $payroll = Payroll::firstOrFail();
        $pay = fn () => $this->post(route('admin.payroll.pay', $payroll), ['reviewed' => 1, 'payment_method' => 'Bank', 'payment_account_id' => $this->bank->id, 'pay_date' => '2026-03-31']);
        $pay()->assertSessionHas('success');
        $this->assertBooksHold('payroll paid');

        // 6. Un-paid by mistake, then paid again.
        $this->post(route('admin.payroll.unpay', $payroll), ['reviewed' => 1])->assertSessionHas('success');
        $this->assertBooksHold('payroll un-paid');
        $pay()->assertSessionHas('success');
        $this->assertEquals(30000, $loan->fresh()->balance());
        $this->assertBooksHold('payroll re-paid');

        // 7. March's income tax paid to the State from the bank.
        app(TaxRemittanceService::class)->record(['liability_account_id' => $this->a['447']->id, 'source_account_id' => $this->a['521']->id,
            'salary_month' => '2026-03', 'amount' => 20000, 'payment_date' => '2026-04-10', 'payment_account_id' => $this->bank->id]);
        $this->assertEqualsWithDelta(0, (float) $this->a['447']->postedBalance(), 0.01, 'the State is paid in full');
        $this->assertBooksHold('tax remittance');

        // 8. An expense entered in error, deleted.
        $chalk->delete();
        app(PaymentAccountService::class)->credit($this->bank->fresh(), 30000, ['transaction_date' => '2026-04-11', 'title' => 'Chalk deleted']);
        $this->assertEqualsWithDelta(0, (float) $this->a['601']->postedBalance(), 0.01);
        $this->assertBooksHold('expense deleted');

        // 9. The fee receipt reversed (the cheque bounced).
        app(PaymentReversalService::class)->reverse(Payment::firstOrFail(), 'Bounced');
        $this->assertEqualsWithDelta(0, (float) $this->a['701']->postedBalance(), 0.01);
        $this->assertEqualsWithDelta(0, (float) $this->a['419']->postedBalance(), 0.01);
        $this->assertBooksHold('receipt reversed');

        // Each cash book still agrees with its ledger account.
        $this->assertEqualsWithDelta((float) $this->bank->fresh()->current_balance, (float) $this->a['521']->postedBalance(), 0.01, 'bank book = 521');
        $this->assertEqualsWithDelta((float) $this->till->fresh()->current_balance, (float) $this->a['571']->postedBalance(), 0.01, 'till book = 571');
    }
}
