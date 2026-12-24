<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\Branch;
use App\Models\BudgetLine;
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
use App\Models\PaymentAccountType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\Accounting\BankReconciliationService;
use App\Services\BudgetActualsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Date;
use Tests\TestCase;

/**
 * Bank reconciliation (paxhitestbed parity, 2026-11-24): the statement of
 * 31/03/2026 against account 521, worked through the screens.
 *
 * The books at 31/03: fees banked 500,000 (02/03) and 200,000 (20/03),
 * a supplier paid 150,000 (10/03) and a cheque of 80,000 (28/03). Ledger
 * balance 470,000.
 *
 * The statement: 500,000 in, 150,000 out, 5,000 bank charges the books do not
 * have yet. Closing balance 345,000. So the 200,000 is in transit, the 80,000
 * cheque outstanding, and the charge makes the difference until it is posted.
 */
class BankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private array $a = [];
    private PaymentAccount $bank;
    private ExpenseCategory $charges;
    private IncomeCategory $interest;
    private BudgetLine $chargesLine;
    private array $lines = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Statement dates are checked against today; fix today after them.
        Date::setTestNow('2026-05-15 10:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();

        foreach ([
            ['401', 4, 'credit', 'Suppliers'], ['521', 5, 'debit', 'Bank'], ['571', 5, 'debit', 'Cash'],
            ['591', 5, 'credit', 'Provisions on treasury'], ['601', 6, 'debit', 'Supplies'], ['631', 6, 'debit', 'Bank charges'],
            ['701', 7, 'credit', 'Tuition'], ['771', 7, 'credit', 'Interest received'],
        ] as [$code, $class, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => ['4' => 'liability', '5' => 'asset', '6' => 'expense', '7' => 'revenue'][(string) $class],
                'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Main bank', 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 470000, 'status' => true]);

        $this->chargesLine = BudgetLine::create(['branch_id' => $this->branch->id, 'code' => '470', 'name' => 'Bank charges', 'section' => 'expenditure', 'status' => true]);
        $this->charges = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Bank charges', 'slug' => 'bank-charges', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'expense', 'category_id' => $this->charges->id,
            'debit_account_id' => $this->a['631']->id, 'credit_account_id' => $this->a['521']->id, 'budget_line_id' => $this->chargesLine->id, 'status' => 'active']);
        $this->interest = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Bank interest', 'slug' => 'bank-interest', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $this->interest->id,
            'debit_account_id' => $this->a['521']->id, 'credit_account_id' => $this->a['771']->id, 'status' => 'active']);

        $this->lines['in500'] = $this->book('521', '701', 500000, '2026-03-02');
        $this->lines['out150'] = $this->book('601', '521', 150000, '2026-03-10');
        $this->lines['in200'] = $this->book('521', '701', 200000, '2026-03-20');
        $this->lines['out80'] = $this->book('601', '521', 80000, '2026-03-28');
        $this->lines['april'] = $this->book('521', '701', 99000, '2026-04-05');
        $this->book('571', '701', 30000, '2026-03-05');       // another account
    }

    protected function tearDown(): void
    {
        Date::setTestNow();
        parent::tearDown();
    }

    /** Post a two-line entry; returns the id of its line on the class 5 side. */
    private function book(string $debit, string $credit, float $amount, string $date, bool $post = true): int
    {
        $entry = JournalEntry::create([
            'branch_id' => $this->branch->id,
            'entry_number' => JournalEntry::generateEntryNumber($date),
            'entry_date' => $date,
            'fiscal_year_id' => FiscalYear::forDate($date)?->id,
            'accounting_period_id' => AccountingPeriod::forDate($date)?->id,
            'journal_type' => 'general',
            'description' => "Test $debit/$credit",
        ]);
        $d = $entry->lines()->create(['account_id' => $this->a[$debit]->id, 'line_number' => 1, 'debit' => $amount, 'credit' => 0, 'description' => "Dr $debit"]);
        $c = $entry->lines()->create(['account_id' => $this->a[$credit]->id, 'line_number' => 2, 'debit' => 0, 'credit' => $amount, 'description' => "Cr $credit"]);
        if ($post) {
            $entry->post();
        }

        return str_starts_with($debit, '5') ? $d->id : $c->id;
    }

    private function start(string $date = '2026-03-31', float $closing = 345000, string $account = '521')
    {
        return $this->post(route('admin.bank-reconciliations.store'), [
            'chart_of_account_id' => $this->a[$account]->id,
            'statement_date' => $date,
            'statement_closing_balance' => $closing,
            'statement_reference' => 'STMT-03',
        ]);
    }

    private function rec(): BankReconciliation
    {
        return BankReconciliation::latest('id')->firstOrFail();
    }

    private function item(BankReconciliation $rec, int $lineId): BankReconciliationItem
    {
        return $rec->items()->where('journal_entry_line_id', $lineId)->firstOrFail();
    }

    /** Tick the lines that are on the statement of 31/03. */
    private function tickStatement(BankReconciliation $rec, float $closing = 345000)
    {
        return $this->post(route('admin.bank-reconciliations.ticks', $rec), [
            'statement_closing_balance' => $closing,
            'statement_reference' => 'STMT-03',
            'cleared' => [$this->item($rec, $this->lines['in500'])->id, $this->item($rec, $this->lines['out150'])->id],
        ]);
    }

    private function chargeInput(array $over = []): array
    {
        return array_merge(['kind' => 'charge', 'category_id' => $this->charges->id, 'amount' => 5000, 'date' => '2026-03-31', 'description' => 'March fees'], $over);
    }

    private function position(BankReconciliation $rec): array
    {
        return app(BankReconciliationService::class)->position($rec->fresh());
    }

    /** Reach a nil difference: tick the statement, post the charge. */
    private function reconcileMarch(): BankReconciliation
    {
        $this->start()->assertRedirect();
        $rec = $this->rec();
        $this->tickStatement($rec)->assertSessionHasNoErrors();
        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput(['reviewed' => 1]))->assertSessionHasNoErrors();

        return $rec->fresh();
    }

    // ── Listing ────────────────────────────────────────────────────

    public function test_it_lists_every_open_posted_line_on_the_account_up_to_the_statement_date(): void
    {
        $this->book('521', '701', 7000, '2026-03-15', post: false);    // a draft: not in the books
        $deleted = JournalEntry::find(DB::table('journal_entry_lines')->where('id', $this->book('521', '701', 9000, '2026-03-16'))->value('journal_entry_id'));
        $deleted->delete();                                             // soft-deleted

        $this->start()->assertRedirect();
        $rec = $this->rec();

        $this->assertSame(BankReconciliation::STATUS_IN_PROGRESS, $rec->status);
        $this->assertSame(
            [$this->lines['in500'], $this->lines['out150'], $this->lines['in200'], $this->lines['out80']],
            $rec->items()->orderBy('entry_date')->pluck('journal_entry_line_id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertEquals(500000, (float) $this->item($rec, $this->lines['in500'])->amount, 'money in is positive');
        $this->assertEquals(-150000, (float) $this->item($rec, $this->lines['out150'])->amount, 'money out is negative');
        $this->assertSame(0, $rec->items()->where('is_cleared', true)->count(), 'nothing is ticked to begin with');
        $this->assertEquals(470000, (float) $rec->book_balance);
        $this->assertSame('STMT-03', $rec->statement_reference);
    }

    public function test_only_class_5_accounts_other_than_59_can_be_reconciled(): void
    {
        $this->start(account: '591')->assertSessionHas('error');
        $this->start(account: '601')->assertSessionHas('error');
        $this->assertSame(0, BankReconciliation::count());
    }

    // ── The position ───────────────────────────────────────────────

    public function test_unticked_lines_are_deposits_in_transit_and_outstanding_payments(): void
    {
        $this->start();
        $rec = $this->rec();
        $this->tickStatement($rec)->assertRedirect(route('admin.bank-reconciliations.show', $rec));

        $p = $this->position($rec);
        $this->assertEquals(345000, $p['statement']);
        $this->assertEquals(200000, $p['in_transit'], 'the 200,000 banked on 20/03 is not on the statement');
        $this->assertEquals(80000, $p['outstanding'], 'the 80,000 cheque has not been presented');
        $this->assertEquals(345000 + 200000 - 80000, $p['adjusted']);
        $this->assertEquals(470000, $p['book']);
        $this->assertEquals(-5000, $p['difference'], 'the bank charge is not in the books yet');

        $rec->refresh();
        $this->assertEquals(200000, (float) $rec->deposits_in_transit);
        $this->assertEquals(80000, (float) $rec->outstanding_payments);
        $this->assertEquals(-5000, (float) $rec->difference);
    }

    public function test_complete_is_refused_while_there_is_a_difference(): void
    {
        $this->start();
        $rec = $this->rec();
        $this->tickStatement($rec);

        $this->get(route('admin.bank-reconciliations.complete.preview', $rec))->assertOk()->assertSee('data-ok="0"', false);
        $this->post(route('admin.bank-reconciliations.complete', $rec), ['reviewed' => 1])->assertSessionHas('error');

        $this->assertSame(BankReconciliation::STATUS_IN_PROGRESS, $rec->fresh()->status);
        $this->assertNull($rec->fresh()->completed_at);
    }

    // ── Bank charges ───────────────────────────────────────────────

    public function test_a_bank_charge_is_recorded_as_an_expense_and_reaches_the_ledger_cash_book_and_budget(): void
    {
        $this->start();
        $rec = $this->rec();
        $this->tickStatement($rec);

        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput(['reviewed' => 1]))
            ->assertRedirect(route('admin.bank-reconciliations.show', $rec))
            ->assertSessionHas('success');

        // A real expense, under the chosen category, paid from the linked cash book.
        $expense = Expense::sole();
        $this->assertSame($this->charges->id, (int) $expense->category_id);
        $this->assertSame($this->bank->id, (int) $expense->payment_account_id);
        $this->assertEquals(5000, (float) $expense->amount);
        $this->assertSame('2026-03-31', $expense->date->toDateString());

        // The ledger, through the category's mapping: Dr 631 / Cr 521.
        $entry = JournalEntry::where('reference_type', 'expense')->where('reference_id', $expense->id)->sole();
        $this->assertTrue($entry->is_posted);
        $this->assertEquals(5000, (float) $entry->lines->firstWhere('account_id', $this->a['631']->id)->debit);
        $bankLine = $entry->lines->firstWhere('account_id', $this->a['521']->id);
        $this->assertEquals(5000, (float) $bankLine->credit);

        // The cash book.
        $this->assertEquals(465000, (float) $this->bank->fresh()->current_balance);
        $this->assertSame(1, PaymentAccountTransaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->where('transaction_type', 'debit')->count());

        // The budget sheet.
        $actuals = app(BudgetActualsService::class)->forPeriod('2026-03-01', '2026-03-31');
        $this->assertEquals(5000, $actuals['lines'][$this->chargesLine->id] ?? 0);

        // On the reconciliation, already ticked, flagged.
        $item = $this->item($rec, $bankLine->id);
        $this->assertTrue($item->is_cleared);
        $this->assertTrue($item->is_adjustment);
        $this->assertEquals(-5000, (float) $item->amount);

        $p = $this->position($rec);
        $this->assertEquals(465000, $p['book']);
        $this->assertEquals(0, $p['difference']);
    }

    public function test_bank_interest_is_recorded_as_an_income(): void
    {
        $this->start(closing: 351000);   // 345,000 + 6,000 interest
        $rec = $this->rec();
        $this->tickStatement($rec, 351000);

        $this->post(route('admin.bank-reconciliations.adjustment', $rec), [
            'kind' => 'interest', 'category_id' => $this->interest->id, 'amount' => 6000, 'date' => '2026-03-31', 'reviewed' => 1,
        ])->assertSessionHas('success');

        $income = Income::sole();
        $this->assertSame($this->bank->id, (int) $income->payment_account_id);
        $entry = JournalEntry::where('reference_type', 'income')->where('reference_id', $income->id)->sole();
        $this->assertEquals(6000, (float) $entry->lines->firstWhere('account_id', $this->a['521']->id)->debit);
        $this->assertEquals(6000, (float) $entry->lines->firstWhere('account_id', $this->a['771']->id)->credit);
        $this->assertEquals(476000, (float) $this->bank->fresh()->current_balance);
        $this->assertEquals(-5000, $this->position($rec)['difference'], 'interest in; the charge still to post');
    }

    public function test_an_unmapped_category_is_refused(): void
    {
        $this->start();
        $rec = $this->rec();
        $stray = ExpenseCategory::create(['branch_id' => $this->branch->id, 'title' => 'Stray', 'slug' => 'stray', 'status' => true]);

        $this->post(route('admin.bank-reconciliations.adjustment.preview', $rec), $this->chargeInput(['category_id' => $stray->id]))
            ->assertOk()->assertSee('data-ok="0"', false)->assertSee(__('This category is not mapped to a ledger account. Map it under Accounting, Transaction mappings, then post again.'));

        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput(['category_id' => $stray->id, 'reviewed' => 1]))
            ->assertSessionHas('error');
        $this->assertSame(0, Expense::count());
    }

    public function test_without_a_linked_payment_account_a_direct_entry_is_posted_and_the_preview_says_so(): void
    {
        $this->start(closing: 25000, account: '571');   // 30,000 in the till, 5,000 charges
        $rec = $this->rec();
        $this->post(route('admin.bank-reconciliations.ticks', $rec), ['statement_closing_balance' => 25000, 'cleared' => $rec->items()->pluck('id')->all()]);

        $this->post(route('admin.bank-reconciliations.adjustment.preview', $rec), $this->chargeInput())
            ->assertOk()->assertSee('data-ok="1"', false)
            ->assertSee(__('No payment account is linked to this ledger account, so this is posted as a direct ledger entry: no cash book moves and the budget sheet does not count it. Link a payment account to the ledger account to record it as an expense or income instead.'));

        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput(['reviewed' => 1]))->assertSessionHas('success');

        $this->assertSame(0, Expense::count());
        $entry = JournalEntry::where('reference_type', 'bank_reconciliation')->where('reference_id', $rec->id)->sole();
        $this->assertEquals(5000, (float) $entry->lines->firstWhere('account_id', $this->a['631']->id)->debit);
        $this->assertEquals(5000, (float) $entry->lines->firstWhere('account_id', $this->a['571']->id)->credit);
        $this->assertEquals(0, $this->position($rec)['difference']);
    }

    // ── Review ─────────────────────────────────────────────────────

    public function test_confirming_without_the_review_is_refused(): void
    {
        $this->start();
        $rec = $this->rec();
        $this->tickStatement($rec);

        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput())->assertSessionHasErrors('reviewed');
        $this->assertSame(0, Expense::count());

        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput(['reviewed' => 1]));
        $this->post(route('admin.bank-reconciliations.complete', $rec))->assertSessionHasErrors('reviewed');
        $this->assertSame(BankReconciliation::STATUS_IN_PROGRESS, $rec->fresh()->status);
    }

    public function test_the_previews_leave_nothing_behind(): void
    {
        $this->start();
        $rec = $this->rec();
        $this->tickStatement($rec);
        $count = fn () => [JournalEntry::withTrashed()->count(), DB::table('journal_entry_lines')->count(), Expense::count(),
            PaymentAccountTransaction::count(), BankReconciliationItem::count(), (float) $this->bank->fresh()->current_balance,
            DB::table('transaction_mappings')->count()];
        $before = $count();

        $this->post(route('admin.bank-reconciliations.adjustment.preview', $rec), $this->chargeInput())
            ->assertOk()
            ->assertSee('data-ok="1"', false)
            ->assertSee('631 Bank charges')
            ->assertSee(__('Effect on the cash book'));
        $this->assertSame($before, $count());

        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput(['reviewed' => 1]));
        $before = $count();

        $this->get(route('admin.bank-reconciliations.complete.preview', $rec))->assertOk()->assertSee('data-ok="1"', false);
        $this->assertSame($before, $count());
        $this->assertSame(BankReconciliation::STATUS_IN_PROGRESS, $rec->fresh()->status);
        $this->assertNull($rec->fresh()->completed_by);
    }

    // ── Completing ─────────────────────────────────────────────────

    public function test_it_completes_at_a_nil_difference_and_freezes_the_figures(): void
    {
        $rec = $this->reconcileMarch();

        $this->post(route('admin.bank-reconciliations.complete', $rec), ['reviewed' => 1])->assertSessionHas('success');

        $rec->refresh();
        $this->assertSame(BankReconciliation::STATUS_COMPLETED, $rec->status);
        $this->assertEquals(465000, (float) $rec->book_balance);
        $this->assertEquals(0, (float) $rec->difference);
        $this->assertSame($this->admin->id, (int) $rec->completed_by);
        $this->assertNotNull($rec->completed_at);
        $this->assertSame('2026-03-31', app(BankReconciliationService::class)->lastCompletedDate($this->a['521']->id));

        // Frozen: later postings do not move it; it cannot be changed or deleted.
        $this->book('521', '701', 1000, '2026-03-30');
        $this->assertEquals(465000, $this->position($rec)['book']);
        $this->tickStatement($rec)->assertSessionHas('error');
        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput(['reviewed' => 1]))->assertSessionHas('error');
        $this->delete(route('admin.bank-reconciliations.destroy', $rec))->assertSessionHas('error');
        $this->assertNotNull($rec->fresh());
    }

    public function test_the_next_reconciliation_offers_the_uncleared_lines_but_not_the_cleared_ones(): void
    {
        $rec = $this->reconcileMarch();
        $this->post(route('admin.bank-reconciliations.complete', $rec), ['reviewed' => 1]);
        $charge = $rec->items()->where('is_adjustment', true)->value('journal_entry_line_id');

        $this->start('2026-04-30', 564000)->assertSessionHas('success');
        $next = $this->rec();

        $this->assertNotSame($rec->id, $next->id);
        $offered = $next->items()->pluck('journal_entry_line_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame(collect([$this->lines['in200'], $this->lines['out80'], $this->lines['april']])->sort()->values()->all(), $offered);
        $this->assertNotContains((int) $charge, $offered);
        $this->assertEquals(345000, (float) $next->statement_opening_balance, 'the opening is the last closing balance');

        // All three on April's statement: 345,000 + 200,000 - 80,000 + 99,000.
        $this->post(route('admin.bank-reconciliations.ticks', $next), ['statement_closing_balance' => 564000, 'cleared' => $next->items()->pluck('id')->all()]);
        $this->assertEquals(0, $this->position($next)['difference']);
    }

    public function test_a_statement_on_or_before_the_last_completed_one_is_refused(): void
    {
        $rec = $this->reconcileMarch();
        $this->post(route('admin.bank-reconciliations.complete', $rec), ['reviewed' => 1]);

        $this->start('2026-03-31')->assertSessionHas('error');
        $this->start('2026-03-15')->assertSessionHas('error');
        $this->assertSame(1, BankReconciliation::count());
    }

    public function test_a_second_reconciliation_in_progress_on_the_same_account_is_refused(): void
    {
        $this->start()->assertSessionHas('success');
        $this->start('2026-04-30')->assertSessionHas('error');
        $this->assertSame(1, BankReconciliation::count());

        $this->start(closing: 30000, account: '571')->assertSessionHas('success');
        $this->assertSame(2, BankReconciliation::count());
    }

    public function test_deleting_one_in_progress_removes_its_items_and_never_a_posting(): void
    {
        $rec = $this->reconcileMarch();
        $entries = JournalEntry::count();

        $this->delete(route('admin.bank-reconciliations.destroy', $rec))->assertRedirect(route('admin.bank-reconciliations.index'));

        $this->assertNull(BankReconciliation::find($rec->id));
        $this->assertSame(0, BankReconciliationItem::count());
        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame(1, Expense::count(), 'the charge posted stays');
    }

    public function test_a_line_posted_after_the_start_joins_the_reconciliation(): void
    {
        $this->start();
        $rec = $this->rec();
        $late = $this->book('521', '701', 12000, '2026-03-25');

        $this->get(route('admin.bank-reconciliations.show', $rec))->assertOk();

        $this->assertFalse($this->item($rec, $late)->is_cleared);
        $this->assertEquals(482000, (float) $rec->fresh()->book_balance);
    }

    // ── Screens and access ─────────────────────────────────────────

    public function test_every_page_renders(): void
    {
        $this->get(route('admin.bank-reconciliations.index'))->assertOk()->assertSee('521')->assertSee(__('Never'));
        $this->get(route('admin.bank-reconciliations.create', ['account_id' => $this->a['521']->id]))->assertOk()->assertSee(__('Start reconciliation'));

        $this->start();
        $rec = $this->rec();
        $this->get(route('admin.bank-reconciliations.show', $rec))->assertOk()
            ->assertSee(__('Save ticks'))->assertSee(__('Review and post'))
            ->assertSee('review-dialog', false)->assertSee('data-ask', false)
            // Nothing ticked yet: 345,000 + 700,000 - 230,000 - 470,000.
            ->assertSee('<span x-text="fmt(diff)">345'."\u{00A0}".'000</span>', false);
        $this->get(route('admin.bank-reconciliations.index'))->assertOk()->assertSee(__('Continue'));

        $this->tickStatement($rec);
        $this->post(route('admin.bank-reconciliations.adjustment', $rec), $this->chargeInput(['reviewed' => 1]));
        $this->post(route('admin.bank-reconciliations.complete', $rec), ['reviewed' => 1]);

        $this->get(route('admin.bank-reconciliations.show', $rec))->assertOk()->assertSee(__('Print report'))->assertDontSee(__('Save ticks'));
        $this->get(route('admin.bank-reconciliations.index', ['status' => 'completed']))->assertOk()->assertSee('31/03/2026');
        $pdf = $this->get(route('admin.bank-reconciliations.report', $rec));
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));
    }

    public function test_preparing_and_completing_need_their_own_permissions(): void
    {
        $this->start();
        $rec = $this->rec();

        $role = Role::create(['name' => 'rec-viewer', 'display_name' => 'Reconciliation viewer', 'is_system' => false]);
        $role->permissions()->sync([Permission::firstOrCreate(['name' => 'bank-reconciliation.view'], ['display_name' => 'View', 'group_name' => 'Bank Reconciliation'])->id]);
        $viewer = User::create(['first_name' => 'Vi', 'last_name' => 'Ewer', 'email' => 'viewer@example.test', 'password' => 'password', 'role' => 'accountant', 'is_active' => true]);
        $viewer->roles()->sync([$role->id]);
        $viewer->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($viewer);

        $this->get(route('admin.bank-reconciliations.index'))->assertOk();
        $this->get(route('admin.bank-reconciliations.show', $rec))->assertOk();
        $this->post(route('admin.bank-reconciliations.ticks', $rec), ['statement_closing_balance' => 1])->assertForbidden();
        $this->post(route('admin.bank-reconciliations.complete', $rec), ['reviewed' => 1])->assertForbidden();
        $this->delete(route('admin.bank-reconciliations.destroy', $rec))->assertForbidden();
    }

    /** The Expense and Income screens record through the recorder the reconciliation shares. */
    public function test_the_expense_and_income_screens_still_record_through_the_shared_recorder(): void
    {
        $this->post(route('admin.account.expense.store'), [
            'category_id' => $this->charges->id, 'title' => 'Cheque book', 'amount' => 2500, 'date' => '2026-04-10',
            'payment_method' => 'Bank', 'payment_account_id' => $this->bank->id,
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.account.expense.index'));

        $expense = Expense::sole();
        $this->assertSame((int) $this->admin->id, (int) $expense->created_by);
        $this->assertEquals(467500, (float) $this->bank->fresh()->current_balance);
        $this->assertSame(1, JournalEntry::where('reference_type', 'expense')->where('reference_id', $expense->id)->count());

        $this->post(route('admin.account.income.store'), [
            'category_id' => $this->interest->id, 'title' => 'Interest', 'amount' => 1500, 'date' => '2026-04-10',
            'payment_method' => 'Bank', 'payment_account_id' => $this->bank->id,
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.account.income.index'));

        $this->assertEquals(469000, (float) $this->bank->fresh()->current_balance);
        $this->assertSame(1, JournalEntry::where('reference_type', 'income')->where('reference_id', Income::sole()->id)->count());
    }
}
