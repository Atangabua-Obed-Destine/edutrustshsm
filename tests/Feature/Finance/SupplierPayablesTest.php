<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetAllocation;
use App\Models\BudgetLine;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Accounting\SupplierPayables;
use App\Services\BudgetActualsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Supplier bills and payables (paxhitestbed parity, 2026-11-24). Ledger
 * figures are read with raw SQL, never back from the code under test.
 */
class SupplierPayablesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private FiscalYear $year;
    private array $a = [];
    private ExpenseCategory $supplies;
    private ExpenseCategory $repairs;
    private BudgetLine $suppliesLine;
    private PaymentAccount $bank;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 10:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
        ]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year = FiscalYear::create([
            'branch_id' => $this->branch->id, 'name' => 'FY2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true, 'is_closed' => false,
        ]);
        $this->year->generatePeriods();

        foreach ([
            ['121', 1, 'credit', 'Retained Earnings', 'equity'],
            ['401', 4, 'credit', 'Accounts Payable', 'liability'],
            ['521', 5, 'debit', 'Bank', 'asset'],
            ['571', 5, 'debit', 'Cash', 'asset'],
            ['6047', 6, 'debit', 'Office Supplies', 'expense'],
            ['624', 6, 'debit', 'Maintenance and Repairs', 'expense'],
        ] as [$code, $class, $normal, $name, $type]) {
            $this->a[$code] = ChartOfAccount::create([
                'branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => $type, 'normal_balance' => $normal,
                'account_category' => 'detail', 'is_active' => true,
            ]);
        }

        $this->suppliesLine = BudgetLine::create([
            'branch_id' => $this->branch->id, 'code' => 'E10', 'name' => 'Office supplies',
            'section' => BudgetLine::SECTION_EXPENDITURE, 'is_header' => false, 'status' => true,
        ]);

        $this->supplies = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Supplies', 'slug' => 'supplies', 'status' => true]);
        $this->repairs = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Repairs', 'slug' => 'repairs', 'status' => true]);

        DefaultAccountMapping::create([
            'branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $this->supplies->id,
            'budget_line_id' => $this->suppliesLine->id, 'debit_account_id' => $this->a['6047']->id,
            'credit_account_id' => $this->a['521']->id, 'status' => 'active',
        ]);
        // Repairs is deliberately left unmapped.

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create([
            'branch_id' => $this->branch->id, 'title' => 'School bank', 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 5000000, 'current_balance' => 5000000, 'status' => true,
        ]);

        $this->supplier = Supplier::create(['name' => 'Papeterie du Centre', 'payment_terms_days' => 30, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ────────────────────────────────────────────────────

    private function payables(): SupplierPayables
    {
        return app(SupplierPayables::class);
    }

    private function draft(float $amount, string $date = '2026-03-10', ?string $ref = null, ?ExpenseCategory $category = null, ?string $due = null): SupplierBill
    {
        return $this->payables()->saveDraft([
            'supplier_id' => $this->supplier->id, 'kind' => 'bill', 'supplier_reference' => $ref,
            'bill_date' => $date, 'due_date' => $due, 'description' => 'Exercise books',
            'lines' => [['expense_category_id' => ($category ?? $this->supplies)->id, 'description' => 'Books', 'amount' => $amount]],
        ], $this->admin->id);
    }

    private function approved(float $amount, string $date = '2026-03-10', ?string $ref = null, ?string $due = null): SupplierBill
    {
        return $this->payables()->approve($this->draft($amount, $date, $ref, null, $due), $this->admin->id)->fresh();
    }

    private function pay(float $amount, ?array $allocations = null, string $date = '2026-05-01'): SupplierPayment
    {
        return $this->payables()->pay(array_filter([
            'supplier_id' => $this->supplier->id, 'payment_date' => $date, 'amount' => $amount,
            'payment_account_id' => $this->bank->id, 'payment_method' => 'Bank', 'allocations' => $allocations,
        ], fn ($v) => $v !== null), $this->admin->id);
    }

    /** Posted balance of an account, debit minus credit, from raw SQL. */
    private function ledger(string $code, ?string $asOf = null): float
    {
        return round((float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $this->a[$code]->id)
            ->where('e.is_posted', true)->whereNull('e.deleted_at')
            ->when($asOf, fn ($q) => $q->whereDate('e.entry_date', '<=', $asOf))
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) as n')->value('n'), 2);
    }

    // ── Approving ──────────────────────────────────────────────────

    public function test_approving_posts_the_expense_against_401(): void
    {
        $bill = $this->approved(250000, '2026-03-10', 'INV-001');

        $this->assertSame(SupplierBill::APPROVED, $bill->status);
        $entry = JournalEntry::with('lines')->find($bill->journal_entry_id);
        $this->assertTrue($entry->is_posted);
        $this->assertSame('2026-03-10', $entry->entry_date->toDateString());
        $this->assertSame('supplier_bill', $entry->reference_type);
        $this->assertEquals(250000, $this->ledger('6047'));
        $this->assertEquals(-250000, $this->ledger('401'));
        $this->assertEquals($this->a['6047']->id, $bill->lines->first()->account_id);
        $this->assertEquals(250000, $this->payables()->owedOn($bill));
        // Due date from the supplier's 30-day terms.
        $this->assertSame('2026-04-09', $bill->due_date->toDateString());
        $this->assertTrue(AuditLog::where('action', 'supplier_bill_approved')->where('model_id', $bill->id)->exists());
    }

    public function test_approving_is_refused_when_a_category_has_no_mapping(): void
    {
        $bill = $this->draft(100000, '2026-03-10', 'INV-R', $this->repairs);

        try {
            $this->payables()->approve($bill, $this->admin->id);
            $this->fail('An unmapped category was approved.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('"Repairs"', $e->getMessage());
        }

        $this->assertSame(SupplierBill::DRAFT, $bill->fresh()->status);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_the_same_invoice_cannot_be_entered_twice_for_a_supplier(): void
    {
        $first = $this->approved(50000, '2026-03-10', 'FAC-77');

        $this->expectExceptionMessage($first->number);
        $this->draft(50000, '2026-03-11', ' fac-77 ');
    }

    public function test_a_voided_invoice_number_may_be_entered_again_and_another_supplier_may_use_it(): void
    {
        $first = $this->approved(50000, '2026-03-10', 'FAC-78');
        $this->payables()->voidBill($first, $this->admin->id, 'Entered on the wrong supplier');

        $again = $this->draft(50000, '2026-03-11', 'FAC-78');
        $this->assertSame(SupplierBill::DRAFT, $again->status);

        $other = Supplier::create(['name' => 'Quincaillerie', 'is_active' => true]);
        $bill = $this->payables()->saveDraft([
            'supplier_id' => $other->id, 'kind' => 'bill', 'supplier_reference' => 'FAC-78', 'bill_date' => '2026-03-12',
            'lines' => [['expense_category_id' => $this->supplies->id, 'amount' => 1000]],
        ], $this->admin->id);
        $this->assertNotNull($bill->id);
    }

    public function test_numbers_run_by_value_not_by_string(): void
    {
        $bill = $this->draft(1000, '2026-03-10', 'N-1');
        DB::table('supplier_bills')->where('id', $bill->id)->update(['number' => 'SB-2026-9999']);

        $this->assertSame('SB-2026-10000', $this->draft(1000, '2026-03-11', 'N-2')->number);
        $this->assertSame('SB-2026-10001', $this->draft(1000, '2026-03-12', 'N-3')->number);
    }

    public function test_an_opening_balance_is_set_against_equity(): void
    {
        $bill = $this->payables()->saveDraft([
            'supplier_id' => $this->supplier->id, 'kind' => 'opening_balance', 'bill_date' => '2026-01-01',
            'opening_account_id' => $this->a['121']->id, 'opening_amount' => 80000,
        ], $this->admin->id);
        $this->payables()->approve($bill, $this->admin->id);

        $this->assertEquals(80000, $this->ledger('121'));
        $this->assertEquals(-80000, $this->ledger('401'));
        $actuals = app(BudgetActualsService::class)->forPeriod('2026-01-01', '2026-12-31');
        $this->assertSame([], $actuals['lines']);
        $this->assertArrayNotHasKey('supplier_bills', $actuals['unallocated']);
    }

    // ── Paying ─────────────────────────────────────────────────────

    public function test_a_payment_settles_the_oldest_due_bill_first(): void
    {
        $later = $this->approved(500000, '2026-03-01', 'L-1', '2026-06-30');
        $older = $this->approved(300000, '2026-03-05', 'O-1', '2026-04-01');

        $payment = $this->pay(400000);

        $parts = $payment->allocations->pluck('amount', 'supplier_bill_id')->map(fn ($v) => (float) $v)->all();
        $this->assertEquals([$older->id => 300000.0, $later->id => 100000.0], $parts);
        $this->assertEquals(0, $this->payables()->owedOn($older));
        $this->assertEquals(400000, $this->payables()->owedOn($later));
        $this->assertSame('paid', $this->payables()->paymentState($older->fresh()));
        $this->assertSame('part_paid', $this->payables()->paymentState($later->fresh()));

        // Dr 401 / Cr 521, and the bank's book debited.
        $this->assertEquals(-800000 + 400000, $this->ledger('401'));
        $this->assertEquals(-400000, $this->ledger('521'));
        $this->assertEquals(4600000, (float) $this->bank->fresh()->current_balance);
        $tx = PaymentAccountTransaction::where('reference_type', PaymentAccountTransaction::REF_SUPPLIER_PAYMENT)
            ->where('reference_id', $payment->id)->first();
        $this->assertNotNull($tx);
        $this->assertSame('debit', $tx->transaction_type);
        $this->assertEquals(400000, (float) $tx->amount);
        $this->assertSame($this->a['521']->id, $payment->cash_account_id);
    }

    public function test_bills_chosen_explicitly_are_paid_as_chosen(): void
    {
        $later = $this->approved(500000, '2026-03-01', 'L-2', '2026-06-30');
        $older = $this->approved(300000, '2026-03-05', 'O-2', '2026-04-01');

        $payment = $this->pay(200000, [$later->id => 200000]);

        $this->assertEquals([$later->id], $payment->allocations->pluck('supplier_bill_id')->all());
        $this->assertEquals(300000, $this->payables()->owedOn($older));
        $this->assertEquals(300000, $this->payables()->owedOn($later));
    }

    public function test_paying_more_than_is_owed_is_refused(): void
    {
        $bill = $this->approved(100000, '2026-03-10', 'X-1');

        foreach ([fn () => $this->pay(100001), fn () => $this->pay(150000, [$bill->id => 150000])] as $attempt) {
            try {
                $attempt();
                $this->fail('An overpayment was accepted.');
            } catch (RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->assertSame(0, SupplierPayment::count());
        $this->assertEquals(5000000, (float) $this->bank->fresh()->current_balance);
        $this->assertEquals(100000, $this->payables()->owedOn($bill));
    }

    public function test_voiding_a_payment_makes_the_bills_owed_again(): void
    {
        $bill = $this->approved(300000, '2026-03-10', 'V-1');
        $payment = $this->pay(120000);

        $this->payables()->voidPayment($payment, $this->admin->id, 'Cheque bounced');
        $payment->refresh();

        $this->assertTrue($payment->isVoid());
        $this->assertEquals(300000, $this->payables()->owedOn($bill));
        $this->assertEquals(-300000, $this->ledger('401'));
        $this->assertEquals(0, $this->ledger('521'));
        $reversal = JournalEntry::find($payment->void_journal_entry_id);
        $this->assertSame($payment->journal_entry_id, $reversal->reversed_entry_id);
        $this->assertTrue((bool) JournalEntry::find($payment->journal_entry_id)->is_reversed);
        $this->assertEquals(5000000, (float) $this->bank->fresh()->current_balance);
        $this->assertFalse(PaymentAccountTransaction::where('reference_type', 'supplier_payment')->where('reference_id', $payment->id)->exists());
    }

    public function test_a_paid_bill_cannot_be_voided_until_its_payments_are(): void
    {
        $bill = $this->approved(200000, '2026-03-10', 'P-1');
        $payment = $this->pay(50000);

        try {
            $this->payables()->voidBill($bill, $this->admin->id, 'Wrong');
            $this->fail('A paid bill was voided.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($payment->number, $e->getMessage());
        }
        $this->assertSame(SupplierBill::APPROVED, $bill->fresh()->status);

        $this->payables()->voidPayment($payment, $this->admin->id, 'Wrong');
        $voided = $this->payables()->voidBill($bill, $this->admin->id, 'Wrong');

        $this->assertSame(SupplierBill::VOID, $voided->status);
        $this->assertEquals(0, $this->ledger('401'));
        $this->assertEquals(0, $this->ledger('6047'));
        $this->assertEquals(0, $this->payables()->owedOn($voided));
    }

    // ── Reports ────────────────────────────────────────────────────

    public function test_the_aging_total_equals_the_401_balance(): void
    {
        $this->approved(100000, '2026-01-10', 'A-1', '2026-01-31');   // 90+ days late by 20/11
        $this->approved(200000, '2026-09-01', 'A-2', '2026-10-15');   // 31-60
        $this->approved(300000, '2026-11-01', 'A-3', '2026-12-01');   // not yet due
        $this->pay(150000, null, '2026-11-02');                       // settles A-1, half of A-2
        $voided = $this->approved(40000, '2026-10-01', 'A-4');
        $this->payables()->voidBill($voided, $this->admin->id, 'Duplicate');

        foreach (['2026-11-20', '2026-10-20', '2026-03-01'] as $asOf) {
            $aging = $this->payables()->aging($asOf);
            $this->assertEquals(-$this->ledger('401', $asOf), $aging['totals']['total'], "as of $asOf");
            $this->assertEquals(0, $aging['difference'], "as of $asOf");
        }

        $now = $this->payables()->aging('2026-11-20');
        $this->assertEquals(450000, $now['totals']['total']);
        $this->assertEquals(300000, $now['totals']['current']);
        $this->assertEquals(150000, $now['totals']['d31_60']);
        $this->assertEquals(0, $now['totals']['over_90']);

        $october = $this->payables()->aging('2026-10-20');
        $this->assertEquals(100000, $october['totals']['over_90']);
        $this->assertEquals(200000, $october['totals']['d1_30']);
    }

    public function test_the_statement_runs_a_balance_that_ends_at_what_is_owed(): void
    {
        $this->approved(100000, '2026-02-10', 'S-1');
        $this->approved(60000, '2026-04-10', 'S-2');
        $this->pay(30000, null, '2026-05-01');

        $statement = $this->payables()->statement($this->supplier->id, '2026-03-01', '2026-11-20');

        $this->assertEquals(100000, $statement['opening']);
        $this->assertCount(2, $statement['rows']);
        $this->assertEquals(130000, $statement['closing']);
        $this->assertEquals(130000, end($statement['rows'])['balance']);
        $this->assertEquals(-$this->ledger('401'), $statement['closing']);
    }

    public function test_an_approved_bill_counts_on_its_budget_line_and_paying_it_does_not_count_again(): void
    {
        $this->draft(70000, '2026-03-12', 'B-0');                   // a draft is not spending
        $bill = $this->approved(250000, '2026-03-10', 'B-1');

        $actuals = app(BudgetActualsService::class);
        $this->assertEquals(250000, $actuals->forPeriod('2026-03-01', '2026-03-31')['lines'][$this->suppliesLine->id] ?? 0);
        $this->assertArrayNotHasKey($this->suppliesLine->id, $actuals->forPeriod('2026-04-01', '2026-04-30')['lines']);

        $this->pay(250000, null, '2026-04-02');
        $this->assertEquals(250000, $actuals->forPeriod('2026-01-01', '2026-12-31')['lines'][$this->suppliesLine->id]);

        $this->payables()->voidPayment(SupplierPayment::first(), $this->admin->id, 'x');
        $this->payables()->voidBill($bill, $this->admin->id, 'x');
        $this->assertArrayNotHasKey($this->suppliesLine->id, $actuals->forPeriod('2026-01-01', '2026-12-31')['lines']);
    }

    // ── Closed months ──────────────────────────────────────────────

    public function test_a_bill_dated_in_a_closed_month_is_filed_today(): void
    {
        AccountingPeriod::where('fiscal_year_id', $this->year->id)->whereDate('start_date', '2026-03-01')->update(['is_closed' => true]);

        $bill = $this->approved(90000, '2026-03-10', 'C-1');
        $entry = JournalEntry::find($bill->journal_entry_id);

        $this->assertSame('2026-11-20', $entry->entry_date->toDateString());
        $this->assertSame(AccountingPeriod::forDate('2026-11-20')->id, $entry->accounting_period_id);
        $this->assertSame('2026-03-10', $bill->bill_date->toDateString());
        // The aging follows the ledger: not owed before it was filed.
        $this->assertEquals(0, $this->payables()->aging('2026-10-31')['totals']['total']);
        $this->assertEquals(90000, $this->payables()->aging('2026-11-20')['totals']['total']);
    }

    // ── Review before posting ──────────────────────────────────────

    public function test_confirming_without_the_review_is_refused(): void
    {
        $bill = $this->draft(10000, '2026-03-10', 'R-1');

        $this->post(route('admin.supplier-bills.approve', $bill))->assertSessionHasErrors('reviewed');
        $this->assertSame(SupplierBill::DRAFT, $bill->fresh()->status);

        $this->post(route('admin.supplier-bills.approve', $bill), ['reviewed' => 1])
            ->assertRedirect(route('admin.supplier-bills.show', $bill));
        $this->assertSame(SupplierBill::APPROVED, $bill->fresh()->status);

        $payment = [
            'supplier_id' => $this->supplier->id, 'payment_date' => '2026-05-01', 'amount' => 4000,
            'payment_account_id' => $this->bank->id, 'allocation_mode' => 'oldest',
        ];
        $this->post(route('admin.supplier-payments.store'), $payment)->assertSessionHasErrors('reviewed');
        $this->assertSame(0, SupplierPayment::count());

        $this->post(route('admin.supplier-payments.store'), $payment + ['reviewed' => 1])->assertRedirect();
        $paid = SupplierPayment::firstOrFail();

        $this->post(route('admin.supplier-payments.void', $paid), ['reason' => 'x'])->assertSessionHasErrors('reviewed');
        $this->post(route('admin.supplier-bills.void', $bill), ['reason' => 'x'])->assertSessionHasErrors('reviewed');
        $this->assertNull($paid->fresh()->voided_at);
        $this->assertSame(SupplierBill::APPROVED, $bill->fresh()->status);
    }

    public function test_the_previews_run_the_action_and_leave_nothing_behind(): void
    {
        $budget = Budget::create([
            'branch_id' => $this->branch->id, 'title' => 'I&E 2026', 'type' => 'annual', 'is_institutional' => true,
            'fiscal_year' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'total_amount' => 0, 'opening_balance' => 0, 'status' => 'draft', 'created_by' => $this->admin->id,
        ]);
        BudgetAllocation::create(['budget_id' => $budget->id, 'budget_line_id' => $this->suppliesLine->id, 'title' => 'Office supplies',
            'allocated_amount' => 1000000, 'period' => 'yearly', 'is_active' => true]);

        $bill = $this->draft(250000, '2026-03-10', 'PV-1');
        $entries = JournalEntry::count();
        $logs = AuditLog::count();

        $this->get(route('admin.supplier-bills.preview-approve', $bill))
            ->assertOk()
            ->assertSee('data-ok="1"', false)
            ->assertSee('6047 Office Supplies')
            ->assertSee('E10')
            ->assertSee(format_amount(1000000))
            ->assertSee(format_amount(750000));

        $this->assertSame(SupplierBill::DRAFT, $bill->fresh()->status);
        $this->assertNull($bill->lines()->first()->account_id);
        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame($logs, AuditLog::count());

        // A refusal comes back as a problem, and nothing is written either.
        $unmapped = $this->draft(1000, '2026-03-10', 'PV-2', $this->repairs);
        $this->get(route('admin.supplier-bills.preview-approve', $unmapped))->assertOk()->assertSee('data-ok="0"', false)->assertSee('Repairs');

        $this->payables()->approve($bill, $this->admin->id);
        $entries = JournalEntry::count();

        $this->post(route('admin.supplier-payments.preview'), [
            'supplier_id' => $this->supplier->id, 'payment_date' => '2026-05-01', 'amount' => 100000,
            'payment_account_id' => $this->bank->id, 'allocation_mode' => 'oldest',
        ])->assertOk()->assertSee('data-ok="1"', false)->assertSee($bill->number)->assertSee(format_amount(150000))->assertSee(format_amount(4900000));

        $this->assertSame(0, SupplierPayment::count());
        $this->assertSame($entries, JournalEntry::count());
        $this->assertEquals(5000000, (float) $this->bank->fresh()->current_balance);
        $this->assertSame(0, PaymentAccountTransaction::count());

        $this->post(route('admin.supplier-payments.preview'), [
            'supplier_id' => $this->supplier->id, 'payment_date' => '2026-05-01', 'amount' => 999999999,
            'payment_account_id' => $this->bank->id,
        ])->assertOk()->assertSee('data-ok="0"', false);

        $this->get(route('admin.supplier-bills.preview-void', $bill))->assertOk()->assertSee('data-ok="1"', false);
        $this->assertSame(SupplierBill::APPROVED, $bill->fresh()->status);
        $this->assertSame($entries, JournalEntry::count());

        $payment = $this->pay(100000);
        $entries = JournalEntry::count();
        $this->get(route('admin.supplier-bills.preview-void', $bill))->assertOk()->assertSee('data-ok="0"', false)->assertSee($payment->number);
        $this->get(route('admin.supplier-payments.preview-void', $payment))->assertOk()->assertSee('data-ok="1"', false)->assertSee(format_amount(250000));
        $this->assertNull($payment->fresh()->voided_at);
        $this->assertSame($entries, JournalEntry::count());
        $this->assertEquals(4900000, (float) $this->bank->fresh()->current_balance);
    }

    // ── Screens ────────────────────────────────────────────────────

    public function test_every_screen_renders(): void
    {
        $draft = $this->draft(10000, '2026-03-12', 'SCR-0');
        $bill = $this->approved(200000, '2026-03-10', 'SCR-1');
        $payment = $this->pay(50000);
        $opening = $this->payables()->saveDraft([
            'supplier_id' => $this->supplier->id, 'kind' => 'opening_balance', 'bill_date' => '2026-01-01',
            'opening_account_id' => $this->a['121']->id, 'opening_amount' => 5000,
        ], $this->admin->id);

        $this->get(route('admin.supplier-bills.index'))->assertOk()->assertSee($bill->number)->assertSee($draft->number);
        $this->get(route('admin.supplier-bills.index', ['status' => 'unpaid', 'overdue' => 1, 'supplier_id' => $this->supplier->id]))->assertOk()->assertSee($bill->number);
        $this->get(route('admin.supplier-bills.create'))->assertOk();
        $this->get(route('admin.supplier-bills.create', ['supplier_id' => $this->supplier->id]))->assertOk();
        $this->get(route('admin.supplier-bills.show', $draft))->assertOk()->assertSee('6047');
        $this->get(route('admin.supplier-bills.show', ['bill' => $draft, 'review' => 'approve']))->assertOk();
        $this->get(route('admin.supplier-bills.show', $bill))->assertOk()->assertSee($payment->number)->assertSee(format_amount(150000));
        $this->get(route('admin.supplier-bills.show', $opening))->assertOk();
        $this->get(route('admin.supplier-bills.edit', $draft))->assertOk();
        $this->get(route('admin.supplier-bills.edit', $opening))->assertOk();
        $this->get(route('admin.supplier-bills.aging'))->assertOk()->assertSee($this->supplier->name);
        $this->get(route('admin.supplier-bills.aging', ['as_of' => '2026-06-30', 'print' => 1]))->assertOk()->assertSee($this->supplier->name);

        $this->get(route('admin.supplier-payments.index'))->assertOk()->assertSee($payment->number);
        $this->get(route('admin.supplier-payments.create'))->assertOk();
        $this->get(route('admin.supplier-payments.create', ['supplier_id' => $this->supplier->id, 'bill_id' => $bill->id]))->assertOk()->assertSee($bill->number);
        $this->get(route('admin.supplier-payments.show', $payment))->assertOk()->assertSee($bill->number)->assertSee('Print voucher');
        $this->get(route('admin.supplier-payments.show', ['payment' => $payment, 'print' => 1]))->assertOk()
            ->assertSee('Payment voucher')->assertSee($payment->number)->assertSee($this->supplier->name)->assertSee($bill->number)
            ->assertSee('Received by (supplier)')->assertSee($payment->journalEntry->entry_number)->assertDontSee('id="sidebar"', false);

        $this->get(route('admin.suppliers.index'))->assertOk()->assertSee($this->supplier->name);
        $this->get(route('admin.suppliers.create'))->assertOk();
        $this->get(route('admin.suppliers.edit', $this->supplier))->assertOk();
        $this->get(route('admin.suppliers.statement', $this->supplier))->assertOk()->assertSee($bill->number);
        $this->get(route('admin.suppliers.statement', ['supplier' => $this->supplier, 'from' => '2026-01-01', 'print' => 1]))->assertOk()->assertSee($payment->number);

        $this->payables()->voidPayment($payment, $this->admin->id, 'x');
        $this->get(route('admin.supplier-payments.show', $payment))->assertOk();
        $this->payables()->voidBill($bill, $this->admin->id, 'x');
        $this->get(route('admin.supplier-bills.show', $bill))->assertOk();
    }

    public function test_someone_who_may_only_view_cannot_approve_pay_or_void(): void
    {
        $bill = $this->draft(10000, '2026-03-10', 'PERM-1');
        $role = \App\Models\Role::create(['name' => 'payables-viewer', 'display_name' => 'Payables viewer', 'is_system' => false]);
        $role->permissions()->sync([\App\Models\Permission::firstOrCreate(['name' => 'supplier-bill.view'], ['display_name' => 'View', 'group_name' => 'Supplier Bill'])->id]);
        $viewer = User::create(['first_name' => 'Vi', 'last_name' => 'Ewer', 'email' => 'viewer@example.test', 'password' => 'password', 'role' => 'accountant', 'is_active' => true]);
        $viewer->roles()->sync([$role->id]);
        $viewer->branches()->attach($this->branch->id, ['is_default' => true]);

        $this->actingAs($viewer)->get(route('admin.supplier-bills.index'))->assertOk()->assertDontSee(__('Enter a bill'));
        $this->get(route('admin.supplier-bills.show', $bill))->assertOk()->assertDontSee(__('Review and approve'));
        $this->get(route('admin.supplier-bills.aging'))->assertOk();
        $this->get(route('admin.supplier-bills.preview-approve', $bill))->assertForbidden();
        $this->post(route('admin.supplier-bills.approve', $bill), ['reviewed' => 1])->assertForbidden();
        $this->get(route('admin.supplier-bills.create'))->assertForbidden();
        $this->get(route('admin.supplier-payments.create'))->assertForbidden();
        $this->get(route('admin.suppliers.create'))->assertForbidden();
        $this->assertSame(SupplierBill::DRAFT, $bill->fresh()->status);
    }

    public function test_the_forms_save_through_http(): void
    {
        $this->post(route('admin.suppliers.store'), ['name' => 'Bois et Fer', 'payment_terms_days' => 15, 'is_active' => 1])
            ->assertRedirect(route('admin.suppliers.index'));
        $supplier = Supplier::where('name', 'Bois et Fer')->firstOrFail();

        $this->post(route('admin.supplier-bills.store'), [
            'supplier_id' => $supplier->id, 'kind' => 'bill', 'supplier_reference' => 'BF-1', 'bill_date' => '2026-11-02',
            'lines' => [
                ['expense_category_id' => $this->supplies->id, 'description' => 'Planks', 'amount' => 12000],
                ['expense_category_id' => '', 'description' => '', 'amount' => ''],
            ],
            'after' => 'approve',
        ])->assertRedirect();

        $bill = SupplierBill::where('supplier_id', $supplier->id)->firstOrFail();
        $this->assertSame('2026-11-17', $bill->due_date->toDateString());
        $this->assertEquals(12000, (float) $bill->total);
        $this->assertCount(1, $bill->lines);
    }
}
