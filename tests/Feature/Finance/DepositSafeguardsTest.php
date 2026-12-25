<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\BudgetLine;
use App\Models\ChartOfAccount;
use App\Models\ClassSection;
use App\Models\DefaultAccountMapping;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\Accounting\LedgerHealth;
use App\Services\BookConfidence;
use App\Services\BudgetReconciliationService;
use App\Services\DaybookService;
use App\Services\PaymentAccountService;
use App\Services\PaymentRecorder;
use App\Services\TransactionAutoMapService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What keeps a deposit or withdrawal typed by hand from spoiling the other
 * books (review of 25 December 2026): money that has its own receipt, expense
 * or salary is linked and never typed again, a line a bank statement already
 * shows stays, and what is deleted leaves a record of what it was.
 *
 * The cash boxes and banks here are made through the screen, as a school
 * makes them, so each one is linked to the ledger at the time it is created.
 */
class DepositSafeguardsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    /** @var array<string, ChartOfAccount> */
    private array $a = [];

    private StudentEnrollment $enrollment;

    private FeeCategory $tuition;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 10:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();

        foreach ([
            ['104', 1, 'equity', 'credit', "Owner's Account"], ['162', 1, 'liability', 'credit', 'Loans from Banks'],
            ['411', 4, 'asset', 'debit', 'Pupils'], ['471', 4, 'liability', 'credit', 'Sundry'],
            ['521', 5, 'asset', 'debit', 'Bank'], ['571', 5, 'asset', 'debit', 'Cash'],
            ['631', 6, 'expense', 'debit', 'Bank Charges'], ['658', 6, 'expense', 'debit', 'Misc charges'],
            ['701', 7, 'revenue', 'credit', 'Tuition'], ['758', 7, 'revenue', 'credit', 'Miscellaneous Income'],
        ] as [$code, $class, $type, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => $type, 'account_category' => 'detail', 'normal_balance' => $normal, 'is_active' => true]);
        }

        $b = ['branch_id' => $this->branch->id];
        $session = AcademicSession::create($b + ['name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'active', 'is_current' => true]);
        $term = Term::create($b + ['term_number' => 1, 'name' => 'First Term', 'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true]);
        $form = Form::create($b + ['name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $section = ClassSection::create($b + ['form_id' => $form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
        $student = Student::create($b + ['student_id' => 'MAIN0001', 'first_name' => 'Bih', 'last_name' => 'Pupil', 'date_of_birth' => '2012-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2025-09-01']);
        $this->enrollment = StudentEnrollment::create($b + ['student_id' => $student->id, 'academic_session_id' => $session->id, 'term_id' => $term->id, 'class_section_id' => $section->id, 'residence_type' => 'day', 'enrollment_date' => '2025-09-01', 'status' => 'active']);
        $this->tuition = FeeCategory::create($b + ['name' => 'Tuition', 'code' => 'TUI', 'is_active' => true]);
        PaymentAccountType::firstOrCreate(['slug' => 'cash'], $b + ['title' => 'Cash', 'status' => true]);
        PaymentAccountType::firstOrCreate(['slug' => 'bank'], $b + ['title' => 'Bank', 'status' => true]);
    }

    /** Tuition received goes to the cash account 571 unless the receipt names a cash box. */
    private function mapTuition(): void
    {
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $this->tuition->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['701']->id, 'status' => 'active']);
    }

    /** A cash receipt that names no cash box or bank. */
    private function receipt(float $amount, string $date): Payment
    {
        StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $this->enrollment->id, 'fee_category_id' => $this->tuition->id,
            'original_amount' => 100000, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => 100000, 'paid_amount' => 0, 'balance' => 100000, 'status' => 'unpaid']);
        app(PaymentRecorder::class)->record(['student_enrollment_id' => $this->enrollment->id, 'amount' => $amount, 'payment_method' => 'cash', 'payment_date' => $date, 'payment_account_id' => null]);

        return Payment::latest('id')->first();
    }

    /** A cash box or bank made through the screen. */
    private function box(string $title, ?string $code, string $slug = 'cash', float $opening = 0): PaymentAccount
    {
        $this->post(route('admin.payment-account.store'), ['title' => $title, 'account_type_id' => PaymentAccountType::where('slug', $slug)->value('id'),
            'chart_of_account_id' => $code ? $this->a[$code]->id : null, 'opening_balance' => $opening, 'status' => 1])->assertSessionHasNoErrors()->assertSessionHas('success');

        return PaymentAccount::where('title', $title)->sole();
    }

    private function deposit(PaymentAccount $into, array $fields)
    {
        return $this->post(route('admin.payment-account.deposit', $into), $fields + ['transaction_date' => '2026-03-09', 'reviewed' => 1]);
    }

    private function withdraw(PaymentAccount $from, array $fields)
    {
        return $this->post(route('admin.payment-account.withdraw', $from), $fields + ['transaction_date' => '2026-03-09', 'reviewed' => 1]);
    }

    private function link(Payment $receipt, PaymentAccount $to)
    {
        return $this->post(route('admin.payment-account-report.link'), ['record_type' => 'fee_payment', 'record_id' => $receipt->id, 'payment_account_id' => $to->id]);
    }

    /** What Ledger Health says of the cash books against their ledger accounts. */
    private function gap(): array
    {
        return collect(app(LedgerHealth::class)->checks())->firstWhere('key', 'book_vs_ledger')['rows']->pluck('detail')->all();
    }

    /** The daybook of March 2026. */
    private function march(): array
    {
        return app(DaybookService::class)->book(Carbon::parse('2026-03-01'), Carbon::parse('2025-09-01'));
    }

    // ---- linked, never typed again -------------------------------------

    public function test_money_that_has_its_own_receipt_is_linked_and_not_typed_again(): void
    {
        // The receipt reached the ledger after the till was linked (Post to
        // Ledger): this is the gap Ledger Health shows.
        $receipt = $this->receipt(30000, '2026-03-02');
        $this->travelTo('2026-03-10 12:00:00');
        $till = $this->box('Till', '571');
        $this->mapTuition();
        $this->post(route('admin.account-mappings.post-unmapped'))->assertSessionHas('success');
        $this->assertSame(['Cash: cash book 0.00, ledger 30,000.00'], $this->gap());

        // Typed again, the daybook would count one receipt twice. It is refused,
        // and the person is told where the receipt waits.
        $this->deposit($till, ['reason' => 'book_only', 'amount' => 30000, 'description' => 'Ledger Health said so'])
            ->assertSessionHasErrors(['reason' => 'Nothing was saved. A receipt or an income already recorded is in the ledger on this account, but in no cash box or bank. Do not type it again: open Unlinked Transactions and use Link Account to put it in this book.']);
        $this->assertSame(0, PaymentAccountTransaction::count());
        $this->get(route('admin.payment-account-report.unlinked'))->assertOk()->assertSee('Fee Receipt');

        $this->link($receipt, $till)->assertSessionHas('success');
        $book = $this->march();
        $this->assertSame([[], 30000.0, 30000.0, 30000.0], [$this->gap(), (float) $book['total_in'], (float) $book['closing'], (float) $till->fresh()->current_balance]);
    }

    public function test_a_receipt_older_than_the_cash_box_is_linked_without_a_false_gap(): void
    {
        // Posted to 571 at once, before the school had made its till.
        $this->mapTuition();
        $receipt = $this->receipt(30000, '2026-03-02');
        $this->assertSame(1, JournalEntry::count());
        $this->travelTo('2026-03-10 12:00:00');
        $till = $this->box('Till', '571');
        $this->assertSame([], $this->gap());

        $this->deposit($till, ['reason' => 'book_only', 'amount' => 30000, 'description' => 'Receipts of 2 March did not name the till'])->assertSessionHasErrors('reason');

        $this->link($receipt, $till)->assertSessionHas('success');
        $this->assertSame([30000.0, 30000.0, 30000.0], [(float) $till->fresh()->current_balance, (float) $this->a['571']->postedBalance(), (float) $this->march()['total_in']]);
        $this->assertSame([], $this->gap(), 'the till and the ledger both hold 30,000');

        // What is typed on the book alone after the link is still found.
        app(PaymentAccountService::class)->credit($till, 5000, ['transaction_date' => '2026-03-10', 'title' => 'Typed on the book only']);
        $this->assertSame(['Cash: cash book 35,000.00, ledger 30,000.00'], $this->gap());
    }

    public function test_a_receipt_posted_after_a_till_was_opened_with_money_in_it_is_linked_too(): void
    {
        // Taken on 2 March, posted only once its account was chosen, after the till was made.
        $receipt = $this->receipt(30000, '2026-03-02');
        $this->travelTo('2026-03-10 12:00:00');
        $till = $this->box('Till', '571', 'cash', 5000);
        $this->mapTuition();
        $this->travelTo('2026-03-10 13:00:00');
        $this->post(route('admin.account-mappings.post-unmapped'))->assertSessionHas('success');
        $this->assertSame(['Cash: cash book 5,000.00, ledger 30,000.00'], $this->gap());
        $before = (float) $this->march()['total_in'];

        $this->deposit($till, ['reason' => 'book_only', 'amount' => 30000, 'description' => 'Receipt of 2 March'])->assertSessionHasErrors('reason');
        $this->assertSame([5000.0, $before], [(float) $till->fresh()->current_balance, (float) $this->march()['total_in']]);
    }

    /** An income or expense that is linked is posted again, so its entry is newer than the link. */
    public function test_an_older_income_or_expense_linked_to_the_till_leaves_no_false_gap(): void
    {
        $sales = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Sales', 'slug' => 'sales', 'status' => true]);
        $repairs = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Repairs', 'slug' => 'repairs', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $sales->id, 'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $repairs->id, 'debit_account_id' => $this->a['658']->id, 'credit_account_id' => $this->a['571']->id, 'status' => 'active']);
        $income = Income::create(['branch_id' => $this->branch->id, 'category_id' => $sales->id, 'title' => 'Old desks', 'amount' => 7000, 'date' => '2026-03-04', 'status' => true]);
        $expense = Expense::create(['branch_id' => $this->branch->id, 'category_id' => $repairs->id, 'title' => 'Roof', 'amount' => 12000, 'date' => '2026-03-05', 'status' => true, 'approval_status' => 'approved']);
        $this->assertSame(2, JournalEntry::count());

        $this->travelTo('2026-03-10 12:00:00');
        $till = $this->box('Till', '571');
        $this->travelTo('2026-03-10 13:00:00');
        $this->deposit($till, ['reason' => 'owner', 'amount' => 50000])->assertSessionHas('success');
        foreach ([['income', $income, 57000.0], ['expense', $expense, 45000.0]] as [$kind, $record, $holds]) {
            $this->post(route('admin.payment-account-report.link'), ['record_type' => $kind, 'record_id' => $record->id, 'payment_account_id' => $till->id])->assertSessionHas('success');
            $this->assertSame([$holds, []], [(float) $till->fresh()->current_balance, $this->gap()], $kind);
        }
        $this->assertSame(45000.0, (float) $this->a['571']->postedBalance());
    }

    public function test_only_a_record_that_still_has_to_be_linked_stands_in_the_way(): void
    {
        // An expense paid from the cash account, naming no cash box.
        $repairs = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Repairs', 'slug' => 'repairs', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $repairs->id,
            'debit_account_id' => $this->a['658']->id, 'credit_account_id' => $this->a['571']->id, 'status' => 'active']);
        Expense::create(['branch_id' => $this->branch->id, 'category_id' => $repairs->id, 'title' => 'Roof', 'amount' => 12000, 'date' => '2026-03-05', 'status' => true, 'approval_status' => 'approved']);
        $this->travelTo('2026-03-10 12:00:00');
        $till = $this->box('Till', '571');
        $this->deposit($till, ['reason' => 'owner', 'amount' => 50000])->assertSessionHas('success');

        $this->withdraw($till, ['reason' => 'book_only', 'amount' => 12000, 'description' => 'Roof of 5 March'])
            ->assertSessionHasErrors(['reason' => 'Nothing was saved. An expense, a salary or a staff loan already recorded is in the ledger on this account, but in no cash box or bank. Do not type it again: open Unlinked Transactions and use Link Account to take it out of this book.']);
        // Money that came in is another matter: no receipt is waiting.
        $this->deposit($till, ['reason' => 'book_only', 'amount' => 1000, 'description' => 'Entry made by hand on 571'])->assertSessionHas('success');

        // A box opened later with money in it was counted that day: what was
        // spent before is in that count already, and is never linked to it.
        $this->travelTo('2026-03-12 09:00:00');
        $safe = $this->box('Safe', '571', 'cash', 80000);
        $this->withdraw($safe, ['reason' => 'book_only', 'amount' => 500, 'description' => 'Entry made by hand on 571', 'transaction_date' => '2026-03-12'])->assertSessionHas('success');
    }

    public function test_an_entry_made_by_hand_is_corrected_on_the_book_and_the_daybook_has_it(): void
    {
        // It has no receipt, expense or salary: nothing else puts it in the daybook.
        $till = $this->box('Till', '571');
        $entry = JournalEntry::create(['branch_id' => $this->branch->id, 'entry_number' => 'JE-T1', 'entry_date' => '2026-03-02', 'description' => 'Sale of old benches',
            'total_debit' => 30000, 'total_credit' => 30000, 'is_posted' => true, 'fiscal_year_id' => FiscalYear::sole()->id]);
        $entry->lines()->create(['account_id' => $this->a['571']->id, 'debit' => 30000, 'credit' => 0]);
        $entry->lines()->create(['account_id' => $this->a['758']->id, 'debit' => 0, 'credit' => 30000]);
        $this->assertSame(0.0, (float) $this->march()['total_in']);

        $this->deposit($till, ['reason' => 'book_only', 'amount' => 30000, 'description' => 'JE-T1'])->assertSessionHas('success');
        $this->assertSame([30000.0, []], [(float) $this->march()['total_in'], $this->gap()]);

        // The form and Ledger Health both say what is linked instead.
        $this->get(route('admin.payment-account.deposit-form', $till))->assertOk()->assertSee('is not typed again: link it from Unlinked Transactions');
    }

    // ---- the budget check ----------------------------------------------

    public function test_bank_charges_and_a_surplus_typed_on_the_book_are_named_in_the_budget_check(): void
    {
        BudgetLine::create(['branch_id' => $this->branch->id, 'code' => 'E1', 'name' => 'Charges', 'section' => 'expenditure', 'status' => true]);
        BudgetLine::create(['branch_id' => $this->branch->id, 'code' => 'I1', 'name' => 'Income', 'section' => 'income', 'status' => true]);
        $bank = $this->box('School bank', '521', 'bank');
        $this->deposit($bank, ['reason' => 'bank_loan', 'amount' => 400000])->assertSessionHas('success');
        $this->withdraw($bank, ['reason' => 'bank_charges', 'amount' => 2500])->assertSessionHas('success');
        $this->deposit($bank, ['reason' => 'surplus', 'amount' => 700])->assertSessionHas('success');

        $check = app(BudgetReconciliationService::class)->reconcile('2026-01-01', '2026-12-31');
        $this->assertTrue($check['agrees']);
        $said = fn (string $section) => array_map(fn ($e) => [$e['cause'], (float) $e['amount'], $e['count']], $check['sections'][$section]['explained']);
        $this->assertSame([[['cash_book', -2500.0, 1]], [['cash_book', -700.0, 1]]], [$said('expenditure'), $said('income')]);
        $this->assertSame([0.0, 0.0], [(float) $check['sections']['expenditure']['unexplained'], (float) $check['sections']['income']['unexplained']]);
        $this->get(route('admin.financial-health.budget-reconciliation', ['from' => '2026-01-01', 'to' => '2026-12-31']))->assertOk()
            ->assertSee('Bank charges, shortages and surpluses recorded as a deposit or withdrawal: in the ledger only')
            ->assertDontSee('Part of the difference has no known cause')->assertDontSee('Other ledger postings');

        // The daybook no longer says every franc is on the sheet: the charge
        // and the surplus are not. The loan is neither income nor a cost.
        $analysis = app(DaybookService::class)->analysis(Carbon::parse('2025-09-01'), Carbon::parse('2026-07-31'));
        $this->assertSame([2, 3200.0], [$analysis['unanalysed']['count'], (float) $analysis['unanalysed']['amount']]);
        $confidence = collect(app(BookConfidence::class)->checks(Carbon::parse('2025-09-01'), Carbon::parse('2026-07-31'), null, $analysis['unanalysed'], null))->firstWhere('key', 'unanalysed');
        $this->assertFalse($confidence['ok']);
    }

    // ---- deleting a line -----------------------------------------------

    public function test_a_line_ticked_on_a_completed_bank_statement_is_not_deleted(): void
    {
        $this->travelTo('2026-05-15 10:00:00');
        $bank = $this->box('School bank', '521', 'bank');
        $this->deposit($bank, ['reason' => 'bank_loan', 'amount' => 400000])->assertSessionHas('success');
        $loan = PaymentAccountTransaction::sole();

        $this->post(route('admin.bank-reconciliations.store'), ['chart_of_account_id' => $this->a['521']->id, 'statement_date' => '2026-03-31', 'statement_closing_balance' => 400000])->assertSessionHasNoErrors();
        $statement = BankReconciliation::sole();
        $this->post(route('admin.bank-reconciliations.ticks', $statement), ['statement_closing_balance' => 400000, 'cleared' => $statement->items()->pluck('id')->all()])->assertSessionHasNoErrors();
        $this->post(route('admin.bank-reconciliations.complete', $statement), ['reviewed' => 1])->assertSessionHasNoErrors();
        $this->assertSame('completed', $statement->fresh()->status);

        $this->delete(route('admin.payment-account.transaction.destroy', $loan))
            ->assertSessionHas('error', 'This line was not deleted: the statement of 31/03/2026, already reconciled, shows this money. To correct it, record a new deposit or withdrawal dated today.');
        $this->assertSame([1, 400000.0, 400000.0, 1], [PaymentAccountTransaction::count(), (float) $bank->fresh()->current_balance, (float) $this->a['521']->postedBalance(), JournalEntry::count()]);

        // A line no statement has shown yet can still be taken back.
        $this->deposit($bank, ['reason' => 'surplus', 'amount' => 700, 'transaction_date' => '2026-05-14'])->assertSessionHas('success');
        $this->delete(route('admin.payment-account.transaction.destroy', PaymentAccountTransaction::latest('id')->first()))->assertSessionHas('success');
        $this->assertSame([1, 400000.0], [PaymentAccountTransaction::count(), (float) $this->a['521']->postedBalance()]);
    }

    public function test_deleting_a_line_keeps_what_it_was_and_says_when_the_ledger_changes_too(): void
    {
        $till = $this->box('Till', '571');
        $tin = $this->box('Tin', null);
        $this->deposit($till, ['reason' => 'owner', 'amount' => 50000, 'description' => 'Given by the owner for the roof'])->assertSessionHas('success');
        $this->deposit($tin, ['reason' => 'owner', 'amount' => 20000])->assertSessionHas('success');

        // The person is told before confirming, where there is an entry to reverse.
        $this->get(route('admin.payment-account.account-book', $till))->assertOk()->assertSee('The account balance moves back by this amount, and its entry in the ledger is reversed.');
        $this->get(route('admin.payment-account.account-book', $tin))->assertOk()->assertSee('The account balance moves back by this amount.')->assertDontSee('its entry in the ledger is reversed');

        $line = $till->transactions()->sole();
        $this->delete(route('admin.payment-account.transaction.destroy', $line))->assertSessionHas('success');

        $log = AuditLog::where('action', 'deleted')->where('model_type', PaymentAccountTransaction::class)->sole();
        $this->assertSame([$line->id, $this->admin->id, null], [(int) $log->model_id, (int) $log->user_id, $log->new_values]);
        $this->assertSame(['owner', 'Given by the owner for the roof', 50000.0, 'credit', $till->id, $this->a['104']->id],
            [$log->old_values['reason'], $log->old_values['description'], (float) $log->old_values['amount'], $log->old_values['transaction_type'], $log->old_values['payment_account_id'], $log->old_values['chart_of_account_id']]);
        $this->assertSame('2026-03-09', $log->old_values['transaction_date'], 'the day it was dated, not the instant in UTC');
    }

    // ---- the words -----------------------------------------------------

    public function test_a_long_title_and_a_long_box_name_still_fit_the_entry(): void
    {
        $bank = $this->box(str_repeat('B', 60), '521', 'bank');
        $this->deposit($bank, ['reason' => 'bank_loan', 'amount' => 400000, 'title' => str_repeat('t', 185)])->assertSessionHas('success');
        $this->withdraw($bank, ['reason' => 'bank_charges', 'amount' => 2500, 'title' => str_repeat('t', 185)])->assertSessionHas('success');

        $this->assertSame([2, 255], [JournalEntry::count(), JournalEntry::get()->max(fn ($e) => mb_strlen($e->description))]);
        $this->assertSame(255, JournalEntryLine::get()->max(fn ($l) => mb_strlen($l->description)));

        // Filed on another date because its month is closed: the words that
        // say so are kept whole, the budget check looks for them.
        AccountingPeriod::forDate('2026-01-15')->update(['is_closed' => true]);
        app(TransactionAutoMapService::class)->postBetween('income', 9001, $this->a['521']->id, $this->a['758']->id, ['amount' => 100, 'date' => '2026-01-15', 'description' => str_repeat('x', 300)]);
        $filed = JournalEntry::latest('id')->first()->description;
        $this->assertSame(255, mb_strlen($filed));
        $this->assertStringEndsWith(' (month closed: filed on 10/03/2026)', $filed);
    }

    public function test_the_reason_is_read_in_french_wherever_the_line_is_shown(): void
    {
        $till = $this->box('Till', '571');
        $this->withSession(['locale' => 'fr']);
        $this->deposit($till, ['reason' => 'owner', 'amount' => 50000])->assertSessionHas('success');
        $this->assertSame('Money put in by the owner', PaymentAccountTransaction::sole()->title, 'kept in English, said in French');

        $pages = [
            'account book' => $this->get(route('admin.payment-account.account-book', $till))->assertOk()->getContent(),
            'statement' => $this->get(route('admin.payment-account-report.statement', $till))->assertOk()->getContent(),
            'cash flow' => $this->get(route('admin.payment-account-report.cashflow'))->assertOk()->getContent(),
            'cash flow sheet' => $this->get(route('admin.payment-account-report.cashflow', ['export' => 'csv']))->assertOk()->streamedContent(),
            'review' => $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(route('admin.review.dry-run'), [
                'amount' => 50000, 'transaction_date' => '2026-03-09', 'reason' => 'owner',
                '_review_target' => route('admin.payment-account.deposit', $till), '_review_method' => 'POST'])->assertOk()->getContent(),
        ];
        foreach ($pages as $where => $html) {
            $this->assertStringNotContainsString('Money put in by the owner', html_entity_decode($html), $where);
            $this->assertStringContainsString('Argent apporté par le propriétaire', html_entity_decode($html), $where);
        }
        // And in the question asked before the line is deleted (carried as JSON).
        $this->assertStringContainsString(trim(json_encode('Argent apporté par le propriétaire'), '"'), $pages['account book']);

        // "Stock" is also the name of a file of French words: the title stays as typed.
        $this->deposit($till, ['reason' => 'other', 'title' => 'Stock', 'description' => 'Sold to the canteen', 'amount' => 100, 'ledger_account_id' => $this->a['758']->id])->assertSessionHas('success');
        foreach (['admin.payment-account.account-book', 'admin.payment-account-report.statement'] as $page) {
            $this->get(route($page, $till))->assertOk()->assertSee('Stock');
        }
        $this->get(route('admin.payment-account-report.cashflow'))->assertOk()->assertSee('Stock');
    }
}
