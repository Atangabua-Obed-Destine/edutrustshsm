<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetAllocation;
use App\Models\BudgetLine;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\DefaultAccountMapping;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Payroll;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\Accounting\FinancialHealth;
use App\Services\Accounting\FinancialStatements;
use App\Services\BudgetReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Financial health reads the posted ledger and agrees with the statements;
 * the budget reconciliation names every known difference between the sheet
 * and the ledger and leaves nothing unexplained.
 */
class FinancialHealthTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private array $a = [];

    private ?StudentEnrollment $enrollment = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();

        foreach ([
            ['101', 1, 'credit', 'Capital'], ['284', 2, 'credit', 'Accumulated depreciation'],
            ['419', 4, 'credit', 'Student advances'], ['521', 5, 'debit', 'Bank'], ['571', 5, 'debit', 'Cash'],
            ['601', 6, 'debit', 'Supplies'], ['661', 6, 'debit', 'Salaries'], ['681', 6, 'debit', 'Depreciation'],
            ['701', 7, 'credit', 'Tuition'],
        ] as [$code, $class, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => ['1' => 'equity', '2' => 'asset', '4' => 'liability', '5' => 'asset', '6' => 'expense', '7' => 'revenue'][(string) $class],
                'normal_balance' => $normal, 'is_active' => true]);
        }
    }

    /** A posted entry. @param array<int, array{0: string, 1: float, 2: float}> $lines [code, debit, credit] */
    private function book(string $date, array $lines, ?string $referenceType = null, string $type = 'general'): JournalEntry
    {
        $entry = JournalEntry::create([
            'branch_id' => $this->branch->id, 'entry_number' => JournalEntry::generateEntryNumber($date), 'entry_date' => $date,
            'fiscal_year_id' => FiscalYear::forDate($date)?->id, 'journal_type' => $type, 'description' => 'Test entry',
            'reference_type' => $referenceType, 'reference_id' => $referenceType ? 1 : null, 'is_system_generated' => $referenceType !== null,
        ]);
        foreach ($lines as $i => [$code, $debit, $credit]) {
            $entry->lines()->create(['account_id' => $this->a[$code]->id, 'line_number' => $i + 1, 'debit' => $debit, 'credit' => $credit]);
        }
        $entry->post();

        return $entry;
    }

    /** The first quarter of 2026, posted by hand. */
    private function firstQuarter(): void
    {
        $this->book('2026-01-02', [['521', 1000000, 0], ['101', 0, 1000000]]);
        $this->book('2026-01-15', [['571', 600000, 0], ['701', 0, 600000]]);
        $this->book('2026-02-10', [['571', 400000, 0], ['701', 0, 400000]]);
        foreach (['2026-01-31', '2026-02-28', '2026-03-31'] as $payday) {
            $this->book($payday, [['661', 300000, 0], ['521', 0, 300000]]);
        }
        $this->book('2026-03-10', [['601', 150000, 0], ['571', 0, 150000]]);
        $this->book('2026-03-31', [['681', 50000, 0], ['284', 0, 50000]], 'depreciation');
        $this->book('2026-03-20', [['571', 20000, 0], ['419', 0, 20000]]);
    }

    private function enrollment(): StudentEnrollment
    {
        if ($this->enrollment) {
            return $this->enrollment;
        }
        $year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => '2026-01-05', 'end_date' => '2026-03-31', 'is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Pat Parent', 'guardian_phone' => '677000000', 'emergency_contact_name' => 'Pat Parent', 'emergency_contact_phone' => '677000000']);
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS260001', 'first_name' => 'Bih', 'last_name' => 'NGWA', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2025-09-07']);

        return $this->enrollment = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2025-09-07', 'status' => 'active']);
    }

    private function fee(FeeCategory $category, float $amount, ?string $due = null, string $status = 'unpaid'): StudentFee
    {
        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $this->enrollment()->id, 'fee_category_id' => $category->id,
            'original_amount' => $amount, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => $status, 'due_date' => $due]);
    }

    private function pay(StudentFee $fee, float $amount, string $date, string $method = 'cash'): Payment
    {
        $payment = Payment::create(['branch_id' => $this->branch->id, 'receipt_number' => 'R'.(Payment::count() + 1), 'student_enrollment_id' => $fee->student_enrollment_id,
            'amount' => $amount, 'payment_method' => $method, 'payment_date' => $date, 'verification_status' => 'verified', 'received_by' => $this->admin->id]);
        PaymentAllocation::create(['branch_id' => $this->branch->id, 'payment_id' => $payment->id, 'student_fee_id' => $fee->id, 'amount' => $amount]);

        return $payment;
    }

    private function feeCategory(string $name, string $code): FeeCategory
    {
        return FeeCategory::create(['branch_id' => $this->branch->id, 'name' => $name, 'code' => $code, 'is_tuition' => false, 'is_active' => true, 'is_mandatory' => true]);
    }

    private function line(string $code, string $section): BudgetLine
    {
        return BudgetLine::create(['branch_id' => $this->branch->id, 'code' => $code, 'name' => $code, 'section' => $section, 'is_header' => false, 'status' => true, 'sort_order' => 1]);
    }

    private function sheet(string $start = '2026-01-01', string $end = '2026-12-31'): Budget
    {
        return Budget::create(['branch_id' => $this->branch->id, 'title' => 'I&E 2026', 'type' => 'annual', 'is_institutional' => true, 'fiscal_year' => '2026',
            'start_date' => $start, 'end_date' => $end, 'total_amount' => 0, 'opening_balance' => 0, 'status' => 'active', 'created_by' => $this->admin->id]);
    }

    public function test_known_postings_give_the_exact_figures(): void
    {
        $this->firstQuarter();

        // Fees: one due and part paid (cash and credit), one overpaid, one
        // waived, one not due yet. No fee mapping, so nothing posts.
        $tuition = $this->feeCategory('Tuition', 'TUI');
        $pta = $this->feeCategory('PTA', 'PTA');
        $boarding = $this->feeCategory('Boarding', 'BRD');
        $exam = $this->feeCategory('Exam', 'EXM');
        $due = $this->fee($tuition, 150000);
        $this->pay($due, 100000, '2026-02-10');
        $this->pay($due, 20000, '2026-03-01', 'student_credit');
        $this->pay($this->fee($pta, 50000, '2026-01-31'), 70000, '2026-02-01');
        $this->fee($boarding, 30000, null, 'waived');
        $this->fee($exam, 40000, '2026-06-01');
        $this->pay(StudentFee::where('fee_category_id', $tuition->id)->first(), 5000, '2026-04-02'); // after the as-of date

        // Supplier bills: one overdue and part paid, one not yet due, one void.
        $supplier = DB::table('suppliers')->insertGetId(['name' => 'Stationers', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $bill = fn (string $number, string $due, float $total, string $status = 'approved', $voided = null) => DB::table('supplier_bills')->insertGetId([
            'supplier_id' => $supplier, 'number' => $number, 'bill_date' => '2026-02-01', 'due_date' => $due, 'total' => $total, 'status' => $status, 'voided_at' => $voided, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $overdue = $bill('SB-1', '2026-03-01', 80000);
        $bill('SB-2', '2026-04-30', 40000);
        $bill('SB-3', '2026-02-15', 25000, 'void', now());
        $payment = DB::table('supplier_payments')->insertGetId(['supplier_id' => $supplier, 'number' => 'SP-1', 'payment_date' => '2026-03-05', 'amount' => 30000, 'cash_account_id' => $this->a['521']->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('supplier_payment_allocations')->insert(['supplier_payment_id' => $payment, 'supplier_bill_id' => $overdue, 'amount' => 30000, 'created_at' => now(), 'updated_at' => now()]);

        // A budget sheet with an expense on it that is not posted.
        $supplies = $this->line('E1', BudgetLine::SECTION_EXPENDITURE);
        $budget = $this->sheet();
        BudgetAllocation::create(['budget_id' => $budget->id, 'budget_line_id' => $supplies->id, 'allocated_amount' => 1200000, 'title' => 'E1', 'period' => 'yearly', 'is_active' => true]);
        $fuel = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Fuel', 'slug' => 'fuel', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $fuel->id, 'budget_line_id' => $supplies->id, 'status' => 'active']);
        Expense::create(['branch_id' => $this->branch->id, 'category_id' => $fuel->id, 'title' => 'Fuel', 'amount' => 300000, 'date' => '2026-03-05', 'status' => true]);

        $s = app(FinancialHealth::class)->summary(FiscalYear::first(), '2026-03-31', 3);
        $f = $s['figures'];

        $this->assertEqualsWithDelta(970000, $f['cash'], 0.001, 'cash and bank: 521 100,000 + 571 870,000');
        $this->assertEqualsWithDelta(0, $f['overdrafts'], 0.001);
        $this->assertEqualsWithDelta(1000000, $f['income'], 0.001);
        $this->assertEqualsWithDelta(1100000, $f['expenses'], 0.001);
        $this->assertEqualsWithDelta(-100000, $f['result'], 0.001);
        $this->assertEqualsWithDelta(-10.0, $f['margin'], 0.001);
        $this->assertEqualsWithDelta(900000, $f['payroll'], 0.001);
        $this->assertEqualsWithDelta(90.0, $f['payroll_pct'], 0.001);
        $this->assertEqualsWithDelta(20000, $f['credit_held'], 0.001);

        // Cover: three complete months, depreciation left out: 1,050,000 / 3.
        $this->assertEqualsWithDelta(350000, $s['cover']['monthly_spend'], 0.001);
        $this->assertEqualsWithDelta(2.8, $s['cover']['months'], 0.001);

        // Fees due by 31/03: 150,000 + 50,000; collected 120,000 + 50,000 (capped).
        $this->assertEqualsWithDelta(200000, $s['fees']['billed'], 0.001);
        $this->assertEqualsWithDelta(170000, $s['fees']['collected'], 0.001);
        $this->assertEqualsWithDelta(30000, $s['fees']['outstanding'], 0.001);
        $this->assertEqualsWithDelta(85.0, $s['fees']['rate'], 0.001);

        $this->assertSame(1, $s['payables']['count']);
        $this->assertEqualsWithDelta(50000, $s['payables']['overdue'], 0.001);
        $this->assertEqualsWithDelta(90000, $s['payables']['owed'], 0.001);

        $this->assertEqualsWithDelta(300000, $s['budget']['spent'], 0.001);
        $this->assertEqualsWithDelta(25.0, $s['budget']['spent_pct'], 0.001);
        $this->assertEqualsWithDelta(24.7, $s['budget']['time_pct'], 0.001);

        $tones = collect($s['signals'])->pluck('tone', 'key')->all();
        $this->assertSame([
            'cash' => 'green', 'cover' => 'amber', 'margin' => 'red', 'payroll' => 'red',
            'fees' => 'green', 'payables' => 'amber', 'credit' => 'green', 'budget' => 'green',
        ], $tones);
        $cover = collect($s['signals'])->firstWhere('key', 'cover');
        $this->assertSame('Cash covers 2.8 months of spending; aim for 3.', $cover['reason']);
    }

    public function test_the_figures_agree_with_the_financial_statements(): void
    {
        $this->firstQuarter();
        // An overdrawn bank by the end of April, and a closing-style entry
        // outside the period that must not leak in.
        $this->book('2026-04-15', [['661', 1200000, 0], ['521', 0, 1200000]]);

        $statements = app(FinancialStatements::class);
        foreach (['2026-03-31', '2026-04-30'] as $asOf) {
            $f = app(FinancialHealth::class)->figures('2026-01-01', $asOf);
            $is = $statements->incomeStatement('2026-01-01', $asOf);
            $bs = $statements->balanceSheet($asOf);

            $this->assertEqualsWithDelta($is['netResult'], $f['result'], 0.001, "$asOf: result");
            $this->assertEqualsWithDelta($bs['currentResult'], $f['result'], 0.001, "$asOf: result on the balance sheet");
            $this->assertEqualsWithDelta($is['totalRevenue'], $f['income'], 0.001, "$asOf: income");
            $this->assertEqualsWithDelta($is['totalExpense'], $f['expenses'], 0.001, "$asOf: expenses");
            $this->assertEqualsWithDelta($bs['sections']['cash']->reject(fn ($r) => $r->contra)->sum('balance'), $f['cash'], 0.001, "$asOf: cash");
            $this->assertEqualsWithDelta($bs['sections']['bank_overdrafts']->sum('balance'), $f['overdrafts'], 0.001, "$asOf: overdrafts");
            $held = $bs['sections']['payables']->filter(fn ($r) => str_starts_with($r->account->account_code, '419'))->sum('balance');
            $this->assertEqualsWithDelta($held, $f['credit_held'], 0.001, "$asOf: 419");
        }

        $f = app(FinancialHealth::class)->figures('2026-01-01', '2026-04-30');
        $this->assertEqualsWithDelta(870000, $f['cash'], 0.001, 'the cash box only');
        $this->assertEqualsWithDelta(1100000, $f['overdrafts'], 0.001, 'the bank is overdrawn');
        $this->assertEqualsWithDelta(-230000, $f['net_cash'], 0.001);
    }

    public function test_the_trend_sums_to_the_year(): void
    {
        $this->firstQuarter();
        $this->book('2026-06-10', [['571', 300000, 0], ['701', 0, 300000]]);
        $this->book('2026-09-30', [['601', 80000, 0], ['571', 0, 80000]]);

        $health = app(FinancialHealth::class);
        $trend = $health->trend('2026-12-31');
        $year = app(FinancialStatements::class)->incomeStatement('2026-01-01', '2026-12-31');

        $this->assertCount(12, $trend['months']);
        $this->assertSame('2026-01', $trend['months'][0]['month']);
        $this->assertEqualsWithDelta($year['totalRevenue'], $trend['totals']['income'], 0.001);
        $this->assertEqualsWithDelta($year['totalExpense'], $trend['totals']['expenses'], 0.001);
        $this->assertEqualsWithDelta($year['netResult'], $trend['totals']['result'], 0.001);
        $this->assertEqualsWithDelta(1300000, $trend['totals']['income'], 0.001);

        $cash = $health->cashAt('2026-12-31');
        $this->assertEqualsWithDelta($cash['cash'] - $cash['overdrafts'], end($trend['months'])['cash'], 0.001, 'December closes on the year-end cash');
        $this->assertEqualsWithDelta(970000, $trend['months'][2]['cash'], 0.001, 'March closes on the cash at 31 March');
    }

    public function test_the_trend_starts_at_the_first_entry_not_with_noughts(): void
    {
        $this->book('2026-09-05', [['571', 300000, 0], ['701', 0, 300000]]);
        $this->book('2026-11-30', [['601', 80000, 0], ['571', 0, 80000]]);

        $trend = app(FinancialHealth::class)->trend('2026-12-31');

        $this->assertSame(['2026-09', '2026-10', '2026-11', '2026-12'], array_column($trend['months'], 'month'));
        $this->assertEqualsWithDelta(300000, $trend['totals']['income'], 0.001);
        $this->get(route('admin.financial-health.index', ['as_of' => '2026-12-31']))->assertOk()->assertSee('4 months to', false);
    }

    public function test_the_budget_reconciliation_explains_an_unmapped_expense_and_a_prior_system_receipt(): void
    {
        $supplies = $this->line('E1', BudgetLine::SECTION_EXPENDITURE);
        $fees = $this->line('I1', BudgetLine::SECTION_INCOME);
        $this->sheet();

        // Supplies: mapped to an account and to the sheet. Fuel: on the sheet,
        // deliberately left without an account, so it posts nowhere.
        $paper = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Paper', 'slug' => 'paper', 'status' => true]);
        $fuel = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Fuel', 'slug' => 'fuel', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $paper->id, 'debit_account_id' => $this->a['601']->id, 'credit_account_id' => $this->a['571']->id, 'budget_line_id' => $supplies->id, 'status' => 'active']);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $fuel->id, 'budget_line_id' => $supplies->id, 'status' => 'active']);
        Expense::create(['branch_id' => $this->branch->id, 'category_id' => $paper->id, 'title' => 'Paper', 'amount' => 100000, 'date' => '2026-03-01', 'status' => true]);
        Expense::create(['branch_id' => $this->branch->id, 'category_id' => $fuel->id, 'title' => 'Fuel', 'amount' => 40000, 'date' => '2026-03-02', 'status' => true]);

        // Tuition: mapped and posted. One receipt from before the switch.
        $tuition = $this->feeCategory('Tuition', 'TUI');
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $tuition->id, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['701']->id, 'budget_line_id' => $fees->id, 'status' => 'active']);
        $fee = $this->fee($tuition, 300000);
        $this->pay($fee, 150000, '2026-02-10');
        $this->pay($fee, 80000, '2026-01-20', 'prior_system');

        // In the ledger only: a manual entry and a month's depreciation.
        $this->book('2026-04-01', [['601', 10000, 0], ['521', 0, 10000]]);
        $this->book('2026-04-30', [['681', 5000, 0], ['284', 0, 5000]], 'depreciation');

        $r = app(BudgetReconciliationService::class)->reconcile('2026-01-01', '2026-12-31');
        $out = $r['sections'][BudgetLine::SECTION_EXPENDITURE];
        $in = $r['sections'][BudgetLine::SECTION_INCOME];
        $amounts = fn (array $s) => collect($s['explained'])->pluck('amount', 'cause')->all();

        $this->assertEqualsWithDelta(140000, $out['sheet'], 0.001);
        $this->assertEqualsWithDelta(115000, $out['ledger'], 0.001);
        $this->assertEqualsWithDelta(25000, $out['difference'], 0.001);
        $this->assertEqualsWithDelta(40000, $amounts($out)['unposted'], 0.001, 'the unmapped fuel expense');
        $this->assertEqualsWithDelta(-10000, $amounts($out)['manual'], 0.001);
        $this->assertEqualsWithDelta(-5000, $amounts($out)['depreciation'], 0.001);
        $this->assertEqualsWithDelta(0, $out['unexplained'], 0.001);

        $this->assertEqualsWithDelta(150000, $in['sheet'], 0.001);
        $this->assertEqualsWithDelta(150000, $in['ledger'], 0.001);
        $prior = collect($in['explained'])->firstWhere('cause', 'prior_system');
        $this->assertNotNull($prior, 'the prior-system receipt is named');
        $this->assertSame(1, $prior['count']);
        $this->assertEqualsWithDelta(80000, $prior['records'], 0.001);
        $this->assertEqualsWithDelta(0, $in['unexplained'], 0.001);
        $this->assertTrue($r['agrees']);
    }

    public function test_the_reconciliation_names_closed_months_student_credit_and_payroll(): void
    {
        $supplies = $this->line('E1', BudgetLine::SECTION_EXPENDITURE);
        $fees = $this->line('I1', BudgetLine::SECTION_INCOME);
        BudgetLine::create(['branch_id' => $this->branch->id, 'code' => 'E9', 'name' => 'Salaries', 'section' => BudgetLine::SECTION_EXPENDITURE, 'is_header' => false, 'is_payroll' => true, 'status' => true, 'sort_order' => 9]);
        foreach ([['664', 'Employer charges']] as [$code, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name, 'class_number' => 6, 'account_type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        }

        // March is closed; an expense dated in March is filed on today.
        $paper = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Paper', 'slug' => 'paper', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $paper->id, 'debit_account_id' => $this->a['601']->id, 'credit_account_id' => $this->a['571']->id, 'budget_line_id' => $supplies->id, 'status' => 'active']);
        AccountingPeriod::forDate('2026-03-15')->update(['is_closed' => true]);
        Expense::create(['branch_id' => $this->branch->id, 'category_id' => $paper->id, 'title' => 'Paper', 'amount' => 30000, 'date' => '2026-03-20', 'status' => true]);
        $this->assertStringContainsString('month closed: filed on', JournalEntry::where('reference_type', 'expense')->value('description'));

        // A pupil's credit used on a fee: income in the ledger, no cash on the sheet.
        $tuition = $this->feeCategory('Tuition', 'TUI');
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $tuition->id, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['701']->id, 'budget_line_id' => $fees->id, 'status' => 'active']);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'credit_applied', 'category_id' => null, 'debit_account_id' => $this->a['419']->id, 'credit_account_id' => $this->a['701']->id, 'status' => 'active']);
        $fee = $this->fee($tuition, 100000);
        $this->pay($fee, 70000, '2026-02-10');
        $this->pay($fee, 12000, '2026-02-11', 'student_credit');

        // A paid payroll run: total cost 250,000 on the sheet; 260,000 posted to 66x.
        $staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'email' => 'sam@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);
        Payroll::create(['branch_id' => $this->branch->id, 'user_id' => $staff->id, 'salary_month' => '2026-02', 'gross_salary' => 240000, 'employer_tax' => 20000,
            'net_salary' => 230000, 'total_cost' => 250000, 'status' => Payroll::STATUS_PAID, 'pay_date' => '2026-02-27']);
        $this->book('2026-02-27', [['661', 240000, 0], ['664', 20000, 0], ['521', 0, 260000]], 'payroll');

        $r = app(BudgetReconciliationService::class)->reconcile('2026-01-01', '2026-03-31');
        $out = collect($r['sections'][BudgetLine::SECTION_EXPENDITURE]['explained'])->pluck('amount', 'cause');
        $in = collect($r['sections'][BudgetLine::SECTION_INCOME]['explained'])->pluck('amount', 'cause');

        $this->assertEqualsWithDelta(30000, $out['filed_other_date'], 0.001, 'dated in March, filed in another month');
        $this->assertEqualsWithDelta(-10000, $out['payroll'], 0.001);
        $this->assertEqualsWithDelta(-12000, $in['student_credit_used'], 0.001);
        $this->assertEqualsWithDelta(0, $r['sections'][BudgetLine::SECTION_EXPENDITURE]['unexplained'], 0.001);
        $this->assertEqualsWithDelta(0, $r['sections'][BudgetLine::SECTION_INCOME]['unexplained'], 0.001);
    }

    public function test_both_pages_render(): void
    {
        $this->firstQuarter();
        $this->line('E1', BudgetLine::SECTION_EXPENDITURE);
        $this->sheet();

        $this->get(route('admin.financial-health.index', ['as_of' => '2026-03-31']))
            ->assertOk()
            ->assertSee(__('Financial Health'))
            ->assertSee(__('Months of cover'))
            ->assertSee('chart-trend', false);
        $this->get(route('admin.financial-health.index', ['as_of' => '2026-03-31', 'export' => 'csv']))
            ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->get(route('admin.financial-health.budget-reconciliation'))
            ->assertOk()
            ->assertSee(__('Budget Sheet against the Ledger'))
            ->assertSee(__('Unexplained remainder'));
        $this->get(route('admin.financial-health.budget-reconciliation', ['from' => '2026-01-01', 'to' => '2026-03-31', 'export' => 'csv']))
            ->assertOk();
    }

    public function test_the_pages_need_the_report_permission(): void
    {
        $clerk = User::create(['first_name' => 'Cy', 'last_name' => 'Clerk', 'email' => 'clerk@example.test', 'password' => 'password', 'role' => 'accountant', 'is_active' => true]);
        $clerk->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($clerk);

        $this->get(route('admin.financial-health.index'))->assertForbidden();
        $this->get(route('admin.financial-health.budget-reconciliation'))->assertForbidden();
    }
}
