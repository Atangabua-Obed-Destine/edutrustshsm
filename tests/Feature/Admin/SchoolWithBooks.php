<?php

namespace Tests\Feature\Admin;

use App\Models\AcademicSession;
use App\Models\AccountingPeriod;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\DefaultAccountMapping;
use App\Models\EdutrustPaySetting;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\IncomeCategory;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\SchoolSetting;
use App\Models\StaffLoan;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxSetting;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * A small school that keeps its books, and three months of its life, entered on
 * the days they happened and through the school's own screens. Every amount is
 * small enough to add up by hand; the figures are worked out in
 * EdutrustPayBooksTest beside each check.
 */
trait SchoolWithBooks
{
    protected Branch $branch;

    protected User $admin;

    protected FiscalYear $year;

    /** @var array<string, ChartOfAccount> by code */
    protected array $a = [];

    /** @var array<string, \Illuminate\Database\Eloquent\Model> */
    protected array $cat = [];

    protected PaymentAccount $bank;

    protected PaymentAccount $till;

    protected StudentEnrollment $anne;

    protected StudentEnrollment $boris;

    protected function openSchool(): void
    {
        $this->travelTo('2026-09-01 09:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $of = ['branch_id' => $this->branch->id];
        SchoolSetting::create($of + ['school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        EdutrustPaySetting::create($of + [
            'enabled' => true, 'endpoint' => 'https://console.example.test', 'institution_ref' => '11111111-1111-4111-8111-111111111111',
            'key_id' => 'etp_test', 'secret_ciphertext' => 'a-test-secret-of-sufficient-length',
        ]);

        $this->year = FiscalYear::create($of + ['name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $this->year->generatePeriods();

        foreach ([
            ['60', 'Purchases', 'heading'], ['62', 'Outside services', 'heading'], ['63', 'Other outside services', 'heading'],
            ['66', 'Staff costs', 'heading'], ['70', 'School fees', 'heading'], ['75', 'Other income', 'heading'],
            ['104', 'Owner', 'credit'], ['131', 'Result: profit', 'credit'], ['139', 'Result: loss', 'debit'], ['168', 'Other loans', 'credit'],
            ['401', 'Suppliers', 'credit'], ['408', 'Invoices not yet received', 'credit'], ['411', 'Pupils', 'debit'], ['419', 'Pupils, credit held', 'credit'],
            ['425', 'Staff advances', 'debit'], ['428', 'Deductions owed', 'credit'], ['431', 'Social insurance', 'credit'], ['447', 'State, taxes', 'credit'],
            ['521', 'Bank', 'debit'], ['571', 'Cash', 'debit'],
            ['601', 'Supplies', 'debit'], ['605', 'Electricity', 'debit'], ['624', 'Repairs', 'debit'], ['631', 'Bank charges', 'debit'], ['658', 'Sundry costs', 'debit'],
            ['661', 'Salaries', 'debit'], ['664', 'Employer contributions', 'debit'], ['701', 'Tuition', 'credit'], ['706', 'Other fees', 'credit'], ['758', 'Sundry income', 'credit'],
        ] as [$code, $name, $kind]) {
            $class = (int) $code[0];
            $this->a[$code] = ChartOfAccount::create($of + [
                'account_code' => $code, 'account_name' => $name, 'class_number' => $class,
                'account_type' => [1 => 'equity', 4 => $kind === 'debit' ? 'asset' : 'liability', 5 => 'asset', 6 => 'expense', 7 => 'revenue'][$class],
                'normal_balance' => $kind === 'heading' ? ($class === 6 ? 'debit' : 'credit') : $kind,
                'account_category' => $kind === 'heading' ? 'heading' : 'detail', 'is_active' => true,
            ]);
        }

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], $of + ['title' => 'Bank', 'status' => true]);
        $box = fn (string $title, string $code) => PaymentAccount::create($of + ['title' => $title, 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->a[$code]->id, 'ledger_linked_at' => now(), 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        [$this->bank, $this->till] = [$box('School bank', '521'), $box('Till', '571')];

        TaxSetting::create($of + ['tax_title' => 'Income tax', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['447']->id]);
        TaxSetting::create($of + ['tax_title' => 'Social insurance', 'tax_type' => 1, 'percentage' => 4.2, 'employer_percentage' => 4.2, 'paid_by' => 'both', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['431']->id]);

        $map = fn (string $kind, ?int $category, string $debit, string $credit) => DefaultAccountMapping::create($of + ['mapping_type' => $kind, 'category_id' => $category,
            'debit_account_id' => $this->a[$debit]->id, 'credit_account_id' => $this->a[$credit]->id, 'status' => 'active']);

        foreach (['Chalk' => '601', 'Repairs' => '624', 'Bank charges' => '631'] as $title => $code) {
            $this->cat[$title] = ExpenseCategory::create($of + ['title' => $title, 'slug' => Str::slug($title), 'status' => true]);
            $map('expense', $this->cat[$title]->id, $code, '571');
        }
        $this->cat['Hall hire'] = IncomeCategory::create($of + ['title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        $map('income', $this->cat['Hall hire']->id, '571', '758');

        foreach (['Tuition' => '701', 'Exam fee' => '706'] as $name => $code) {
            $this->cat[$name] = FeeCategory::create($of + ['name' => $name, 'code' => strtoupper(Str::substr($name, 0, 3)), 'is_tuition' => $name === 'Tuition', 'is_active' => true, 'is_mandatory' => true]);
            $map('fee_payment', $this->cat[$name]->id, '571', $code);
        }
        $map('student_credit', null, '571', '419');
        $map('credit_applied', null, '419', '701');

        $session = AcademicSession::create($of + ['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create($of + ['term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-01', 'end_date' => '2026-12-18', 'is_current' => true]);
        $form = Form::create($of + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $class = ClassSection::create($of + ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $enrol = function (string $first, string $number) use ($of, $session, $term, $class) {
            $student = Student::create($of + ['student_id' => $number, 'first_name' => $first, 'last_name' => 'Pupil', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-01']);

            return StudentEnrollment::create($of + ['student_id' => $student->id, 'academic_session_id' => $session->id, 'term_id' => $term->id, 'class_section_id' => $class->id,
                'residence_type' => 'day', 'enrollment_date' => '2026-09-01', 'status' => 'active']);
        };
        [$this->anne, $this->boris] = [$enrol('Anne', 'TS1'), $enrol('Boris', 'TS2')];
    }

    /** September: the owner's money, two bills, one receipt, one expense. */
    protected function playSeptember(): void
    {
        $this->on('2026-09-01');
        $this->deposit($this->bank, 1000000, 'owner');

        $this->on('2026-09-07');
        $this->bill($this->anne, 'Tuition', 100000, '2026-10-15');
        $this->bill($this->boris, 'Tuition', 100000, null);

        $this->on('2026-09-10');
        $this->receipt($this->anne, 'Tuition', 60000, 'cash');

        $this->on('2026-09-15');
        $this->expense('Chalk', 25000, '2026-09-15');
    }

    /** October: an overpayment and its credit used, a bill part paid, an advance, a salary, tax paid over, a late expense, a bank statement. */
    protected function playOctober(): void
    {
        // Anne owes 40,000 and pays 70,000: 30,000 is held for her.
        $this->on('2026-10-05');
        $this->receipt($this->anne, 'Tuition', 70000, 'bank_transfer');

        $this->on('2026-10-06');
        $staff = User::create(['first_name' => 'Sam', 'last_name' => 'Teacher', 'email' => 'sam@example.test', 'password' => 'password', 'role' => 'teacher', 'is_active' => true, 'staff_id' => 'ST001', 'basic_salary' => 200000, 'salary_type' => 1]);
        $staff->branches()->attach($this->branch->id, ['is_default' => true]);
        \App\Models\StaffBankAccount::create(['user_id' => $staff->id, 'bank_name' => 'Test Bank', 'account_name' => 'Sam Teacher', 'account_number' => '0001']);
        $this->done($this->post(route('admin.staff-loans.store'), ['user_id' => $staff->id, 'kind' => 'advance', 'amount' => 50000, 'instalment' => 20000,
            'start_month' => '2026-10', 'given_on' => '2026-10-06', 'payment_account_id' => $this->bank->id, 'reviewed' => 1]));

        $this->on('2026-10-08');
        $exam = $this->bill($this->anne, 'Exam fee', 50000, '2026-10-20');
        $this->done($this->post(route('admin.student-credits.apply'), ['student_enrollment_id' => $this->anne->id, 'student_fee_id' => $exam->id, 'reviewed' => 1]));

        $this->on('2026-10-12');
        $this->receipt($this->boris, 'Tuition', 15000, 'cash');
        $supplier = Supplier::create(['name' => 'Wood and Iron', 'payment_terms_days' => 30, 'is_active' => true]);
        $this->done($this->post(route('admin.supplier-bills.store'), ['supplier_id' => $supplier->id, 'kind' => 'bill', 'supplier_reference' => 'WI-118', 'bill_date' => '2026-10-12',
            'lines' => [['expense_category_id' => $this->cat['Repairs']->id, 'description' => 'Roof repairs', 'amount' => 120000]]]));
        $this->done($this->post(route('admin.supplier-bills.approve', SupplierBill::latest('id')->firstOrFail()), ['reviewed' => 1]));

        $this->on('2026-10-20');
        $this->done($this->post(route('admin.supplier-payments.store'), ['supplier_id' => $supplier->id, 'payment_date' => '2026-10-20', 'amount' => 50000,
            'payment_account_id' => $this->bank->id, 'payment_method' => 'Cheque', 'allocation_mode' => 'oldest', 'reviewed' => 1]));

        // Gross 200,000: tax 20,000, social insurance 8,400 from each side, 20,000 of the advance: 151,600 leaves the bank.
        $this->on('2026-10-31');
        $loan = StaffLoan::latest('id')->firstOrFail();
        $this->done($this->post(route('admin.payroll.store', $staff), ['salary_month' => '2026-10', 'deductions' => [['title' => $loan->title, 'amount' => 20000, 'staff_loan_id' => $loan->id]]]));
        $this->done($this->post(route('admin.payroll.pay', Payroll::latest('id')->firstOrFail()), ['payment_method' => 'Bank', 'payment_account_id' => $this->bank->id, 'pay_date' => '2026-10-31', 'reviewed' => 1]));
        $this->done($this->post(route('admin.tax-remittances.store'), ['liability_account_id' => $this->a['447']->id, 'source_account_id' => $this->a['521']->id,
            'salary_month' => '2026-10', 'amount' => 20000, 'payment_date' => '2026-10-31', 'payment_account_id' => $this->bank->id, 'reviewed' => 1]));
        $this->entry('2026-10-31', 'Electricity, invoice not yet received', '605', '408', 30000);

        // Found in a drawer after the month had ended, and entered for its own day.
        $this->on('2026-11-03');
        $this->expense('Chalk', 8000, '2026-10-28');

        // The cheque of 50,000 is not on the statement yet: the bank has 848,400, the books 798,400.
        $this->done($this->post(route('admin.bank-reconciliations.store'), ['chart_of_account_id' => $this->a['521']->id, 'statement_date' => '2026-10-31',
            'statement_closing_balance' => 848400, 'statement_reference' => 'STMT-10']));
        $check = BankReconciliation::latest('id')->firstOrFail();
        $seen = $check->items()->get()->reject(fn ($i) => (float) $i->amount === -50000.0 && str_contains((string) $i->description, 'Wood'))->pluck('id')->all();
        $this->done($this->post(route('admin.bank-reconciliations.ticks', $check), ['statement_closing_balance' => 848400, 'statement_reference' => 'STMT-10', 'cleared' => $seen]));
        $this->done($this->post(route('admin.bank-reconciliations.complete', $check), ['reviewed' => 1]));
        $this->assertSame('completed', $check->fresh()->status);
    }

    /** November: September and October closed; a receipt of October taken back; a loan; bank charges; a draft. */
    protected function playNovember(): void
    {
        $this->on('2026-11-05');
        $this->closeMonthsUpTo('2026-10');
        $accrual = JournalEntry::where('description', 'Electricity, invoice not yet received')->firstOrFail();
        $this->done($this->post(route('admin.journal-entries.reverse', $accrual), ['date' => '2026-11-01', 'reason' => 'The invoice will come as a bill', 'reviewed' => 1]));

        $this->on('2026-11-10');
        $this->done($this->post(route('admin.payments.reverse', Payment::where('amount', 15000)->firstOrFail()), ['reason' => 'Entered for the wrong pupil']));

        $this->on('2026-11-12');
        $this->receipt($this->boris, 'Tuition', 40000, 'cash');
        $this->done($this->post(route('admin.payment-account.withdraw', $this->bank), ['amount' => 2500, 'transaction_date' => '2026-11-12', 'reason' => 'bank_charges', 'reviewed' => 1]));

        $this->on('2026-11-15');
        $this->deposit($this->bank, 100000, 'other_loan');

        $this->on('2026-11-20');
        $this->entry('2026-11-20', 'Not posted yet', '605', '408', 5000, post: false);
    }

    /* ------------------------------------------------------------ steps */

    protected function on(string $day): void
    {
        $this->travelTo($day.' 10:00:00');
        $this->actingAs($this->admin->fresh());
    }

    private function done($response): void
    {
        $response->assertSessionHasNoErrors();
        $this->assertNull(session('error'));
        $this->assertLessThan(400, $response->getStatusCode());
    }

    protected function deposit(PaymentAccount $into, float $amount, string $reason): void
    {
        $this->done($this->post(route('admin.payment-account.deposit', $into), ['amount' => $amount, 'transaction_date' => today()->toDateString(), 'reason' => $reason, 'reviewed' => 1]));
    }

    protected function bill(StudentEnrollment $pupil, string $fee, float $amount, ?string $due): StudentFee
    {
        return StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $pupil->id, 'fee_category_id' => $this->cat[$fee]->id, 'original_amount' => $amount,
            'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid', 'due_date' => $due]);
    }

    protected function receipt(StudentEnrollment $pupil, string $fee, float $amount, string $method, ?string $day = null): void
    {
        $this->postJson(route('admin.collect-fees.store-payment'), [
            'student_fee_id' => StudentFee::where('student_enrollment_id', $pupil->id)->where('fee_category_id', $this->cat[$fee]->id)->value('id'),
            'amount' => $amount, 'payment_method' => $method, 'payment_date' => $day ?? today()->toDateString(), 'transaction_ref' => $method === 'cash' ? null : 'TX-'.today()->format('md'),
            'payment_account_id' => ($method === 'cash' ? $this->till : $this->bank)->id, 'accept_credit' => 1,
        ])->assertOk();
    }

    protected function expense(string $category, float $amount, string $day): void
    {
        $this->done($this->post(route('admin.account.expense.store'), ['category_id' => $this->cat[$category]->id, 'title' => $category, 'amount' => $amount, 'date' => $day, 'payment_account_id' => $this->till->id]));
    }

    protected function entry(string $day, string $words, string $debit, string $credit, float $amount, bool $post = true): JournalEntry
    {
        $this->done($this->post(route('admin.journal-entries.store'), ['entry_date' => $day, 'journal_type' => 'general', 'description' => $words, 'lines' => [
            ['account_id' => $this->a[$debit]->id, 'debit' => $amount], ['account_id' => $this->a[$credit]->id, 'credit' => $amount],
        ]]));
        $entry = JournalEntry::where('description', $words)->latest('id')->firstOrFail();

        if ($post) {
            $this->done($this->post(route('admin.journal-entries.post', $entry), ['reviewed' => 1]));
        }

        return $entry->fresh();
    }

    protected function closeMonthsUpTo(string $month): void
    {
        foreach (AccountingPeriod::where('fiscal_year_id', $this->year->id)->where('is_closed', false)->whereDate('start_date', '<=', $month.'-01')->orderBy('start_date')->get() as $period) {
            $this->done($this->post(route('admin.accounting-periods.close', $period), ['reviewed' => 1]));
        }
    }
}
