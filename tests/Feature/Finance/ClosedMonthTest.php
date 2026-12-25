<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\Budget;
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
use App\Models\JournalEntry;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountTransfer;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\SchoolSetting;
use App\Models\StaffLoan;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\Accounting\PeriodControls;
use App\Services\BudgetActualsService;
use App\Services\DaybookService;
use App\Services\PaymentAccountService;
use App\Services\PaymentReversalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * "Closed" protects the records, not only the ledger (round 4, M7).
 *
 * An expense of a closed month could be deleted: its row left the expense
 * list and the cash book of that month, while the ledger put the correction
 * on today. The month that was checked and signed no longer agreed with its
 * own books. January is closed here; it is the middle of March.
 */
class ClosedMonthTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private PaymentAccount $cash;
    private PaymentAccount $bank;
    private ExpenseCategory $upkeep;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-15 10:00:00');
        Storage::fake('local');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $year = FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true, 'is_closed' => false]);
        $year->generatePeriods();
        $ledger = [];
        foreach ([['571', 5, 'debit', 'Cash'], ['521', 5, 'debit', 'Bank'], ['624', 6, 'debit', 'Upkeep'], ['758', 7, 'credit', 'Other income']] as $row) {
            $ledger[$row[0]] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $row[0], 'account_name' => $row[3], 'class_number' => $row[1], 'account_type' => 'asset', 'normal_balance' => $row[2], 'account_category' => 'detail', 'is_active' => true]);
        }
        $type = PaymentAccountType::create(['branch_id' => $this->branch->id, 'title' => 'Cash', 'slug' => 'cash', 'status' => true]);
        foreach (['cash' => '571', 'bank' => '521'] as $key => $code) {
            $this->$key = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => ucfirst($key), 'account_type_id' => $type->id, 'chart_of_account_id' => $ledger[$code]->id, 'opening_balance' => 500000, 'current_balance' => 500000, 'status' => true]);
        }
        $this->upkeep = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Upkeep', 'slug' => 'upkeep', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $this->upkeep->id, 'debit_account_id' => $ledger['624']->id, 'credit_account_id' => $ledger['571']->id, 'status' => 'active']);
        $gifts = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Gifts', 'slug' => 'gifts', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $gifts->id, 'debit_account_id' => $ledger['571']->id, 'credit_account_id' => $ledger['758']->id, 'status' => 'active']);
    }

    private function expense(string $date, float $amount = 20000): Expense
    {
        $this->post(route('admin.account.expense.store'), $this->form($date, $amount) + ['attach' => UploadedFile::fake()->create('bill.pdf', 10)])->assertSessionHasNoErrors()->assertSessionMissing('error');

        return Expense::latest('id')->first();
    }

    private function form(string $date, float $amount = 20000, array $change = []): array
    {
        return $change + ['category_id' => $this->upkeep->id, 'title' => 'Paint', 'amount' => $amount, 'date' => $date, 'payment_method' => 'cash', 'payment_account_id' => $this->cash->id];
    }

    private function closeJanuary(): void
    {
        app(PeriodControls::class)->closeMonth(AccountingPeriod::where('period_number', 1)->sole(), $this->admin->id);
    }

    /** What the closed month says: the cash book's lines and the ledger's entries. */
    private function january(): array
    {
        return [
            PaymentAccountTransaction::whereDate('transaction_date', '<=', '2026-01-31')->orderBy('id')->get(['id', 'amount', 'transaction_type'])->toArray(),
            JournalEntry::count(), (float) $this->cash->fresh()->current_balance, (float) $this->bank->fresh()->current_balance,
        ];
    }

    private function refused($response): void
    {
        $response->assertSessionHas('error', fn ($m) => str_contains($m, 'closed') && str_contains($m, 'January'));
    }

    public function test_an_expense_of_a_closed_month_is_not_deleted_and_its_paper_is_kept(): void
    {
        $expense = $this->expense('2026-01-20');
        $this->closeJanuary();
        $before = $this->january();

        $this->refused($this->delete(route('admin.account.expense.destroy', $expense)));
        $this->assertNotNull(Expense::find($expense->id));
        $this->assertSame($before, $this->january());
        Storage::disk('local')->assertExists($expense->attach);
    }

    public function test_the_money_of_an_expense_of_a_closed_month_does_not_change_but_its_note_can(): void
    {
        $expense = $this->expense('2026-01-20');
        $this->closeJanuary();
        $before = $this->january();

        $this->refused($this->put(route('admin.account.expense.update', $expense), $this->form('2026-01-20', 25000)));
        $this->refused($this->put(route('admin.account.expense.update', $expense), $this->form('2026-03-01')));
        $this->refused($this->put(route('admin.account.expense.update', $expense), $this->form('2026-01-20', 20000, ['payment_account_id' => $this->bank->id])));
        $this->assertEquals(20000, (float) $expense->fresh()->amount);
        $this->assertSame($before, $this->january());

        $this->put(route('admin.account.expense.update', $expense), $this->form('2026-01-20', 20000, ['note' => 'Bill no. 14']))->assertSessionHas('success');
        $this->assertSame('Bill no. 14', $expense->fresh()->note);
        $this->assertSame($before, $this->january(), 'the cash book line is the same one, not a new one');
    }

    public function test_an_expense_is_not_moved_into_a_closed_month(): void
    {
        $expense = $this->expense('2026-03-02');
        $this->closeJanuary();

        $this->refused($this->put(route('admin.account.expense.update', $expense), $this->form('2026-01-20')));
        $this->assertSame('2026-03-02', $expense->fresh()->date->toDateString());
        // In an open month it is corrected as before.
        $this->put(route('admin.account.expense.update', $expense), $this->form('2026-03-02', 30000))->assertSessionHas('success');
        $this->assertEquals(470000, (float) $this->cash->fresh()->current_balance);
        $this->delete(route('admin.account.expense.destroy', $expense))->assertSessionHas('success');
        Storage::disk('local')->assertMissing($expense->attach);
        $this->assertEquals(500000, (float) $this->cash->fresh()->current_balance);
    }

    public function test_an_income_of_a_closed_month_stays(): void
    {
        $form = ['category_id' => IncomeCategory::sole()->id, 'title' => 'Gift', 'amount' => 15000, 'date' => '2026-01-10', 'payment_method' => 'cash', 'payment_account_id' => $this->cash->id];
        $this->post(route('admin.account.income.store'), $form)->assertSessionHasNoErrors();
        $income = Income::sole();
        $this->closeJanuary();
        $before = $this->january();

        $this->refused($this->delete(route('admin.account.income.destroy', $income)));
        $this->refused($this->put(route('admin.account.income.update', $income), ['amount' => 9000] + $form));
        $this->assertEquals(15000, (float) $income->fresh()->amount);
        $this->assertSame($before, $this->january());
        $this->put(route('admin.account.income.update', $income), ['note' => 'From the alumni'] + $form)->assertSessionHas('success');
        $this->assertSame($before, $this->january());
    }

    public function test_a_transfer_or_a_deposit_of_a_closed_month_is_not_deleted(): void
    {
        $this->post(route('admin.payment-account-transfer.store'), ['from_account_id' => $this->cash->id, 'to_account_id' => $this->bank->id, 'amount' => 100000, 'transfer_date' => '2026-01-15', 'reviewed' => 1])->assertSessionHas('success');
        $this->post(route('admin.payment-account.deposit', $this->cash), ['amount' => 7000, 'transaction_date' => '2026-01-16', 'reason' => 'surplus', 'reviewed' => 1])->assertSessionHasNoErrors();
        $deposit = PaymentAccountTransaction::where('amount', 7000)->sole();
        $this->closeJanuary();
        $before = $this->january();

        $this->refused($this->delete(route('admin.payment-account-transfer.destroy', PaymentAccountTransfer::sole()), ['reviewed' => 1]));
        $this->refused($this->delete(route('admin.payment-account.transaction.destroy', $deposit)));
        $this->assertSame($before, $this->january());
        $this->assertSame(1, PaymentAccountTransfer::count());

        // Nor is a new one dated into it: nobody owes a transfer a date in January.
        $this->refused($this->post(route('admin.payment-account.withdraw', $this->cash), ['amount' => 1000, 'transaction_date' => '2026-01-20', 'reason' => 'shortage', 'reviewed' => 1]));
        $this->refused($this->post(route('admin.payment-account-transfer.store'), ['from_account_id' => $this->cash->id, 'to_account_id' => $this->bank->id, 'amount' => 1000, 'transfer_date' => '2026-01-20', 'reviewed' => 1]));
        $this->assertSame($before, $this->january());
    }

    public function test_a_salary_or_a_loan_paid_in_a_closed_month_is_not_undone(): void
    {
        $staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'email' => 'sam@example.test', 'password' => 'password', 'role' => 'staff', 'is_active' => true, 'basic_salary' => 90000]);
        $payroll = Payroll::create(['branch_id' => $this->branch->id, 'user_id' => $staff->id, 'basic_salary' => 90000, 'gross_salary' => 90000, 'net_salary' => 90000, 'total_cost' => 90000, 'total_allowance' => 0, 'bonus' => 0, 'total_deduction' => 0, 'tax' => 0, 'employer_tax' => 0, 'salary_month' => '2026-01', 'status' => Payroll::STATUS_PAID, 'pay_date' => '2026-01-30', 'payment_account_id' => $this->cash->id]);
        $loan = StaffLoan::create(['branch_id' => $this->branch->id, 'user_id' => $staff->id, 'kind' => 'loan', 'title' => 'School fees', 'amount' => 30000, 'instalment' => 10000, 'start_month' => '2026-04-01', 'given_on' => '2026-01-12', 'status' => StaffLoan::STATUS_ACTIVE, 'payment_account_id' => $this->cash->id]);
        foreach ([[PaymentAccountTransaction::REF_PAYROLL, $payroll->id, 90000, '2026-01-30'], [PaymentAccountTransaction::REF_STAFF_LOAN, $loan->id, 30000, '2026-01-12']] as [$type, $id, $amount, $date]) {
            app(PaymentAccountService::class)->debit($this->cash->fresh(), $amount, ['reference_type' => $type, 'reference_id' => $id, 'transaction_date' => $date]);
        }
        $this->closeJanuary();
        $before = $this->january();

        $this->refused($this->post(route('admin.payroll.unpay', $payroll), ['reviewed' => 1]));
        $this->refused($this->post(route('admin.staff-loans.cancel', $loan), ['reviewed' => 1]));
        $this->assertTrue($payroll->fresh()->isPaid());
        $this->assertSame(StaffLoan::STATUS_ACTIVE, $loan->fresh()->status);
        $this->assertSame($before, $this->january());
    }

    public function test_the_dates_of_a_closed_budget_sheet_do_not_move(): void
    {
        $sheet = Budget::create(['branch_id' => $this->branch->id, 'title' => 'Budget 2025', 'is_institutional' => true, 'fiscal_year' => '2025', 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'total_amount' => 0, 'status' => 'closed']);

        $this->post(route('admin.budget-sheet.period', $sheet), ['start_date' => '2025-02-01', 'end_date' => '2026-01-31'])->assertSessionHas('error', fn ($m) => str_contains($m, 'closed'));
        $this->assertSame('2025-01-01', $sheet->fresh()->start_date->toDateString());
        $sheet->update(['status' => 'draft']);
        $this->post(route('admin.budget-sheet.period', $sheet), ['start_date' => '2025-02-01', 'end_date' => '2026-01-31'])->assertSessionHas('success');
    }


    // ── What the review of the first version found (24 Dec) ─────────────

    /** A pupil who owes 60 000. */
    private function owing(): StudentFee
    {
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS']);
        $year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 2, 'name' => 'Second Term', 'start_date' => '2026-01-05', 'end_date' => '2026-03-27', 'is_current' => true]);
        $form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $class = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $pat = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => 'Pat Parent', 'guardian_phone' => '677000000', 'emergency_contact_name' => 'Pat Parent', 'emergency_contact_phone' => '677000000']);
        $pupil = Student::create(['branch_id' => $this->branch->id, 'student_id' => 'TS0001', 'first_name' => 'Ann', 'last_name' => 'Pupil', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01', 'guardian_id' => $pat->id]);
        $place = StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $pupil->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $class->id, 'residence_type' => 'day', 'enrollment_date' => '2025-09-01', 'status' => 'active']);
        $tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true]);

        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $place->id, 'fee_category_id' => $tuition->id, 'original_amount' => 60000, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => 60000, 'paid_amount' => 0, 'balance' => 60000, 'status' => 'unpaid']);
    }

    private function take(StudentFee $fee, string $date, float $amount = 10000)
    {
        return $this->postJson(route('admin.collect-fees.store-payment'), ['student_fee_id' => $fee->id, 'amount' => $amount, 'payment_method' => 'cash', 'payment_date' => $date, 'payment_account_id' => $this->cash->id]);
    }

    public function test_nothing_new_is_dated_in_a_closed_month(): void
    {
        $fee = $this->owing();
        $staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'email' => 'sam@example.test', 'password' => 'password', 'role' => 'staff', 'is_active' => true, 'basic_salary' => 90000]);
        $payroll = Payroll::create(['branch_id' => $this->branch->id, 'user_id' => $staff->id, 'basic_salary' => 90000, 'gross_salary' => 90000, 'net_salary' => 90000, 'total_cost' => 90000, 'total_allowance' => 0, 'bonus' => 0, 'total_deduction' => 0, 'tax' => 0, 'employer_tax' => 0, 'salary_month' => '2026-02', 'status' => Payroll::STATUS_UNPAID]);
        $this->closeJanuary();
        $before = $this->january();

        $this->refused($this->post(route('admin.account.expense.store'), $this->form('2026-01-20')));
        $this->refused($this->post(route('admin.account.income.store'), ['category_id' => IncomeCategory::sole()->id] + $this->form('2026-01-20')));
        $this->take($fee, '2026-01-20')->assertStatus(422)->assertSee('January');
        $this->refused($this->post(route('admin.payroll.pay', $payroll), ['payment_method' => 'cash', 'payment_account_id' => $this->cash->id, 'pay_date' => '2026-01-20', 'reviewed' => 1]));
        $this->refused($this->post(route('admin.staff-loans.store'), ['user_id' => $staff->id, 'kind' => 'loan', 'amount' => 30000, 'instalment' => 10000, 'start_month' => '2026-04', 'given_on' => '2026-01-20', 'payment_account_id' => $this->cash->id, 'reviewed' => 1]));

        $this->assertSame([0, 0, 0, 0], [Expense::count(), Income::count(), Payment::count(), StaffLoan::count()]);
        $this->assertSame($before, $this->january());

        // Dated today it goes in, and can be taken out again.
        $expense = $this->expense('2026-03-15');
        $this->delete(route('admin.account.expense.destroy', $expense))->assertSessionHas('success');
        $this->take($fee, '2026-03-15')->assertSuccessful();
    }

    public function test_a_parents_payment_of_a_closed_month_is_recorded_today_and_keeps_its_date_in_words(): void
    {
        $fee = $this->owing();
        $sent = ParentPaymentSubmission::create(['branch_id' => $this->branch->id, 'guardian_id' => $fee->enrollment->student->guardian_id, 'student_enrollment_id' => $fee->student_enrollment_id, 'student_fee_id' => $fee->id, 'amount' => 10000, 'payment_method' => 'mtn_momo', 'transaction_ref' => '8267433902', 'payment_date' => '2026-01-20', 'receipt_path' => 'x.jpg', 'status' => 'pending']);
        $this->closeJanuary();
        $before = $this->january();

        $this->post(route('admin.parent-payments.approve', $sent), ['payment_account_id' => $this->bank->id, 'reviewed' => 1])->assertSessionHas('success');

        $receipt = Payment::sole();
        $this->assertSame('2026-03-15', $receipt->payment_date->toDateString());
        $this->assertStringContainsString('20/01/2026', $receipt->notes);
        $this->assertSame($before[0], $this->january()[0], 'the cash book of January is as it was signed');
    }

    /** Where nobody chose the date: the cash book goes with the ledger. */
    public function test_what_the_system_dates_in_a_closed_month_is_in_the_cash_book_today(): void
    {
        $this->closeJanuary();
        app(PaymentAccountService::class)->debit($this->cash->fresh(), 5000, ['title' => 'Bank charge', 'transaction_date' => '2026-01-31']);

        $line = PaymentAccountTransaction::where('amount', 5000)->sole();
        $this->assertSame('2026-03-15', $line->transaction_date->toDateString());
        $this->assertStringContainsString('31/01/2026', $line->description);
    }

    public function test_a_receipt_of_a_closed_month_undone_later_stays_in_its_month(): void
    {
        $fee = $this->owing();
        $this->take($fee, '2026-01-20')->assertSuccessful();
        $this->take($fee, '2026-02-10', 7000)->assertSuccessful();
        [$january, $february] = Payment::orderBy('id')->get()->all();
        $this->closeJanuary();

        app(PaymentReversalService::class)->reverse($january, 'Bounced');
        app(PaymentReversalService::class)->reverse($february, 'Typed twice');

        // January was closed with it: it stays there, and March gives it back.
        // February was open: it was a mistake and is gone from it.
        $book = app(DaybookService::class);
        $in = fn (string $month) => (float) $book->book(Carbon::parse($month), Carbon::parse('2026-01-01'))['total_in'];
        $this->assertSame([10000.0, 0.0, -10000.0], [$in('2026-01-01'), $in('2026-02-01'), $in('2026-03-01')]);
        $this->assertSame(['Tuition' => -10000.0], $book->rows('2026-03-01', '2026-03-31')->sole()['split']);
        $this->assertSame(0.0, (float) $book->year(Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'))['total_in']);

        $sheet = app(BudgetActualsService::class);
        $fees = fn ($from, $to) => (float) ($sheet->forPeriod($from, $to)['unallocated']['fees'] ?? 0);
        $this->assertSame([10000.0, 0.0, -10000.0, 0.0], [$fees('2026-01-01', '2026-01-31'), $fees('2026-02-01', '2026-02-28'), $fees('2026-03-01', '2026-03-31'), $fees('2026-01-01', '2026-12-31')]);

        // The same months as the cash book's own lines.
        $this->assertEquals(10000, (float) PaymentAccountTransaction::where('reference_id', $january->id)->whereDate('transaction_date', '2026-01-20')->sum('amount'));
        $this->get(route('admin.daybook.index', ['month' => '2026-03']))->assertSuccessful()->assertSee($january->receipt_number);
        $this->get(route('admin.fee-reports.index'))->assertSuccessful()
            ->assertViewHas('monthlyTrend', fn ($m) => $m->pluck('total', 'month')->map(fn ($v) => (float) $v)->all() === ['2026-01' => 10000.0, '2026-03' => -10000.0]);
    }
}
