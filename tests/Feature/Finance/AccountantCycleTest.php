<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\AccountingPeriod;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\DefaultAccountMapping;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\IncomeCategory;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\Term;
use App\Models\User;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\LedgerHealth;
use App\Services\CashFlowStatementService;
use App\Services\PaymentAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * An accountant's month, through the real screens: modelled on paxhitestbed's
 * scripts/accountant_cycle_test.php (agreed 2026-11-24).
 *
 * October: a fee over-paid and the credit used on the next fee; other income;
 * a cash expense; a supplier bill approved after review and paid from the
 * bank; an accrual and its reversal; the bank reconciled with a charge found
 * on the statement; every report opened; the month closed, then a manual
 * entry into it refused and a late receipt filed on the day it is recorded.
 *
 * After every step the ledger must have moved exactly as the step should
 * move it and nowhere else, and the trial balance, balance sheet, income
 * statement, cash flow, ledger health and every cash book must agree with
 * the raw posted lines.
 */
class AccountantCycleTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private FiscalYear $year;
    private array $a = [];
    private PaymentAccount $bank;
    private PaymentAccount $till;
    private array $cat = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-24 10:00'));

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year = FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $this->year->generatePeriods();

        foreach ([
            ['101', 1, 'credit', 'Capital'], ['131', 1, 'credit', 'Result: profit'], ['139', 1, 'debit', 'Result: loss'],
            ['401', 4, 'credit', 'Suppliers'], ['408', 4, 'credit', 'Invoices not yet received'],
            ['425', 4, 'debit', 'Staff advances'], ['428', 4, 'credit', 'Deductions owed'], ['431', 4, 'credit', 'CNPS'], ['447', 4, 'credit', 'State taxes'],
            ['661', 6, 'debit', 'Salaries'], ['664', 6, 'debit', 'Social charges'],
            ['411', 4, 'debit', 'Pupils'], ['419', 4, 'credit', 'Student advances'],
            ['521', 5, 'debit', 'Bank'], ['571', 5, 'debit', 'Cash'],
            ['601', 6, 'debit', 'Supplies'], ['605', 6, 'debit', 'Electricity'], ['624', 6, 'debit', 'Repairs'], ['631', 6, 'debit', 'Bank charges'],
            ['701', 7, 'credit', 'Tuition'], ['758', 7, 'credit', 'Other income'],
        ] as [$code, $class, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => ['1' => 'equity', '4' => $normal === 'debit' ? 'asset' : 'liability', '5' => 'asset', '6' => 'expense', '7' => 'revenue'][(string) $class],
                'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Bank', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        $this->till = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Till', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['571']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);

        \App\Models\TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'IRPP', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['447']->id]);
        \App\Models\TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'CNPS', 'tax_type' => 1, 'percentage' => 4.2, 'employer_percentage' => 4.2, 'paid_by' => 'both', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['431']->id]);
        \App\Models\DeductionType::create(['branch_id' => $this->branch->id, 'title' => 'Union dues', 'liability_account_id' => $this->a['428']->id, 'status' => true]);

        foreach (['Plumbing' => '601', 'Repairs' => '624', 'Electricity' => '605', 'Bank charges' => '631'] as $title => $code) {
            $this->cat[$title] = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => $title, 'slug' => \Illuminate\Support\Str::slug($title), 'status' => true]);
            DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $this->cat[$title]->id,
                'debit_account_id' => $this->a[$code]->id, 'credit_account_id' => $this->a['571']->id, 'status' => 'active']);
        }
        $this->cat['Hall hire'] = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $this->cat['Hall hire']->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);
    }

    // ── Reading the books ──────────────────────────────────────────

    /** Every account's balance, debit minus credit, from the raw posted lines. */
    private function ledger(?string $asOf = null): array
    {
        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->when($asOf, fn ($q) => $q->whereDate('e.entry_date', '<=', $asOf))
            ->groupBy('a.account_code')
            ->selectRaw('a.account_code as code, SUM(l.debit) - SUM(l.credit) as net')
            ->pluck('net', 'code')->map(fn ($v) => round((float) $v, 2))->all();
    }

    /** What the statements say, for comparison before and after a step. */
    private function reports(): array
    {
        $statements = app(FinancialStatements::class);
        $is = $statements->incomeStatement('2026-01-01', '2026-12-31');
        $cash = app(CashFlowStatementService::class)->statement('2026-01-01', '2026-12-31');

        return [
            'revenue' => (float) $is['totalRevenue'],
            'expense' => (float) $is['totalExpense'],
            'cash_end' => (float) $cash['closing_cash'],
            'cash_net' => (float) $cash['net_change'],
            // Opening entries are cash at the start, not movements (paxhitestbed 87320f7).
            'cash_opening_entries' => (float) $cash['opening_entries_cash'],
        ];
    }

    /**
     * Do one step, then hold every statement to what it should have done.
     *
     * @param  array<string, float>  $moves  account code => change in (debit - credit); no other account may move
     */
    private function step(string $name, callable $do, array $moves): void
    {
        $beforeL = $this->ledger();
        $beforeR = $this->reports();
        $lastEntry = (int) JournalEntry::max('id');

        $do();

        // Each entry the step wrote: balanced, totals true, posted, on detail accounts.
        foreach (JournalEntry::with('lines')->where('id', '>', $lastEntry)->get() as $entry) {
            $d = round((float) $entry->lines->sum('debit'), 2);
            $c = round((float) $entry->lines->sum('credit'), 2);
            $this->assertEqualsWithDelta($d, $c, 0.001, "$name: {$entry->entry_number} balances");
            $this->assertEqualsWithDelta($d, (float) $entry->total_debit, 0.001, "$name: {$entry->entry_number} header debit");
            $this->assertEqualsWithDelta($c, (float) $entry->total_credit, 0.001, "$name: {$entry->entry_number} header credit");
            $this->assertTrue($entry->is_posted, "$name: {$entry->entry_number} is posted");
            $this->assertSame($this->year->id, $entry->fiscal_year_id, "$name: {$entry->entry_number} is in FY2026");
            $this->assertSame(AccountingPeriod::forDate($entry->entry_date->toDateString())?->id, $entry->accounting_period_id, "$name: {$entry->entry_number} is in the month of its date");
        }

        // The ledger moved exactly as expected, and nowhere else.
        $afterL = $this->ledger();
        $moved = [];
        foreach (array_unique(array_merge(array_keys($beforeL), array_keys($afterL))) as $code) {
            $delta = round(($afterL[$code] ?? 0) - ($beforeL[$code] ?? 0), 2);
            if (abs($delta) > 0.005) {
                $moved[(string) $code] = $delta;
            }
        }
        $want = array_map(fn ($v) => round((float) $v, 2), array_filter($moves, fn ($v) => abs($v) > 0.005));
        ksort($moved);
        ksort($want);
        $this->assertEquals($want, $moved, "$name: the ledger moved exactly as expected");

        // The statements moved with it.
        $afterR = $this->reports();
        $revenue = -array_sum(array_filter($moved, fn ($v, $k) => ((string) $k)[0] === '7', ARRAY_FILTER_USE_BOTH));
        $expense = array_sum(array_filter($moved, fn ($v, $k) => ((string) $k)[0] === '6', ARRAY_FILTER_USE_BOTH));
        $cash = array_sum(array_filter($moved, fn ($v, $k) => ((string) $k)[0] === '5', ARRAY_FILTER_USE_BOTH));
        $this->assertEqualsWithDelta($revenue, $afterR['revenue'] - $beforeR['revenue'], 0.01, "$name: income statement revenue");
        $this->assertEqualsWithDelta($expense, $afterR['expense'] - $beforeR['expense'], 0.01, "$name: income statement expenses");
        $this->assertEqualsWithDelta($cash, $afterR['cash_end'] - $beforeR['cash_end'], 0.01, "$name: cash flow ending cash");
        $this->assertEqualsWithDelta($cash, $afterR['cash_net'] - $beforeR['cash_net'] + $afterR['cash_opening_entries'] - $beforeR['cash_opening_entries'], 0.01, "$name: cash flow sections and opening balances explain the change");

        $this->assertBooksHold($name);
    }

    /** Every statement and check agrees with the raw ledger. */
    private function assertBooksHold(string $step): void
    {
        $statements = app(FinancialStatements::class);
        $raw = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->selectRaw('COALESCE(SUM(l.debit), 0) as d, COALESCE(SUM(l.credit), 0) as c')->first();
        $this->assertEqualsWithDelta((float) $raw->d, (float) $raw->c, 0.01, "$step: the ledger balances");

        $tb = $statements->trialBalance(null, '2026-12-31');
        $this->assertEqualsWithDelta($tb['totals']['closing_debit'], $tb['totals']['closing_credit'], 0.01, "$step: trial balance");

        $sheet = $statements->balanceSheet('2026-12-31');
        $this->assertTrue($sheet['balanced'], "$step: balance sheet balances");
        $is = $statements->incomeStatement('2026-01-01', '2026-12-31');
        $this->assertEqualsWithDelta($is['netResult'], $sheet['currentResult'], 0.01, "$step: income statement = result on the balance sheet");

        $cash = app(CashFlowStatementService::class)->statement('2026-01-01', '2026-12-31');
        $this->assertTrue($cash['balanced'], "$step: cash flow explains the change in cash");

        foreach (app(LedgerHealth::class)->checks() as $check) {
            $this->assertSame(0, $check['count'], "$step: ledger health '{$check['key']}': ".json_encode($check['rows']));
        }

        $ledger = $this->ledger();
        $this->assertEqualsWithDelta((float) $this->bank->fresh()->current_balance, $ledger['521'] ?? 0, 0.01, "$step: bank book = 521");
        $this->assertEqualsWithDelta((float) $this->till->fresh()->current_balance, $ledger['571'] ?? 0, 0.01, "$step: till book = 571");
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

    private function fee(StudentEnrollment $enrollment, FeeCategory $category, float $amount): StudentFee
    {
        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'fee_category_id' => $category->id,
            'original_amount' => $amount, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid']);
    }

    public function test_an_accountants_month_keeps_every_statement_true(): void
    {
        // Opening: capital in the bank, on its book and in the ledger.
        $this->step('0. Capital paid into the bank', function () {
            app(PaymentAccountService::class)->credit($this->bank->fresh(), 3000000, ['transaction_date' => '2026-01-02', 'title' => 'Capital']);
            $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-01-02', 'journal_type' => 'opening', 'description' => 'Capital', 'lines' => [
                ['account_id' => $this->a['521']->id, 'debit' => 3000000], ['account_id' => $this->a['101']->id, 'credit' => 3000000],
            ]])->assertRedirect();
            $this->post(route('admin.journal-entries.post', JournalEntry::firstOrFail()), ['reviewed' => 1])->assertSessionHas('success');
        }, ['521' => 3000000, '101' => -3000000]);

        // ── Fees: over-paid, then the credit settles the next fee ──
        $tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true, 'is_mandatory' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $tuition->id, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['701']->id, 'status' => 'active']);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'student_credit', 'category_id' => null, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['419']->id, 'status' => 'active']);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'credit_applied', 'category_id' => null, 'debit_account_id' => $this->a['419']->id, 'credit_account_id' => $this->a['701']->id, 'status' => 'active']);
        $pupil = $this->pupil();
        $first = $this->fee($pupil, $tuition, 200000);

        $this->step('1. First instalment paid 250,000 in cash: 200,000 income, 50,000 held on 419', function () use ($first) {
            $this->postJson(route('admin.collect-fees.store-payment'), ['student_fee_id' => $first->id, 'amount' => 250000, 'payment_method' => 'cash',
                'payment_date' => '2026-10-05', 'payment_account_id' => $this->till->id, 'accept_credit' => 1])->assertOk();
        }, ['571' => 250000, '701' => -200000, '419' => -50000]);

        // One fee per category per pupil: the next fee is the exam fee.
        $exam = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Exam fee', 'code' => 'EXM', 'is_tuition' => false, 'is_active' => true, 'is_mandatory' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $exam->id, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['701']->id, 'status' => 'active']);
        $second = $this->fee($pupil, $exam, 100000);
        $this->step('2. The 50,000 credit settles part of the exam fee: 419 to income, no cash', function () use ($pupil, $second) {
            $this->post(route('admin.student-credits.apply'), ['student_enrollment_id' => $pupil->id, 'student_fee_id' => $second->id, 'reviewed' => 1])->assertSessionHas('success');
        }, ['419' => 50000, '701' => -50000]);
        $this->assertEquals(50000, (float) $second->fresh()->paid_amount);

        // ── Other income and a cash expense, through their screens ──
        $this->step('3. Hall hire received into the bank (80,000)', function () {
            $this->post(route('admin.account.income.store'), ['category_id' => $this->cat['Hall hire']->id, 'title' => 'Hall hire', 'amount' => 80000,
                'date' => '2026-10-08', 'payment_account_id' => $this->bank->id])->assertSessionHasNoErrors();
        }, ['521' => 80000, '758' => -80000]);

        $this->step('4. Plumbing paid from the till (45,000)', function () {
            $this->post(route('admin.account.expense.store'), ['category_id' => $this->cat['Plumbing']->id, 'title' => 'Plumbing', 'amount' => 45000,
                'date' => '2026-10-09', 'payment_account_id' => $this->till->id])->assertSessionHasNoErrors();
        }, ['571' => -45000, '601' => 45000]);

        // ── Suppliers: a bill approved after review, then paid from the bank ──
        $this->post(route('admin.suppliers.store'), ['name' => 'Bois et Fer', 'payment_terms_days' => 30, 'is_active' => 1])->assertRedirect();
        $supplier = Supplier::firstOrFail();
        $this->post(route('admin.supplier-bills.store'), ['supplier_id' => $supplier->id, 'kind' => 'bill', 'supplier_reference' => 'BF-118',
            'bill_date' => '2026-10-12', 'lines' => [['expense_category_id' => $this->cat['Repairs']->id, 'description' => 'Roof repairs', 'amount' => 120000]]])->assertRedirect();
        $bill = SupplierBill::firstOrFail();

        $this->step('5a. Approving without the review is refused, and a draft posts nothing', function () use ($bill) {
            $this->post(route('admin.supplier-bills.approve', $bill))->assertSessionHasErrors('reviewed');
            $this->get(route('admin.supplier-bills.preview-approve', $bill))->assertOk()->assertSee('data-ok="1"', false)->assertSee('624');
        }, []);

        $this->step('5. Bill approved after review: repairs owed to the supplier on 401', function () use ($bill) {
            $this->post(route('admin.supplier-bills.approve', $bill), ['reviewed' => 1])->assertRedirect(route('admin.supplier-bills.show', $bill));
        }, ['624' => 120000, '401' => -120000]);

        $this->step('6. Supplier paid 120,000 by bank transfer, after review', function () use ($supplier) {
            $payment = ['supplier_id' => $supplier->id, 'payment_date' => '2026-10-20', 'amount' => 120000,
                'payment_account_id' => $this->bank->id, 'payment_method' => 'Bank', 'allocation_mode' => 'oldest'];
            $this->post(route('admin.supplier-payments.preview'), $payment)->assertOk()->assertSee('data-ok="1"', false);
            $this->post(route('admin.supplier-payments.store'), $payment + ['reviewed' => 1])->assertRedirect();
        }, ['401' => 120000, '521' => -120000]);
        $this->assertSame(1, SupplierPayment::count());
        $aging = app(\App\Services\Accounting\SupplierPayables::class)->aging('2026-10-31');
        $this->assertEquals(0.0, (float) $aging['difference'], 'supplier aging ties out to 401');

        // ── Staff: an advance, October's payroll repaying part of it, the tax paid over ──
        $staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'email' => 'sam@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true, 'staff_id' => 'ST001', 'basic_salary' => 200000, 'salary_type' => 1]);
        \App\Models\StaffBankAccount::create(['user_id' => $staff->id, 'bank_name' => 'Afriland', 'account_name' => 'Sam Staff', 'account_number' => '0001']);

        $this->step('6b. A 50,000 salary advance from the bank, after review', function () use ($staff) {
            $advance = ['user_id' => $staff->id, 'kind' => 'advance', 'amount' => 50000, 'instalment' => 20000,
                'start_month' => '2026-10', 'given_on' => '2026-10-06', 'payment_account_id' => $this->bank->id];
            $this->post(route('admin.staff-loans.store'), $advance)->assertSessionHasErrors('reviewed');
            $this->post(route('admin.review.dry-run'), $advance + ['_review_target' => route('admin.staff-loans.store'), '_review_method' => 'POST'])
                ->assertOk()->assertSee('data-ok="1"', false)->assertSee('425');
            $this->post(route('admin.staff-loans.store'), $advance + ['reviewed' => 1])->assertSessionHas('success');
        }, ['425' => 50000, '521' => -50000]);
        $loan = \App\Models\StaffLoan::firstOrFail();

        $this->post(route('admin.payroll.store', $staff), ['salary_month' => '2026-10', 'deductions' => [
            ['title' => 'Union dues', 'amount' => 3000], ['title' => $loan->title, 'amount' => 20000, 'staff_loan_id' => $loan->id],
        ]])->assertSessionHas('success');
        $payroll = \App\Models\Payroll::firstOrFail();

        // 200,000 gross: IRPP 10% to the State, CNPS 4.2% from each side,
        // union dues owed to the union, 20,000 of the advance repaid; the net
        // leaves the bank.
        $this->step('6c. October salary paid from the bank, after review', function () use ($payroll) {
            $pay = ['payment_method' => 'Bank', 'payment_account_id' => $this->bank->id, 'pay_date' => '2026-10-31'];
            $this->post(route('admin.payroll.pay', $payroll), $pay)->assertSessionHasErrors('reviewed');
            $this->post(route('admin.payroll.pay', $payroll), array_merge($pay, ['pay_date' => '2026-12-31', 'reviewed' => 1]))->assertSessionHasErrors('pay_date');
            $this->post(route('admin.payroll.pay', $payroll), $pay + ['reviewed' => 1])->assertSessionHas('success');
        }, ['661' => 200000, '664' => 8400, '447' => -20000, '431' => -16800, '428' => -3000, '425' => -20000, '521' => -148600]);
        $this->assertEquals(30000, $loan->fresh()->balance());

        $this->step('6d. October income tax paid over to the State, after review', function () {
            $this->post(route('admin.tax-remittances.store'), ['liability_account_id' => $this->a['447']->id, 'source_account_id' => $this->a['521']->id,
                'salary_month' => '2026-10', 'amount' => 20000, 'payment_date' => '2026-10-31', 'payment_account_id' => $this->bank->id, 'reviewed' => 1])
                ->assertSessionHasNoErrors();
        }, ['447' => 20000, '521' => -20000]);

        // ── Month end: an accrual, and its reversal on the first of November ──
        $this->step('7. Accrual: October electricity, invoice not yet received (Dr 605 / Cr 408)', function () {
            $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-10-31', 'journal_type' => 'general', 'description' => 'Electricity accrued', 'lines' => [
                ['account_id' => $this->a['605']->id, 'debit' => 30000], ['account_id' => $this->a['408']->id, 'credit' => 30000],
            ]])->assertRedirect();
            $this->post(route('admin.journal-entries.post', JournalEntry::latest('id')->firstOrFail()), ['reviewed' => 1])->assertSessionHas('success');
        }, ['605' => 30000, '408' => -30000]);
        $accrual = JournalEntry::latest('id')->firstOrFail();

        $this->step('8. The accrual reversed on 1 November, after review', function () use ($accrual) {
            $this->post(route('admin.journal-entries.reverse', $accrual), ['date' => '2026-11-01', 'reason' => 'Invoice will come as a bill'])->assertSessionHasErrors('reviewed');
            $this->post(route('admin.journal-entries.preview-reverse', $accrual), ['date' => '2026-11-01'])->assertOk()->assertSee('data-ok="1"', false);
            $this->post(route('admin.journal-entries.reverse', $accrual), ['date' => '2026-11-01', 'reason' => 'Invoice will come as a bill', 'reviewed' => 1])->assertRedirect();
        }, ['605' => -30000, '408' => 30000]);
        $this->assertTrue($accrual->fresh()->is_reversed);
        $this->assertEqualsWithDelta(30000, $this->ledger('2026-10-31')['605'], 0.01, 'October still carries its electricity');

        // ── The bank statement of 31 October shows 2,500 of charges ──
        $bookAtStatement = $this->ledger('2026-10-31')['521'];
        $this->post(route('admin.bank-reconciliations.store'), ['chart_of_account_id' => $this->a['521']->id, 'statement_date' => '2026-10-31',
            'statement_closing_balance' => $bookAtStatement - 2500, 'statement_reference' => 'STMT-10'])->assertRedirect();
        $rec = BankReconciliation::firstOrFail();
        $this->post(route('admin.bank-reconciliations.ticks', $rec), ['statement_closing_balance' => $bookAtStatement - 2500, 'cleared' => $rec->items()->pluck('id')->all()])->assertRedirect();
        $this->assertNotEquals(0.0, (float) $rec->fresh()->difference, 'the charges are the difference');
        $this->post(route('admin.bank-reconciliations.complete', $rec), ['reviewed' => 1])->assertSessionHas('error');

        $this->step('9. Bank charges posted from the reconciliation, after review (Dr 631 / Cr 521)', function () use ($rec) {
            $charge = ['kind' => 'charge', 'category_id' => $this->cat['Bank charges']->id, 'amount' => 2500, 'date' => '2026-10-31', 'description' => 'October charges'];
            $this->post(route('admin.bank-reconciliations.adjustment.preview', $rec), $charge)->assertOk()->assertSee('data-ok="1"', false);
            $this->post(route('admin.bank-reconciliations.adjustment', $rec), $charge + ['reviewed' => 1])->assertSessionHas('success');
        }, ['631' => 2500, '521' => -2500]);

        $this->get(route('admin.bank-reconciliations.complete.preview', $rec))->assertOk()->assertSee('data-ok="1"', false);
        $this->post(route('admin.bank-reconciliations.complete', $rec), ['reviewed' => 1])->assertSessionHas('success');
        $this->assertSame('completed', $rec->fresh()->status);
        $this->assertEqualsWithDelta(0, (float) $rec->fresh()->difference, 0.001);

        // ── Every report opens ──
        foreach ([
            route('admin.accounting-reports.trial-balance'), route('admin.accounting-reports.balance-sheet'),
            route('admin.accounting-reports.income-statement'), route('admin.accounting-reports.general-ledger'),
            route('admin.accounting-reports.account-ledger', ['account_id' => $this->a['521']->id]),
            route('admin.accounting-reports.ledger-health'), route('admin.accounting-reports.index'),
            route('admin.accounting-reports.cash-flow-statement'), route('admin.accounting-reports.payables-aging'),
            route('admin.accounting-reports.receivables-aging'), route('admin.accounting-reports.budget-vs-actual'),
            route('admin.financial-health.index'), route('admin.financial-health.budget-reconciliation'),
            route('admin.supplier-bills.index'), route('admin.supplier-bills.aging'), route('admin.supplier-payments.index'),
            route('admin.suppliers.statement', $supplier), route('admin.bank-reconciliations.index'),
            route('admin.bank-reconciliations.show', $rec), route('admin.bank-reconciliations.report', $rec),
            route('admin.accounting-periods.index', $this->year), route('admin.journal-entries.index'),
            route('admin.journal-entries.show', $accrual), route('admin.account-mappings.index'), route('admin.account-mappings.unmapped'),
        ] as $url) {
            $this->get($url)->assertOk();
        }

        // ── Closing October: months close in order, through the review ──
        $october = AccountingPeriod::forDate('2026-10-15');
        $this->post(route('admin.accounting-periods.close', $october), ['reviewed' => 1])->assertSessionHas('error');
        $this->assertFalse($october->fresh()->is_closed, 'October cannot close before September');
        foreach (AccountingPeriod::where('fiscal_year_id', $this->year->id)->orderBy('start_date')->get() as $month) {
            if ($month->start_date->gt($october->start_date)) {
                break;
            }
            $this->get(route('admin.accounting-periods.preview-close', $month))->assertOk()->assertSee('data-ok="1"', false);
            $this->post(route('admin.accounting-periods.close', $month), ['reviewed' => 1])->assertSessionHas('success');
        }
        $this->assertTrue($october->fresh()->is_closed);
        $this->assertBooksHold('10. October closed');

        $this->step('11. A manual entry into closed October is refused', function () {
            $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-10-31', 'journal_type' => 'general', 'description' => 'Late', 'lines' => [
                ['account_id' => $this->a['605']->id, 'debit' => 1000], ['account_id' => $this->a['408']->id, 'credit' => 1000],
            ]]);
            $late = JournalEntry::where('description', 'Late')->first();
            if ($late) {
                $this->post(route('admin.journal-entries.post', $late), ['reviewed' => 1])->assertSessionHas('error');
                $this->assertFalse($late->fresh()->is_posted);
                $late->delete();
            }
        }, []);

        $this->step('12. A hall hire of 15 October found late is refused in October and recorded today', function () {
            $late = ['category_id' => $this->cat['Hall hire']->id, 'title' => 'Late hall hire', 'amount' => 20000, 'payment_account_id' => $this->bank->id];
            $this->post(route('admin.account.income.store'), $late + ['date' => '2026-10-15'])->assertSessionHas('error', fn ($m) => str_contains($m, 'closed'));
            $this->post(route('admin.account.income.store'), $late + ['date' => now()->toDateString(), 'note' => 'Hall hired on 15 October'])->assertSessionHasNoErrors()->assertSessionMissing('error');
        }, ['521' => 20000, '758' => -20000]);
        $entry = JournalEntry::where('reference_type', 'income')->latest('id')->firstOrFail();
        $this->assertSame('2026-11-24', $entry->entry_date->toDateString());
        $this->assertEqualsWithDelta(80000, -$this->ledger('2026-10-31')['758'], 0.01, 'closed October is unchanged');

        // The bank reconciled to 31 October still holds: nothing new before that date.
        $this->assertEqualsWithDelta((float) $rec->fresh()->book_balance, $this->ledger('2026-10-31')['521'], 0.01);
    }
}
