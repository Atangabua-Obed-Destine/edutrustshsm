<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\Form;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\SchoolSetting;
use App\Models\StaffLoan;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Term;
use App\Models\User;
use App\Services\DaybookService;
use App\Services\PaymentAccountService;
use App\Services\SchoolSituationReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Round 4 review, M4 to M6: a cash book that has every franc, a state of the
 * school that counts the fees and the salaries, and an account statement that
 * adds up.
 */
class TheBooksAddUpTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private StudentEnrollment $pupil;
    private Term $term;
    private PaymentAccount $box;
    private IncomeCategory $canteen;
    private ExpenseCategory $chalk;
    private ChartOfAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2025-11-20 10:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create([
            'branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS',
            'school_level_mode' => 'both', 'pass_mark' => 10, 'max_mark' => 20,
        ]);
        $this->admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
        ]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $session = AcademicSession::create([
            'branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31',
            'status' => 'active', 'is_current' => true,
        ]);
        $this->term = Term::create([
            'branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term',
            'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true,
        ]);
        $form = Form::create([
            'branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle',
            'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true,
        ]);
        $class = ClassSection::create([
            'branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true,
        ]);
        $student = Student::create([
            'branch_id' => $this->branch->id, 'student_id' => 'TS0001', 'first_name' => 'Bih', 'last_name' => 'Pupil',
            'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01',
        ]);
        $this->pupil = StudentEnrollment::create([
            'branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $session->id,
            'term_id' => $this->term->id, 'class_section_id' => $class->id, 'residence_type' => 'day',
            'enrollment_date' => '2025-09-01', 'status' => 'active',
        ]);

        $this->cash = ChartOfAccount::create([
            'branch_id' => $this->branch->id, 'account_code' => '571', 'account_name' => 'Cash', 'class_number' => 5,
            'level' => 3, 'account_type' => 'asset', 'account_category' => 'detail', 'normal_balance' => 'debit', 'is_active' => true, 'is_detail' => true,
        ]);
        $type = PaymentAccountType::create(['branch_id' => $this->branch->id, 'title' => 'Cash', 'slug' => 'cash', 'status' => true]);
        $this->box = PaymentAccount::create([
            'branch_id' => $this->branch->id, 'title' => 'Cash box', 'account_type_id' => $type->id,
            'opening_balance' => 0, 'current_balance' => 0, 'status' => true,
        ]);
        $this->canteen = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Canteen', 'slug' => 'canteen', 'status' => true]);
        $this->chalk = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Teaching materials', 'slug' => 'teaching', 'status' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function receipt(string $date, float $amount, string $method = 'cash'): Payment
    {
        return Payment::create([
            'branch_id' => $this->branch->id, 'receipt_number' => 'RCP-'.(Payment::count() + 1),
            'student_enrollment_id' => $this->pupil->id, 'amount' => $amount, 'payment_method' => $method,
            'payment_date' => $date, 'payer_name' => 'Mama Bih', 'verification_status' => 'verified',
        ]);
    }

    private function expense(string $date, float $amount, ?int $accountId = null): Expense
    {
        return Expense::create([
            'branch_id' => $this->branch->id, 'category_id' => $this->chalk->id, 'title' => 'Chalk', 'amount' => $amount,
            'date' => $date, 'status' => true, 'approval_status' => 'approved', 'payment_account_id' => $accountId,
        ]);
    }

    private function salary(string $payDate, float $net, string $month = '2025-10'): Payroll
    {
        $staff = User::firstOrCreate(['email' => 'staff@example.test'], [
            'first_name' => 'Sam', 'last_name' => 'Teacher', 'password' => 'password', 'role' => 'teacher', 'is_active' => true,
        ]);

        return Payroll::create([
            'branch_id' => $this->branch->id, 'user_id' => $staff->id, 'basic_salary' => $net + 10000, 'gross_salary' => $net + 10000,
            'tax' => 10000, 'net_salary' => $net, 'total_cost' => $net + 15000, 'salary_month' => $month,
            'pay_date' => $payDate, 'status' => Payroll::STATUS_PAID,
        ]);
    }

    private function move(string $type, float $amount, string $date, string $reference = 'deposit', string $title = 'Move', ?int $id = null): PaymentAccountTransaction
    {
        return app(PaymentAccountService::class)->{$type}($this->box->fresh(), $amount, [
            'transaction_date' => $date, 'title' => $title, 'reference_type' => $reference, 'reference_id' => $id,
        ], false);
    }

    private function book(string $month = '2025-11'): array
    {
        return app(DaybookService::class)->book(Carbon::parse($month.'-01'), Carbon::parse('2025-09-01'));
    }

    /* ------------------------------------------------------------- M4 */

    public function test_the_cash_book_has_supplier_payments_loans_asset_sales_deposits_and_withdrawals(): void
    {
        $supplier = Supplier::create(['name' => 'Papeterie Centrale', 'is_active' => true]);
        $paid = fn (string $number, array $more = []) => SupplierPayment::create($more + [
            'supplier_id' => $supplier->id, 'number' => $number, 'payment_date' => '2025-11-04', 'amount' => 40000,
            'payment_method' => 'cash', 'payment_account_id' => $this->box->id, 'cash_account_id' => $this->cash->id,
        ]);
        $payment = $paid('SP-1');
        $paid('SP-2', ['voided_at' => now()]);

        $staff = User::create(['first_name' => 'Sam', 'last_name' => 'Teacher', 'email' => 'sam@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true]);
        $loan = fn (string $status) => StaffLoan::create([
            'branch_id' => $this->branch->id, 'user_id' => $staff->id, 'kind' => 'advance', 'title' => 'Salary advance', 'amount' => 30000,
            'instalment' => 10000, 'start_month' => '2025-12-01', 'given_on' => '2025-11-05', 'status' => $status,
        ]);
        $given = $loan(StaffLoan::STATUS_ACTIVE);
        $loan(StaffLoan::STATUS_CANCELLED);

        $category = FixedAssetCategory::create(['branch_id' => $this->branch->id, 'name' => 'Furniture', 'useful_life_years' => 5, 'method' => 'straight_line']);
        FixedAsset::create([
            'branch_id' => $this->branch->id, 'fixed_asset_category_id' => $category->id, 'code' => 'FA-1', 'name' => 'Old benches',
            'acquisition_date' => '2020-01-01', 'cost' => 100000, 'salvage_value' => 0, 'useful_life_years' => 5, 'method' => 'straight_line',
            'status' => 'disposed', 'disposal_date' => '2025-11-06', 'disposal_amount' => 15000,
        ]);

        // The box moves with the ones that name it: each is one line, not two.
        $this->move('debit', 40000, '2025-11-04', PaymentAccountTransaction::REF_SUPPLIER_PAYMENT, 'Supplier', $payment->id);
        $this->move('debit', 30000, '2025-11-05', PaymentAccountTransaction::REF_STAFF_LOAN, 'Advance', $given->id);
        $this->move('credit', 500000, '2025-11-02', 'deposit', 'Loan from the proprietor');
        $this->move('debit', 60000, '2025-11-07', 'withdrawal', 'Drawn by the proprietor');
        // Between the school's own accounts, nothing came in or went out.
        $this->move('credit', 70000, '2025-11-08', PaymentAccountTransaction::REF_TRANSFER, 'From the bank', 1);

        $book = $this->book();

        $this->assertSame(515000.0, $book['total_in']);
        $this->assertSame(130000.0, $book['total_out']);
        $this->assertSame(385000.0, $book['closing']);
        $this->assertSame(5, $book['rows']->count());
        $this->get(route('admin.daybook.index', ['month' => '2025-11']))->assertOk()
            ->assertSee('Papeterie Centrale')->assertSee('Sam Teacher')->assertSee('Old benches')
            ->assertSee('Loan from the proprietor')->assertSee('Drawn by the proprietor')->assertDontSee('From the bank');
        // None of them is income or spending the budget sheet has lost.
        $this->assertSame(0, $book['unanalysed']['count']);
    }

    public function test_what_an_account_held_when_it_was_opened_is_a_balance_and_not_money_received(): void
    {
        $this->move('credit', 800000, '2025-09-02', 'deposit', 'Opening Balance');
        $this->receipt('2025-11-03', 100000);

        $book = $this->book('2025-09');
        $this->assertSame(800000.0, $book['closing']);

        $analysis = app(DaybookService::class)->analysis(Carbon::parse('2025-09-01'), Carbon::parse('2026-07-31'));
        $this->assertSame(100000.0, $analysis['total_in']);
        $this->assertSame(800000.0, $analysis['opening']);
        $this->assertSame(900000.0, $analysis['closing']);

        // The sheet's own opening cash is the same money: once, not twice.
        $sheet = new Budget(['opening_balance' => 750000]);
        $sheet->start_date = Carbon::parse('2025-09-01');
        $sheet->end_date = Carbon::parse('2026-07-31');
        $this->assertSame(850000.0, app(DaybookService::class)->analysis(Carbon::parse('2025-09-01'), Carbon::parse('2026-07-31'), $sheet)['closing']);
    }

    public function test_the_book_says_how_much_of_it_names_no_cash_box(): void
    {
        $this->receipt('2025-11-03', 100000);
        $this->expense('2025-11-04', 20000, $this->box->id);

        $book = $this->book();
        $this->assertSame(1, $book['unlinked']['count']);
        $this->assertSame(100000.0, $book['unlinked']['amount']);
        $this->get(route('admin.daybook.index', ['month' => '2025-11']))->assertOk()
            ->assertSee(route('admin.payment-account-report.unlinked'), false);
    }

    /* ------------------------------------------------------------- M5 */

    public function test_the_state_of_the_school_counts_fees_as_income_and_salaries_as_spending(): void
    {
        $this->receipt('2025-10-03', 100000);
        $this->receipt('2025-10-04', 9000, 'student_credit');   // moved no money
        $this->receipt('2025-08-20', 5000);                     // before the term
        Income::create(['branch_id' => $this->branch->id, 'category_id' => $this->canteen->id, 'title' => 'Canteen', 'amount' => 10000, 'date' => '2025-10-10', 'status' => true]);
        $this->expense('2025-10-12', 20000);
        $this->salary('2025-10-31', 45000);                     // costs the school 60,000
        $supplier = Supplier::create(['name' => 'Papeterie Centrale', 'is_active' => true]);
        SupplierPayment::create(['supplier_id' => $supplier->id, 'number' => 'SP-1', 'payment_date' => '2025-11-04', 'amount' => 5000, 'payment_account_id' => $this->box->id, 'cash_account_id' => $this->cash->id]);

        $finance = app(SchoolSituationReportService::class)->forTerm($this->term)['finance'];

        $this->assertSame(110000.0, $finance['income']);
        $this->assertSame(85000.0, $finance['expense']);
        $this->assertSame(25000.0, $finance['surplus']);
        $this->assertSame(60000.0, $finance['staff_cost']);
        $this->assertSame(54.5, $finance['staff_share']);

        $this->get(route('admin.analytics.school-report', ['term_id' => $this->term->id]))->assertOk()
            ->assertSee('110,000')->assertSee('85,000');
    }

    /* ------------------------------------------------------------- M6 */

    public function test_an_account_statement_opens_and_closes_on_its_own_dates(): void
    {
        $this->move('credit', 100000, '2025-09-10', 'deposit', 'First');
        $this->move('debit', 30000, '2025-11-10', 'withdrawal', 'November');
        // Typed last, dated first.
        $this->move('credit', 5000, '2025-09-05', 'deposit', 'Late paper');

        $page = $this->get(route('admin.payment-account-report.statement', [$this->box, 'date_from' => '2025-10-01', 'date_to' => '2025-10-31']))->assertOk();
        $this->assertSame(105000.0, (float) $page->viewData('opening'));
        $this->assertSame(105000.0, (float) $page->viewData('closing'));

        $page = $this->get(route('admin.payment-account-report.statement', [$this->box, 'date_from' => '2025-09-01', 'date_to' => '2025-11-30']))->assertOk();
        $this->assertSame(0.0, (float) $page->viewData('opening'));
        $this->assertSame(75000.0, (float) $page->viewData('closing'));
        $this->assertSame(['5000.00', '105000.00', '75000.00'], $page->viewData('transactions')->pluck('balance_after')->all());
    }

    public function test_the_running_balance_stays_right_when_a_line_is_dated_back_or_taken_out(): void
    {
        $first = $this->move('credit', 100000, '2025-09-10', 'deposit', 'First');
        $middle = $this->move('debit', 30000, '2025-10-10', 'withdrawal', 'Middle');
        $last = $this->move('credit', 1000, '2025-11-10', 'deposit', 'Last');
        $late = $this->move('credit', 5000, '2025-10-01', 'deposit', 'Late paper');

        $after = fn (PaymentAccountTransaction $t) => (float) $t->fresh()->balance_after;
        $this->assertSame([100000.0, 105000.0, 75000.0, 76000.0], [$after($first), $after($late), $after($middle), $after($last)]);

        app(PaymentAccountService::class)->reverseTransaction($middle->fresh());
        $this->assertSame([100000.0, 105000.0, 106000.0], [$after($first), $after($late), $after($last)]);
        $this->assertSame(106000.0, (float) $this->box->fresh()->current_balance);
    }

    public function test_a_salary_paid_without_a_cash_box_can_be_linked_to_one(): void
    {
        $this->move('credit', 200000, '2025-09-10', 'deposit', 'First');
        $payslip = $this->salary('2025-10-31', 45000);

        $this->get(route('admin.payment-account-report.unlinked'))->assertOk()->assertSee('Sam Teacher');
        $this->post(route('admin.payment-account-report.link'), [
            'record_type' => 'payroll', 'record_id' => $payslip->id, 'payment_account_id' => $this->box->id,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame($this->box->id, $payslip->fresh()->payment_account_id);
        $this->assertSame(155000.0, (float) $this->box->fresh()->current_balance);
        $line = PaymentAccountTransaction::where('reference_type', 'payroll')->sole();
        $this->assertSame([$payslip->id, '2025-10-31', 'debit'], [(int) $line->reference_id, $line->transaction_date->toDateString(), $line->transaction_type]);

        // Unpaying it later takes the money back out of the book.
        $this->get(route('admin.payment-account-report.unlinked'))->assertOk()->assertDontSee('Sam Teacher');
    }

    public function test_an_unpaid_salary_cannot_be_linked(): void
    {
        $payslip = $this->salary('2025-10-31', 45000);
        $payslip->update(['status' => Payroll::STATUS_UNPAID]);

        $this->post(route('admin.payment-account-report.link'), [
            'record_type' => 'payroll', 'record_id' => $payslip->id, 'payment_account_id' => $this->box->id,
        ])->assertSessionHas('error');
        $this->assertNull($payslip->fresh()->payment_account_id);
    }
}
