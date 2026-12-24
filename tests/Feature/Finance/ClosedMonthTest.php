<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountTransfer;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\StaffLoan;
use App\Models\User;
use App\Services\Accounting\PeriodControls;
use App\Services\PaymentAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
        $this->post(route('admin.payment-account.deposit', $this->cash), ['amount' => 7000, 'transaction_date' => '2026-01-16', 'reviewed' => 1])->assertSessionHasNoErrors();
        $deposit = PaymentAccountTransaction::where('amount', 7000)->sole();
        $this->closeJanuary();
        $before = $this->january();

        $this->refused($this->delete(route('admin.payment-account-transfer.destroy', PaymentAccountTransfer::sole()), ['reviewed' => 1]));
        $this->refused($this->delete(route('admin.payment-account.transaction.destroy', $deposit)));
        $this->assertSame($before, $this->january());
        $this->assertSame(1, PaymentAccountTransfer::count());

        // Nor is a new one dated into it: nobody owes a transfer a date in January.
        $this->refused($this->post(route('admin.payment-account.withdraw', $this->cash), ['amount' => 1000, 'transaction_date' => '2026-01-20', 'reviewed' => 1]));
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
}
