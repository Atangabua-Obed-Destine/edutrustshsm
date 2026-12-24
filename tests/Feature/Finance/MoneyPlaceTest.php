<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\Form;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Support\MoneyPlace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Round 4 review, M18: cash "Paid into: Bank" was not questioned, a bank
 * account could be the cash account of the ledger, and an expense paid in
 * cash did not have to say from which box.
 */
class MoneyPlaceTest extends TestCase
{
    use RefreshDatabase;

    private User $bursar;

    /** @var array<string, PaymentAccount> */
    private array $box;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-05 09:00:00');
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        SchoolSetting::create(['school_name' => 'Trial College', 'school_code' => 'TC', 'school_level_mode' => 'secondary']);
        $this->bursar = User::create(['first_name' => 'Ben', 'last_name' => 'Bursar', 'email' => 'ben@place.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);
        $this->bursar->roles()->sync(Role::whereIn('name', ['admin', 'accountant'])->pluck('id'));
        $this->bursar->branches()->attach(Branch::value('id'), ['is_default' => true]);
        foreach (['cash' => 'cash-box', 'bank' => 'bank-account', 'mobile' => 'mobile-money'] as $kind => $slug) {
            $this->box[$kind] = PaymentAccount::create(['title' => ucfirst($kind).' one', 'account_type_id' => PaymentAccountType::where('slug', $slug)->value('id'), 'opening_balance' => 0, 'current_balance' => 500000, 'status' => true]);
        }
        $this->actingAs($this->bursar);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fee(): StudentFee
    {
        $year = AcademicSession::create(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create(['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-01', 'end_date' => '2026-12-20', 'is_current' => true]);
        $form = Form::where('short_name', 'F1')->sole();
        $class = ClassSection::create(['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $pupil = Student::create(['student_id' => 'TC1', 'first_name' => 'Bih', 'last_name' => 'Pupil', 'date_of_birth' => '2014-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-07']);
        $enrolment = StudentEnrollment::create(['student_id' => $pupil->id, 'academic_session_id' => $year->id, 'term_id' => $term->id, 'class_section_id' => $class->id, 'enrollment_date' => '2026-09-07', 'status' => 'active']);

        return StudentFee::create(['student_enrollment_id' => $enrolment->id, 'fee_category_id' => FeeCategory::where('code', 'TUI')->value('id'), 'original_amount' => 100000, 'net_amount' => 100000, 'paid_amount' => 0, 'balance' => 100000, 'status' => 'unpaid', 'due_date' => '2026-12-01']);
    }

    public function test_cash_into_the_bank_is_asked_about_before_it_is_recorded(): void
    {
        $fee = $this->fee();
        $pay = fn (string $method, string $box, array $more = []) => $this->postJson(route('admin.collect-fees.store-payment'), $more + [
            'student_fee_id' => $fee->id, 'amount' => 1000, 'payment_method' => $method, 'payment_date' => '2026-10-05',
            'payment_account_id' => $this->box[$box]->id, 'transaction_ref' => $method === 'cash' ? null : 'MP'.random_int(100000, 999999),
        ]);

        $pay('cash', 'bank')->assertUnprocessable()->assertJsonValidationErrors(['place_checked' => 'Bank one is not a cash box']);
        $pay('mtn_momo', 'cash')->assertUnprocessable()->assertJsonValidationErrors(['place_checked' => 'Cash one is a cash box']);
        $this->assertSame(0, Payment::count());

        $pay('cash', 'cash')->assertOk();
        $pay('mtn_momo', 'mobile')->assertOk();
        $pay('mtn_momo', 'bank')->assertOk(); // swept into the bank
        $pay('cash', 'bank', ['place_checked' => 1])->assertOk();
        $this->assertSame(4, Payment::count());

        $this->get(route('admin.collect-fees.index'))->assertOk()->assertSee('moneyPlaceDoubt', false);
    }

    public function test_a_school_with_one_account_is_not_asked(): void
    {
        $this->box['cash']->update(['status' => false]);
        $this->assertNull(MoneyPlace::doubt('cash', $this->box['bank']));
        $this->box['cash']->update(['status' => true]);
        $this->assertNotNull(MoneyPlace::doubt('cash', $this->box['bank']));
        $this->box['bank']->update(['status' => false]);
        $this->box['mobile']->update(['status' => false]);
        $this->assertNull(MoneyPlace::doubt('Bank', $this->box['cash']));
        $this->assertNull(MoneyPlace::doubt('Other', $this->box['cash']));
        $this->assertNull(MoneyPlace::doubt(null, null));
    }

    public function test_an_expense_says_which_box_it_was_paid_from(): void
    {
        $expense = ['category_id' => ExpenseCategory::create(['title' => 'Chalk', 'slug' => 'chalk', 'status' => true])->id, 'title' => 'Chalk', 'amount' => 2000, 'date' => '2026-10-05', 'payment_method' => 'Cash'];
        $this->get(route('admin.account.expense.create'))->assertOk()->assertSee('data-money-place', false)->assertDontSee('data-method=', false)->assertDontSee('Select Payment Account (Optional)');

        $this->post(route('admin.account.expense.store'), $expense)->assertSessionHasErrors('payment_account_id');
        $this->post(route('admin.account.expense.store'), $expense + ['payment_account_id' => $this->box['bank']->id])->assertSessionHasErrors('place_checked');
        $this->assertSame(0, Expense::count());
        $this->post(route('admin.account.expense.store'), $expense + ['payment_account_id' => $this->box['cash']->id])->assertSessionHasNoErrors();
        $this->assertSame('498000.00', $this->box['cash']->fresh()->current_balance);

        // What was said to be right is not asked again when only the note changes.
        $this->post(route('admin.account.expense.store'), ['title' => 'Chalk again'] + $expense + ['payment_account_id' => $this->box['bank']->id, 'place_checked' => 1])->assertSessionHasNoErrors();
        $odd = Expense::where('title', 'Chalk again')->sole();
        $this->put(route('admin.account.expense.update', $odd), ['title' => 'Chalk again', 'note' => 'For Form 1'] + $expense + ['payment_account_id' => $this->box['bank']->id])->assertSessionHasNoErrors();
        $this->assertSame('For Form 1', $odd->fresh()->note);

        // One recorded without an account before this rule can still be corrected.
        $old = Expense::create(['title' => 'Old', 'note' => null, 'created_by' => $this->bursar->id] + $expense);
        $this->put(route('admin.account.expense.update', $old), ['title' => 'Old one'] + $expense)->assertSessionHasNoErrors();
        $this->assertSame('Old one', $old->fresh()->title);
    }

    public function test_an_income_says_which_box_it_went_into(): void
    {
        $income = ['category_id' => IncomeCategory::create(['title' => 'Gifts', 'slug' => 'gifts', 'status' => true])->id, 'title' => 'Gift', 'amount' => 2000, 'date' => '2026-10-05', 'payment_method' => 'Bank'];
        $this->post(route('admin.account.income.store'), $income)->assertSessionHasErrors('payment_account_id');
        $this->post(route('admin.account.income.store'), $income + ['payment_account_id' => $this->box['cash']->id])->assertSessionHasErrors('place_checked');
        $this->post(route('admin.account.income.store'), $income + ['payment_account_id' => $this->box['bank']->id])->assertSessionHasNoErrors();
        $this->assertSame(1, Income::count());

        // A school that keeps no cash box here records as before.
        PaymentAccount::query()->update(['status' => false]);
        $this->post(route('admin.account.income.store'), $income)->assertSessionHasNoErrors();
        $this->assertSame(2, Income::count());
    }

    public function test_a_bank_account_is_not_the_cash_account_of_the_ledger(): void
    {
        $code = fn (string $code) => ChartOfAccount::postable()->where('account_code', $code)->value('id');
        $account = fn (string $type, string $ledger) => ['title' => 'New', 'account_type_id' => PaymentAccountType::where('slug', $type)->value('id'), 'chart_of_account_id' => $code($ledger), 'opening_balance' => 0, 'status' => 1];
        $this->assertNotNull($code('571'));

        $this->post(route('admin.payment-account.store'), $account('bank-account', '571'))->assertSessionHasErrors('chart_of_account_id');
        $this->post(route('admin.payment-account.store'), $account('cash-box', '521'))->assertSessionHasErrors('chart_of_account_id');
        $this->post(route('admin.payment-account.store'), $account('bank-account', '521'))->assertSessionHasNoErrors();
        $this->post(route('admin.payment-account.store'), $account('cash-box', '571'))->assertSessionHasNoErrors();

        // One linked that way before can be renamed; its link is only judged when it changes.
        $old = $this->box['bank'];
        $old->update(['chart_of_account_id' => $code('571')]);
        $this->put(route('admin.payment-account.update', $old), ['title' => 'Renamed'] + $account('bank-account', '571'))->assertSessionHasNoErrors();
        $this->put(route('admin.payment-account.update', $this->box['mobile']), $account('mobile-money', '571'))->assertSessionHasErrors('chart_of_account_id');
        $this->get(route('admin.configuration-health.index'))->assertOk()->assertSee('Renamed')->assertSee('An account is linked to the wrong ledger account');
    }

    /** Salaries, loans and refunds could go out of no box at all. */
    public function test_money_paid_out_says_which_box_it_left(): void
    {
        $staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'email' => 'sam@place.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true, 'staff_id' => 'ST1', 'basic_salary' => 100000, 'salary_type' => 1]);
        $loan = ['reviewed' => 1, 'user_id' => $staff->id, 'kind' => 'advance', 'amount' => 20000, 'instalment' => 10000, 'start_month' => '2026-11', 'given_on' => '2026-10-02'];
        $this->post(route('admin.staff-loans.store'), $loan)->assertSessionHasErrors(['payment_account_id' => 'Choose the cash box or bank account the money is paid from.']);
        $this->assertSame(0, \App\Models\StaffLoan::count());

        $slip = \App\Models\Payroll::create(['branch_id' => Branch::value('id'), 'user_id' => $staff->id, 'basic_salary' => 100000, 'gross_salary' => 100000, 'net_salary' => 100000, 'total_cost' => 100000, 'salary_month' => '2026-09', 'status' => \App\Models\Payroll::STATUS_UNPAID]);
        $pay = ['reviewed' => 1, 'payment_method' => 'Cash', 'pay_date' => '2026-10-02'];
        $this->post(route('admin.payroll.pay', $slip), $pay)->assertSessionHasErrors('payment_account_id');
        $this->post(route('admin.payroll.bulk'), $pay + ['action' => 'pay', 'salary_month' => '2026-09', 'users' => [$staff->id]])->assertSessionHasErrors('payment_account_id');
        $this->assertFalse($slip->fresh()->isPaid());

        // Approving moves no money: no box is asked for.
        $this->post(route('admin.payroll.bulk'), ['action' => 'approve', 'payment_account_id' => '', 'salary_month' => '2026-09', 'users' => [$staff->id]])->assertSessionHasNoErrors();
        $this->get(route('admin.payroll.index'))->assertOk();
        $this->get(route('admin.staff-loans.index'))->assertOk();
    }
}
