<?php

namespace Tests\Feature\Finance;

use App\Models\AcademicSession;
use App\Models\AccountingPeriod;
use App\Models\AdmissionApplication;
use App\Models\Applicant;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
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
use App\Models\PaymentAccountType;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\TransactionMapping;
use App\Models\User;
use App\Services\Accounting\FeeAccrual;
use App\Services\Accounting\FinancialHealth;
use App\Services\Accounting\FinancialStatements;
use App\Services\Accounting\LedgerHealth;
use App\Services\BudgetReconciliationService;
use App\Services\CashFlowStatementService;
use App\Services\FeeAdjustment;
use App\Services\PaymentRecorder;
use App\Services\StudentCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Fees on accrual (paxhitestbed parity, 2026-11-25): billing a fee posts
 * Dr 411 / Cr its income, receipts and credit used on it settle 411, and 411
 * is what pupils owe. Switched on and off only by php artisan fees:accrual.
 *
 * Each scenario checks the exact ledger movement, then that every statement
 * and Ledger Health check still holds (the assertBooksHold idea of
 * AccountantCycleTest).
 */
class FeeAccrualTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private array $a = [];
    private PaymentAccount $bank;
    private PaymentAccount $till;
    private FeeCategory $tuition;
    private FeeCategory $exam;
    private AcademicSession $year;
    private Term $term;
    private ClassSection $section;
    private Form $form;
    private int $pupils = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();

        foreach ([
            ['101', 1, 'credit', 'Capital'], ['121', 1, 'credit', 'Carried forward'], ['131', 1, 'credit', 'Result: profit'], ['139', 1, 'debit', 'Result: loss'],
            ['411', 4, 'debit', 'Pupils'], ['419', 4, 'credit', 'Student advances'],
            ['521', 5, 'debit', 'Bank'], ['571', 5, 'debit', 'Cash'],
            ['701', 7, 'credit', 'Tuition'], ['706', 7, 'credit', 'Exam fees'],
        ] as [$code, $class, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => ['1' => 'equity', '4' => $normal === 'debit' ? 'asset' : 'liability', '5' => 'asset', '7' => 'revenue'][(string) $class],
                'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Bank', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        $this->till = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Till', 'account_type_id' => $type->id, 'chart_of_account_id' => $this->a['571']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);

        // The budget sheet counts fee receipts on one income line.
        $line = BudgetLine::create(['branch_id' => $this->branch->id, 'code' => 'I1', 'name' => 'Fees', 'section' => BudgetLine::SECTION_INCOME, 'is_header' => false, 'status' => true, 'sort_order' => 1]);
        Budget::create(['branch_id' => $this->branch->id, 'title' => 'I&E 2026', 'type' => 'annual', 'is_institutional' => true, 'fiscal_year' => '2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'total_amount' => 0, 'opening_balance' => 0, 'status' => 'active', 'created_by' => $this->admin->id]);

        $this->tuition = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Tuition', 'code' => 'TUI', 'is_tuition' => true, 'is_active' => true, 'is_mandatory' => true]);
        $this->exam = FeeCategory::create(['branch_id' => $this->branch->id, 'name' => 'Exam fee', 'code' => 'EXM', 'is_tuition' => false, 'is_active' => true, 'is_mandatory' => true]);
        foreach ([[$this->tuition, '701'], [$this->exam, '706']] as [$category, $code]) {
            DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'fee_payment', 'category_id' => $category->id,
                'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a[$code]->id, 'budget_line_id' => $line->id, 'status' => 'active']);
        }
        foreach ([['student_credit', '571', '419'], ['credit_applied', '419', '701'], ['arrears_collected', '571', '411']] as [$mappingType, $debit, $credit]) {
            DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => $mappingType, 'category_id' => null,
                'debit_account_id' => $this->a[$debit]->id, 'credit_account_id' => $this->a[$credit]->id, 'status' => 'active']);
        }

        $this->year = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->term = Term::create(['branch_id' => $this->branch->id, 'term_number' => 1, 'name' => 'First Term', 'start_date' => '2026-09-07', 'end_date' => '2026-12-18', 'is_current' => true]);
        $this->form = Form::create(['branch_id' => $this->branch->id, 'name' => 'Form 1', 'short_name' => 'F1', 'level' => 'first_cycle', 'school_level' => 'secondary', 'has_streams' => false, 'display_order' => 1, 'is_active' => true]);
        $this->section = ClassSection::create(['branch_id' => $this->branch->id, 'form_id' => $this->form->id, 'section' => 'A', 'name' => 'Form 1A', 'max_students' => 40, 'is_active' => true]);
    }

    // ── Setting up the school's facts ──────────────────────────────

    private function today(): void
    {
        $this->travelTo(Carbon::parse('2026-11-25 10:00'));
    }

    private function pupil(?AcademicSession $year = null, string $status = 'active'): StudentEnrollment
    {
        $n = ++$this->pupils;
        $guardian = Guardian::create(['branch_id' => $this->branch->id, 'guardian_name' => "Parent $n", 'guardian_phone' => '67700000'.$n, 'emergency_contact_name' => "Parent $n", 'emergency_contact_phone' => '67700000'.$n]);
        $student = Student::create(['branch_id' => $this->branch->id, 'student_id' => sprintf('TS26%04d', $n), 'first_name' => "Pupil$n", 'last_name' => 'NGWA', 'date_of_birth' => '2014-05-15', 'gender' => 'female', 'guardian_id' => $guardian->id, 'status' => 'active', 'admission_date' => '2025-09-07']);

        return $this->enrol($student, $year ?? $this->year, $status);
    }

    private function enrol(Student $student, AcademicSession $year, string $status = 'active'): StudentEnrollment
    {
        return StudentEnrollment::create(['branch_id' => $this->branch->id, 'student_id' => $student->id, 'academic_session_id' => $year->id, 'term_id' => $this->term->id,
            'class_section_id' => $this->section->id, 'residence_type' => 'day', 'enrollment_date' => $year->start_date, 'status' => $status]);
    }

    /** The accountant's opening entry: last year's unpaid fees onto 411 (Dr 411 / Cr 121). */
    private function openingArrears(float $amount): void
    {
        $entry = JournalEntry::create(['entry_number' => JournalEntry::generateEntryNumber('2026-01-02'), 'entry_date' => '2026-01-02',
            'fiscal_year_id' => FiscalYear::forDate('2026-01-02')?->id, 'accounting_period_id' => AccountingPeriod::forDate('2026-01-02')?->id,
            'journal_type' => 'opening', 'description' => 'Opening balances', 'is_system_generated' => false, 'created_by' => $this->admin->id]);
        $entry->lines()->create(['account_id' => $this->a['411']->id, 'line_number' => 1, 'debit' => $amount, 'credit' => 0, 'description' => 'Pupils owing at the switch']);
        $entry->lines()->create(['account_id' => $this->a['121']->id, 'line_number' => 2, 'debit' => 0, 'credit' => $amount, 'description' => 'Carried forward']);
        $entry->recalcTotals();
        $this->assertTrue($entry->post($this->admin->id));
    }

    /** A fee assigned on $on (its created_at is the assignment date). */
    private function fee(StudentEnrollment $enrollment, FeeCategory $category, float $amount, string $on = '2026-09-10'): StudentFee
    {
        $this->travelTo(Carbon::parse($on.' 09:00'));
        $fee = StudentFee::create(['branch_id' => $this->branch->id, 'student_enrollment_id' => $enrollment->id, 'fee_category_id' => $category->id,
            'original_amount' => $amount, 'discount_amount' => 0, 'waiver_amount' => 0, 'net_amount' => $amount, 'paid_amount' => 0, 'balance' => $amount, 'status' => 'unpaid']);
        $this->today();

        return $fee;
    }

    private function pay(StudentFee $fee, float $amount, string $date, string $method = 'cash', ?PaymentAccount $into = null): Payment
    {
        $cash = ! in_array($method, Payment::NON_CASH_METHODS, true);

        return app(PaymentRecorder::class)->record([
            'student_enrollment_id' => $fee->student_enrollment_id, 'target_fee_id' => $fee->id, 'amount' => $amount,
            'payment_method' => $method, 'payment_date' => $date, 'payment_account_id' => $cash ? ($into ?? $this->till)->id : null,
        ]);
    }

    private function useCredit(StudentFee $fee): Payment
    {
        return app(StudentCreditService::class)->apply(StudentEnrollment::findOrFail($fee->student_enrollment_id), $fee->id);
    }

    private function accrual(string $option): string
    {
        $code = Artisan::call('fees:accrual', $option === '--status' ? ['--status' => true] : [$option => true, '--force' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $code, "fees:accrual $option failed:\n$output");

        return $output;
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
            ->pluck('net', 'code')->map(fn ($v) => round((float) $v, 2))
            ->filter(fn ($v) => abs($v) > 0.005)->sortKeys()->all();
    }

    /** What $do moved in the ledger, account code => change in (debit - credit). */
    private function moves(callable $do): array
    {
        $before = $this->ledger();
        $do();
        $after = $this->ledger();
        $moved = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $code) {
            $delta = round(($after[$code] ?? 0) - ($before[$code] ?? 0), 2);
            if (abs($delta) > 0.005) {
                $moved[(string) $code] = $delta;
            }
        }
        ksort($moved);

        return $moved;
    }

    private function assertMoves(array $want, callable $do, string $step): void
    {
        $want = array_map(fn ($v) => round((float) $v, 2), $want);
        ksort($want);
        $this->assertEquals($want, $this->moves($do), "$step: the ledger moved exactly as expected");
    }

    /** What pupils still owe: the fees' own balances. */
    private function owed(): float
    {
        return round((float) StudentFee::sum('balance'), 2);
    }

    /** Every statement and check agrees with the raw ledger. */
    private function assertBooksHold(string $step): void
    {
        $statements = app(FinancialStatements::class);
        $raw = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->selectRaw('COALESCE(SUM(l.debit), 0) as d, COALESCE(SUM(l.credit), 0) as c')->first();
        $this->assertEqualsWithDelta((float) $raw->d, (float) $raw->c, 0.01, "$step: the ledger balances");

        foreach (JournalEntry::with('lines')->get() as $entry) {
            $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.001, "$step: {$entry->entry_number} balances");
            $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->total_debit, 0.001, "$step: {$entry->entry_number} header");
        }

        $tb = $statements->trialBalance(null, '2026-12-31');
        $this->assertEqualsWithDelta($tb['totals']['closing_debit'], $tb['totals']['closing_credit'], 0.01, "$step: trial balance");
        $sheet = $statements->balanceSheet('2026-12-31');
        $this->assertTrue($sheet['balanced'], "$step: balance sheet balances");
        $is = $statements->incomeStatement('2026-01-01', '2026-12-31');
        $this->assertEqualsWithDelta($is['netResult'], $sheet['currentResult'], 0.01, "$step: income statement = result on the balance sheet");
        $cash = app(CashFlowStatementService::class)->statement('2026-01-01', '2026-12-31');
        $this->assertTrue($cash['balanced'], "$step: cash flow explains the change in cash");

        $checks = collect(app(LedgerHealth::class)->checks())->keyBy('key');
        foreach ($checks as $key => $check) {
            $this->assertSame(0, $check['count'], "$step: ledger health '$key': ".json_encode($check['rows']));
        }
        $this->assertSame(FeeAccrual::enabled(), $checks->has('receivable_tieout'), "$step: the 411 tie-out is checked exactly when accrual is on");

        $ledger = $this->ledger();
        $this->assertEqualsWithDelta((float) $this->bank->fresh()->current_balance, $ledger['521'] ?? 0, 0.01, "$step: bank book = 521");
        $this->assertEqualsWithDelta((float) $this->till->fresh()->current_balance, $ledger['571'] ?? 0, 0.01, "$step: till book = 571");

        $budget = app(BudgetReconciliationService::class)->reconcile('2026-01-01', '2026-12-31');
        foreach ($budget['sections'] as $section => $s) {
            $this->assertEqualsWithDelta(0, $s['unexplained'], 0.01, "$step: budget sheet against the ledger, $section: nothing unexplained ".json_encode($s['breakdown']));
        }
    }

    // ── With accrual off, nothing changes ──────────────────────────

    public function test_with_accrual_off_fees_post_on_receipt_as_before(): void
    {
        $this->assertFalse(FeeAccrual::enabled(), 'accrual ships switched off');
        $pupil = $this->pupil();

        $this->assertMoves([], fn () => $this->fee($pupil, $this->tuition, 200000), 'a fee assigned posts nothing');
        $first = StudentFee::firstOrFail();

        $this->assertMoves(['571' => 250000, '701' => -200000, '419' => -50000],
            fn () => $this->pay($first, 250000, '2026-10-05'), 'a receipt is income, the excess is held on 419');

        $second = $this->fee($pupil, $this->exam, 100000, '2026-10-01');
        $this->assertMoves(['419' => 50000, '701' => -50000], fn () => $this->useCredit($second), 'credit used is income');

        $this->assertSame(0, DB::table('fee_billing_postings')->count());
        $this->assertSame(0, JournalEntry::where('reference_type', FeeAccrual::REFERENCE_TYPE)->count());
        $this->assertBooksHold('accrual off');
    }

    // ── With accrual on ────────────────────────────────────────────

    public function test_billing_receipts_overpayment_and_credit_with_accrual_on(): void
    {
        $this->accrual('--enable');
        $this->assertTrue(FeeAccrual::enabled());
        $pupil = $this->pupil();

        $this->assertMoves(['411' => 200000, '701' => -200000], fn () => $this->fee($pupil, $this->tuition, 200000), 'billing: Dr 411 / Cr tuition');
        $first = StudentFee::firstOrFail();
        $billing = JournalEntry::where('reference_type', FeeAccrual::REFERENCE_TYPE)->firstOrFail();
        $this->assertSame('2026-09-10', $billing->entry_date->toDateString(), 'dated on the day the fee was assigned');
        $this->assertSame($first->id, (int) $billing->reference_id);
        $this->assertBooksHold('fee billed');

        $this->assertMoves(['571' => 250000, '411' => -200000, '419' => -50000],
            fn () => $this->pay($first, 250000, '2026-10-05'), 'the receipt settles 411; the excess is held on 419');
        $this->assertBooksHold('fee over-paid');

        $this->assertMoves(['411' => 100000, '706' => -100000], fn () => $this->fee($pupil, $this->exam, 100000, '2026-10-01'), 'the exam fee is billed to its own income');
        $second = StudentFee::where('fee_category_id', $this->exam->id)->firstOrFail();

        $this->assertMoves(['419' => 50000, '411' => -50000], fn () => $this->useCredit($second), 'credit used: Dr 419 / Cr 411');
        $this->assertEquals(50000, (float) $second->fresh()->balance);

        $this->assertEqualsWithDelta($this->owed(), $this->ledger()['411'], 0.01, '411 is what pupils owe');
        $tie = app(FeeAccrual::class)->tieOut();
        $this->assertTrue($tie['agrees']);
        $this->assertEqualsWithDelta(0, $tie['difference'], 0.001);
        $this->assertEqualsWithDelta(300000, app(FinancialHealth::class)->figures('2026-01-01', '2026-12-31')['income'], 0.01,
            'income is what was billed, counted once: not billed plus collected');
        $this->assertBooksHold('credit used');
    }

    public function test_discount_waiver_fine_and_amount_changes_rebill_and_nothing_is_deleted(): void
    {
        $this->accrual('--enable');
        $fee = $this->fee($this->pupil(), $this->tuition, 200000);
        $this->pay($fee, 50000, '2026-10-05');
        $fee->refresh();

        $change = function (array $fields) use ($fee) {
            $fee->refresh()->fill($fields)->recalculate()->save();
        };
        $this->assertMoves(['411' => -20000, '701' => 20000], fn () => $change(['discount_amount' => 20000]), 'a discount lowers the billing');
        $this->assertMoves(['411' => -30000, '701' => 30000], fn () => $change(['waiver_amount' => 30000]), 'a waiver lowers it');
        $this->assertMoves(['411' => 5000, '701' => -5000], fn () => $change(['fine_amount' => 5000]), 'a fine raises it');
        $this->assertMoves(['411' => 10000, '701' => -10000],
            fn () => app(FeeAdjustment::class)->correctAmount($fee->fresh(), 210000, 'Price list corrected'), 'a corrected amount rebills');

        $this->assertEquals(165000, (float) $fee->fresh()->net_amount);
        $this->assertSame(1, DB::table('fee_billing_postings')->where('status', 'active')->count());
        $this->assertEquals(165000, (float) DB::table('fee_billing_postings')->where('status', 'active')->value('amount'));
        $this->assertSame(4, DB::table('fee_billing_postings')->where('status', 'reversed')->count(), 'each old billing is kept, marked reversed');
        $this->assertSame(9, JournalEntry::where('reference_type', FeeAccrual::REFERENCE_TYPE)->count(), 'five billings and four reversals, none deleted');
        $this->assertSame(4, JournalEntry::where('reference_type', FeeAccrual::REFERENCE_TYPE)->where('is_reversed', true)->count());
        $this->assertEquals(['411' => 115000, '571' => 50000, '701' => -165000], $this->ledger());
        $this->assertTrue(app(FeeAccrual::class)->tieOut()['agrees']);
        $this->assertBooksHold('rebilled');
    }

    public function test_removing_or_waiving_a_fee_reverses_its_billing(): void
    {
        $this->accrual('--enable');
        $pupil = $this->pupil();
        $exam = $this->fee($pupil, $this->exam, 100000);
        $tuition = $this->fee($pupil, $this->tuition, 200000);

        $this->assertMoves(['411' => -100000, '706' => 100000],
            fn () => app(FeeAdjustment::class)->remove($exam, 'Billed in error'), 'removing a fee reverses its billing');
        $this->assertSame('reversed', DB::table('fee_billing_postings')->where('student_fee_id', $exam->id)->value('status'));

        $this->assertMoves(['411' => -200000, '701' => 200000],
            fn () => $tuition->refresh()->fill(['waiver_amount' => 200000])->recalculate()->save(), 'waiving it in full reverses it');
        $this->assertSame('waived', $tuition->fresh()->status);

        $this->assertSame([], $this->ledger());
        $this->assertSame(0, DB::table('fee_billing_postings')->where('status', 'active')->count());
        $this->assertSame(4, JournalEntry::where('reference_type', FeeAccrual::REFERENCE_TYPE)->count());
        $this->assertBooksHold('removed and waived');
    }

    public function test_recorded_year_arrears_and_prior_system_money_are_not_billed_twice(): void
    {
        // Last year, from the paper books: 80,000 still owed at the switch,
        // carried onto 411 by the opening entry the accountant typed.
        $past = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'past', 'is_current' => false, 'is_recorded' => true]);
        $lastYear = $this->pupil($past, 'promoted');
        $pupil = $this->enrol(Student::findOrFail($lastYear->student_id), $this->year);
        $this->openingArrears(80000);

        $this->accrual('--enable');

        $arrears = $this->fee($lastYear, $this->tuition, 80000);
        $this->assertSame(0, DB::table('fee_billing_postings')->where('student_fee_id', $arrears->id)->count(), 'a recorded year is never billed');

        $fee = $this->fee($pupil, $this->tuition, 200000);
        $this->assertMoves(['411' => -60000, '701' => 60000], fn () => $this->pay($fee, 60000, '2026-09-05', 'prior_system'),
            'paid in the old system: taken off the billing, no cash, no second income');
        $this->assertEquals(140000, (float) DB::table('fee_billing_postings')->where('student_fee_id', $fee->id)->where('status', 'active')->value('amount'));

        $this->assertMoves(['571' => 40000, '411' => -40000], fn () => $this->pay($fee, 40000, '2026-10-05'), 'a receipt settles 411');
        $this->assertMoves(['571' => 30000, '411' => -30000], fn () => $this->pay($arrears, 30000, '2026-10-06'), 'arrears collected settle the opening 411');

        // A fee paid in full in the old system leaves nothing billed.
        $exam = $this->fee($pupil, $this->exam, 100000);
        $this->assertMoves(['411' => -100000, '706' => 100000], fn () => $this->pay($exam, 100000, '2026-09-06', 'prior_system'), 'fully paid before the switch');
        $this->assertSame(0, DB::table('fee_billing_postings')->where('student_fee_id', $exam->id)->where('status', 'active')->count());

        $ledger = $this->ledger();
        $this->assertEqualsWithDelta(150000, $ledger['411'], 0.01, '50,000 of arrears and 100,000 this year');
        $this->assertEqualsWithDelta($this->owed(), $ledger['411'], 0.01, '411 = what the fee records say is owed');
        $this->assertEqualsWithDelta(-140000, $ledger['701'], 0.01, 'income only for what this system billed');
        $this->assertArrayNotHasKey('706', $ledger);

        $tie = app(FeeAccrual::class)->tieOut();
        $this->assertTrue($tie['agrees']);
        $this->assertEqualsWithDelta(100000, $tie['expected'], 0.01);
        $this->assertTrue($tie['arrears']['agrees'], 'the rest of 411 is the arrears still owed: '.json_encode($tie['arrears']));
        $this->assertEqualsWithDelta(50000, $tie['arrears']['expected'], 0.01);
        $this->assertBooksHold('recorded year and prior system');
    }

    /**
     * Two gaps found while building accrual, true with accrual off as well:
     * credit used on a recorded year's fee settles that year's arrears on 411
     * (it is not this year's income), and a bounced arrears receipt takes its
     * money back out of the books.
     */
    public function test_recorded_year_arrears_take_credit_on_411_and_a_bounced_receipt_comes_out(): void
    {
        $past = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'past', 'is_current' => false, 'is_recorded' => true]);
        $lastYear = $this->pupil($past, 'promoted');
        $this->openingArrears(110000);
        $tuition = $this->fee($lastYear, $this->tuition, 80000);

        $this->assertMoves(['571' => 100000, '411' => -80000, '419' => -20000],
            fn () => $this->pay($tuition, 100000, '2026-10-05'), 'arrears paid with 20,000 over: held for the pupil');

        // The rest of last year's paper balance, entered afterwards.
        $exam = $this->fee($lastYear, $this->exam, 30000);

        $this->assertMoves(['419' => 20000, '411' => -20000],
            fn () => $this->useCredit($exam), 'credit used on a recorded year\'s fee settles its arrears, not this year\'s income');

        $receipt = $this->pay($exam, 10000, '2026-10-20');
        $this->assertMoves(['571' => -10000, '411' => 10000],
            fn () => app(\App\Services\PaymentReversalService::class)->reverse($receipt->fresh(), 'Cheque bounced'),
            'a bounced arrears receipt comes back out of cash and the arrears are owed again');

        $this->assertEqualsWithDelta(10000, $this->ledger()['411'], 0.01, 'what is still owed from last year');
        $this->assertBooksHold('recorded-year credit and bounced receipt');
    }

    public function test_an_applicants_fees_are_not_billed(): void
    {
        $this->accrual('--enable');
        $applicant = Applicant::create(['branch_id' => $this->branch->id, 'first_name' => 'Ama', 'last_name' => 'Fon', 'email' => 'ama@example.test', 'password' => 'password']);
        AdmissionApplication::create(['branch_id' => $this->branch->id, 'applicant_id' => $applicant->id, 'application_number' => 'APP-2026-00001',
            'academic_session_id' => $this->year->id, 'form_id' => $this->form->id, 'first_name' => 'Ama', 'last_name' => 'Fon', 'date_of_birth' => '2014-01-01',
            'gender' => 'female', 'emergency_contact_name' => 'Parent', 'emergency_contact_phone' => '677000099', 'status' => 'pending']);

        $this->assertSame(0, StudentFee::count(), 'an application carries no fee in this app');
        $this->assertSame(0, app(FeeAccrual::class)->syncAll()['posted']);
        $this->assertSame([], $this->ledger(), 'nothing is owed until the pupil is admitted and enrolled');

        // Once admitted and enrolled, the fee is the pupil's and is billed.
        $fee = $this->fee($this->pupil(), $this->tuition, 200000);
        $this->assertTrue(FeeAccrual::isBillable($fee));
        $this->assertEqualsWithDelta(200000, $this->ledger()['411'], 0.01);
        $this->assertBooksHold('application');
    }

    // ── The command: switching existing books over, and back ───────

    public function test_enabling_on_existing_books_reposts_receipts_ties_out_and_disabling_restores(): void
    {
        // A term of fees taken on cash basis.
        $past = AcademicSession::create(['branch_id' => $this->branch->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'past', 'is_current' => false, 'is_recorded' => true]);
        $lastYear = $this->pupil($past, 'promoted');
        $one = $this->enrol(Student::findOrFail($lastYear->student_id), $this->year);
        $this->openingArrears(80000);

        $oneTuition = $this->fee($one, $this->tuition, 200000);
        $this->pay($oneTuition, 250000, '2026-10-05');
        $oneExam = $this->fee($one, $this->exam, 100000, '2026-10-01');
        $this->useCredit($oneExam);
        // Last year's arrears, imported after the over-payment (which would
        // otherwise have gone to them, oldest year first).
        $arrears = $this->fee($lastYear, $this->tuition, 80000);
        $this->pay($arrears, 30000, '2026-10-06');

        $two = $this->pupil();
        $twoTuition = $this->fee($two, $this->tuition, 200000);
        $this->pay($twoTuition, 20000, '2026-09-05', 'prior_system');
        $this->pay($twoTuition, 30000, '2026-10-20', 'bank_transfer', $this->bank);

        $this->assertBooksHold('cash basis');
        $cashBasis = $this->ledger();
        $entries = JournalEntry::count();
        $this->assertEquals(['121' => -80000, '411' => 50000, '521' => 30000, '571' => 280000, '701' => -280000], $cashBasis, 'the overpayment held on 419 was all used');

        // --status changes nothing.
        $status = $this->accrual('--status');
        $this->assertStringContainsString('Dry run', $status);
        $this->assertFalse(FeeAccrual::enabled());
        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame(0, DB::table('fee_billing_postings')->count());
        $this->assertEquals($cashBasis, $this->ledger());

        // --enable: bill, repost, tie out.
        $out = $this->accrual('--enable');
        $this->assertStringContainsString('AGREE', $out);
        $this->assertTrue(FeeAccrual::enabled());
        $accrued = $this->ledger();
        $moved = [];
        foreach (array_unique(array_merge(array_keys($cashBasis), array_keys($accrued))) as $code) {
            if (abs(($accrued[$code] ?? 0) - ($cashBasis[$code] ?? 0)) > 0.005) {
                $moved[$code] = round(($accrued[$code] ?? 0) - ($cashBasis[$code] ?? 0), 2);
            }
        }
        ksort($moved);
        // Billed 200,000 + 100,000 + 180,000; collected on them 200,000 cash +
        // 50,000 credit + 30,000 bank. Income rises by exactly what is owed.
        $this->assertEquals(['411' => 200000, '701' => -100000, '706' => -100000], $moved, 'only 411 and income move; no cash book moves');
        $this->assertEqualsWithDelta($this->owed(), $accrued['411'], 0.01, '411 = everything pupils owe, arrears included');
        $this->assertEquals(480000, (float) DB::table('fee_billing_postings')->where('status', 'active')->sum('amount'));
        $this->assertSame(0, TransactionMapping::whereIn('transaction_type', FeeAccrual::SETTLING_TYPES)->where('status', 'active')
            ->where('credit_account_id', '!=', $this->a['411']->id)->count(), 'every receipt and credit used on a billed fee now settles 411');
        $this->assertSame(3, TransactionMapping::whereIn('transaction_type', FeeAccrual::SETTLING_TYPES)->where('status', 'active')->count());
        $this->assertSame('arrears_collected', TransactionMapping::where('credit_account_id', $this->a['411']->id)->where('transaction_type', 'arrears_collected')->value('transaction_type'));

        $tie = app(FeeAccrual::class)->tieOut();
        $this->assertTrue($tie['agrees'], json_encode($tie));
        $this->assertEqualsWithDelta(0, $tie['difference'], 0.001);
        $this->assertEqualsWithDelta(200000, $tie['expected'], 0.01);
        $this->assertTrue($tie['arrears']['agrees']);

        $health = collect(app(LedgerHealth::class)->checks())->firstWhere('key', 'receivable_tieout');
        $this->assertNotNull($health);
        $this->assertSame('warn', $health['severity']);
        $this->assertSame(0, $health['count']);

        $budget = app(BudgetReconciliationService::class)->reconcile('2026-01-01', '2026-12-31')['sections'][BudgetLine::SECTION_INCOME];
        $this->assertEqualsWithDelta(0, $budget['unexplained'], 0.01);
        $billedCause = collect($budget['explained'])->firstWhere('cause', 'fees_billed');
        $this->assertNotNull($billedCause, 'the budget reconciliation names the fees billed not yet collected');
        $this->assertEqualsWithDelta(230000 - 480000, $billedCause['amount'], 0.01, 'cash collected on billed fees less what was billed');
        $this->assertEqualsWithDelta(480000, app(FinancialHealth::class)->figures('2026-01-01', '2026-12-31')['income'], 0.01, 'income counted once');
        $this->assertBooksHold('accrual enabled');

        // Running it again changes nothing.
        $entriesOn = JournalEntry::count();
        $again = $this->accrual('--enable');
        $this->assertStringContainsString('0 billed, 0 re-billed, 0 reversed', $again);
        $this->assertSame($entriesOn, JournalEntry::count(), 'idempotent');
        $this->assertEquals($accrued, $this->ledger());

        // A receipt taken now settles 411 straight away.
        $this->assertMoves(['571' => 70000, '411' => -70000], fn () => $this->pay($twoTuition->fresh(), 70000, '2026-11-25'), 'a new receipt settles 411');
        $this->assertBooksHold('receipt after enabling');
        $afterReceipt = $this->ledger();

        // --disable puts everything back: the ledger is the cash basis again.
        $this->accrual('--disable');
        $this->assertFalse(FeeAccrual::enabled());
        $restored = $this->ledger();
        $expected = $cashBasis;
        $expected['571'] += 70000;
        $expected['701'] -= 70000;
        $this->assertEquals($expected, $restored, 'disabling restores the cash-basis ledger');
        $this->assertEqualsWithDelta(($afterReceipt['571'] ?? 0), $restored['571'], 0.01, 'no cash book moves');
        $this->assertSame(0, DB::table('fee_billing_postings')->where('status', 'active')->count());
        $this->assertSame(0, TransactionMapping::whereIn('transaction_type', FeeAccrual::SETTLING_TYPES)->where('status', 'active')
            ->where('credit_account_id', $this->a['411']->id)->count());
        $this->assertBooksHold('accrual disabled');

        $entriesOff = JournalEntry::count();
        $this->accrual('--disable');
        $this->assertSame($entriesOff, JournalEntry::count(), 'disabling twice changes nothing');
    }

    public function test_a_billing_into_a_closed_month_files_today(): void
    {
        $september = $this->fee($this->pupil(), $this->tuition, 200000, '2026-09-10');
        $october = $this->fee($this->pupil(), $this->exam, 100000, '2026-10-10');
        AccountingPeriod::whereDate('start_date', '<=', '2026-09-01')->update(['is_closed' => true]);

        $this->accrual('--enable');
        $billing = fn (StudentFee $fee) => JournalEntry::where('reference_type', FeeAccrual::REFERENCE_TYPE)->where('reference_id', $fee->id)->whereNull('reversed_entry_id')->latest('id')->firstOrFail();
        $this->assertSame('2026-11-25', $billing($september)->entry_date->toDateString(), 'September is closed: filed on the day it is recorded');
        $this->assertStringContainsString('month closed: filed on', $billing($september)->description);
        $this->assertSame('2026-10-10', $billing($october)->entry_date->toDateString(), 'October is open: dated on the assignment');
        $this->assertEqualsWithDelta(0, $this->ledger('2026-09-30')['411'] ?? 0, 0.01, 'closed September is unchanged');

        // October closes; a discount then rebills: the reversal and the new billing both file today.
        AccountingPeriod::whereDate('start_date', '2026-10-01')->update(['is_closed' => true]);
        $october->refresh()->fill(['discount_amount' => 10000])->recalculate()->save();
        $reversal = JournalEntry::where('reference_type', FeeAccrual::REFERENCE_TYPE)->where('reference_id', $october->id)->whereNotNull('reversed_entry_id')->firstOrFail();
        $this->assertSame('2026-11-25', $reversal->entry_date->toDateString());
        $this->assertSame('2026-11-25', $billing($october)->entry_date->toDateString());
        $this->assertEqualsWithDelta(100000, $this->ledger('2026-10-31')['411'], 0.01, 'closed October still shows what it showed');
        $this->assertEqualsWithDelta(290000, $this->ledger()['411'], 0.01);
        $this->assertBooksHold('closed months');
    }
}
