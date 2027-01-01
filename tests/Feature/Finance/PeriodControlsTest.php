<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\FiscalYear;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\JournalEntry;
use App\Models\TransactionMapping;
use App\Models\User;
use App\Services\Accounting\LedgerHealth;
use App\Services\Accounting\PeriodControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Month controls (paxhitestbed parity, 2026-11-24): months close in order and
 * reopen newest first with a reason; a receipt dated in a closed month posts
 * today instead of being lost; a manual entry is reversed on a chosen date;
 * each action goes through the review dialog.
 */
class PeriodControlsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private FiscalYear $year;
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Late in a year, with its first months over: on 1 January nothing could close yet.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-16 10:00'));

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $this->admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
        ]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year = FiscalYear::create([
            'branch_id' => $this->branch->id, 'name' => 'FY'.now()->year,
            'start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString(),
            'is_active' => true, 'is_closed' => false,
        ]);
        $this->year->generatePeriods();

        foreach ([['571', 5, 'debit', 'Cash'], ['661', 6, 'debit', 'Salaries'], ['758', 7, 'credit', 'Other income'], ['408', 4, 'credit', 'Accrued costs']] as $row) {
            $this->a[$row[0]] = ChartOfAccount::create([
                'branch_id' => $this->branch->id, 'account_code' => $row[0], 'account_name' => $row[3],
                'class_number' => $row[1], 'account_type' => 'asset', 'normal_balance' => $row[2],
                'account_category' => 'detail', 'is_active' => true,
            ]);
        }
    }

    private function month(int $n): AccountingPeriod
    {
        return AccountingPeriod::where('fiscal_year_id', $this->year->id)->where('period_number', $n)->firstOrFail();
    }

    private function date(int $month, int $day = 10): string
    {
        return now()->startOfYear()->addMonths($month - 1)->day($day)->toDateString();
    }

    private function manual(string $debit, string $credit, float $amount, string $date): JournalEntry
    {
        $entry = JournalEntry::create([
            'branch_id' => $this->branch->id, 'entry_number' => JournalEntry::generateEntryNumber($date),
            'entry_date' => $date, 'fiscal_year_id' => FiscalYear::forDate($date)?->id,
            'accounting_period_id' => AccountingPeriod::forDate($date)?->id,
            'journal_type' => 'general', 'description' => 'Accrued electricity', 'is_system_generated' => false,
        ]);
        $entry->lines()->create(['account_id' => $this->a[$debit]->id, 'line_number' => 1, 'debit' => $amount, 'credit' => 0]);
        $entry->lines()->create(['account_id' => $this->a[$credit]->id, 'line_number' => 2, 'debit' => 0, 'credit' => $amount]);
        $entry->post();

        return $entry;
    }

    private function controls(): PeriodControls
    {
        return app(PeriodControls::class);
    }

    public function test_months_close_in_order_and_reopen_newest_first_with_a_reason(): void
    {
        try {
            $this->controls()->closeMonth($this->month(2), $this->admin->id);
            $this->fail('February closed before January.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($this->month(1)->name, $e->getMessage());
        }

        $this->controls()->closeMonth($this->month(1), $this->admin->id, 'Checked against the bank');
        $this->controls()->closeMonth($this->month(2), $this->admin->id);

        $january = $this->month(1);
        $this->assertTrue($january->is_closed);
        $this->assertSame($this->admin->id, $january->closed_by);
        $this->assertStringContainsString('Checked against the bank', $january->closing_note);

        try {
            $this->controls()->reopenMonth($this->month(1), $this->admin->id, 'Late invoice');
            $this->fail('January reopened while February is closed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($this->month(2)->name, $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->controls()->reopenMonth($this->month(2), $this->admin->id, '   ');
    }

    public function test_a_month_with_a_draft_entry_cannot_close(): void
    {
        JournalEntry::create([
            'branch_id' => $this->branch->id, 'entry_number' => 'JE-DRAFT', 'entry_date' => $this->date(1),
            'accounting_period_id' => $this->month(1)->id, 'fiscal_year_id' => $this->year->id,
            'journal_type' => 'general', 'description' => 'Draft',
        ]);

        $this->expectException(RuntimeException::class);
        $this->controls()->closeMonth($this->month(1), $this->admin->id);
    }

    public function test_a_receipt_dated_in_a_closed_month_posts_today_and_is_not_lost(): void
    {
        $this->controls()->closeMonth($this->month(1), $this->admin->id);

        $category = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $category->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);

        $income = Income::create(['branch_id' => $this->branch->id, 'category_id' => $category->id, 'title' => 'Hall',
            'amount' => 75000, 'date' => $this->date(1, 20), 'status' => true]);

        $this->assertDatabaseHas('incomes', ['id' => $income->id]);
        $entry = TransactionMapping::where('transaction_type', 'income')->where('transaction_id', $income->id)->firstOrFail()->journalEntry;
        $this->assertTrue($entry->is_posted);
        $this->assertSame(now()->toDateString(), $entry->entry_date->toDateString());
        $this->assertStringContainsString(format_date(now()), $entry->description);
        $this->assertNotSame($this->month(1)->id, $entry->accounting_period_id);

        // Not a mistake: the health check does not call it date drift.
        $dateDrift = collect(app(LedgerHealth::class)->checks())->firstWhere('key', 'date_drift');
        $this->assertSame(0, $dateDrift['count']);
    }

    public function test_a_persons_own_entry_into_a_closed_month_is_refused(): void
    {
        $this->controls()->closeMonth($this->month(1), $this->admin->id);

        $this->expectException(RuntimeException::class);
        $this->manual('661', '408', 50000, $this->date(1));
    }

    public function test_a_manual_entry_is_reversed_on_a_chosen_date(): void
    {
        $accrual = $this->manual('661', '408', 120000, $this->date(1, 31));

        $response = $this->post(route('admin.journal-entries.reverse', $accrual), ['date' => $this->date(2, 1), 'reason' => 'Invoice received', 'reviewed' => 1]);

        $reversal = JournalEntry::where('reversed_entry_id', $accrual->id)->firstOrFail();
        $response->assertRedirect(route('admin.journal-entries.show', $reversal));
        $this->assertTrue($accrual->fresh()->is_reversed);
        $this->assertTrue($reversal->is_posted);
        $this->assertFalse($reversal->is_system_generated);
        $this->assertSame($this->date(2, 1), $reversal->entry_date->toDateString());

        // The accrued account is back to nil, and the reversal is matched.
        $balance = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', true)->where('l.account_id', $this->a['408']->id)->sum(DB::raw('l.credit - l.debit'));
        $this->assertEqualsWithDelta(0, (float) $balance, 0.001);
        $orphans = collect(app(LedgerHealth::class)->checks())->firstWhere('key', 'reversal_orphans');
        $this->assertSame(0, $orphans['count']);

        // Twice is refused.
        $this->post(route('admin.journal-entries.reverse', $accrual), ['date' => $this->date(2, 1), 'reviewed' => 1])->assertSessionHas('error');
        $this->assertSame(1, JournalEntry::where('reversed_entry_id', $accrual->id)->count());
    }

    public function test_a_reversal_is_refused_before_the_entry_into_a_closed_month_or_on_a_system_entry(): void
    {
        $accrual = $this->manual('661', '408', 120000, $this->date(2, 28));

        $this->expectRefusal(fn () => $this->controls()->reverseEntry($accrual, $this->date(2, 1), $this->admin->id));

        $this->controls()->closeMonth($this->month(1), $this->admin->id);
        $this->controls()->closeMonth($this->month(2), $this->admin->id);
        $this->controls()->closeMonth($this->month(3), $this->admin->id);
        $this->expectRefusal(fn () => $this->controls()->reverseEntry($accrual, $this->date(3, 1), $this->admin->id));

        $system = $this->manual('571', '758', 1000, $this->date(4));
        $system->forceFill(['is_system_generated' => true])->save();
        $this->expectRefusal(fn () => $this->controls()->reverseEntry($system, $this->date(4, 20), $this->admin->id));
    }

    private function expectRefusal(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected a refusal.');
        } catch (RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    public function test_confirming_without_the_review_is_refused(): void
    {
        $this->post(route('admin.accounting-periods.close', $this->month(1)))->assertSessionHasErrors('reviewed');
        $this->assertFalse($this->month(1)->is_closed);

        $accrual = $this->manual('661', '408', 1000, $this->date(1));
        $this->post(route('admin.journal-entries.reverse', $accrual), ['date' => $this->date(2, 1)])->assertSessionHasErrors('reviewed');
        $this->assertFalse($accrual->fresh()->is_reversed);
    }

    public function test_the_previews_show_the_real_result_and_leave_nothing_behind(): void
    {
        $accrual = $this->manual('661', '408', 120000, $this->date(1, 31));
        $entries = JournalEntry::count();

        $this->get(route('admin.accounting-periods.preview-close', $this->month(1)))
            ->assertOk()->assertSee('data-ok="1"', false)->assertSee(format_amount(120000));
        $this->assertFalse($this->month(1)->is_closed);

        // February is refused, and the preview says why.
        $this->get(route('admin.accounting-periods.preview-close', $this->month(2)))
            ->assertOk()->assertSee('data-ok="0"', false)->assertSee($this->month(1)->name);

        $this->post(route('admin.journal-entries.preview-reverse', $accrual), ['date' => $this->date(2, 1)])
            ->assertOk()->assertSee('data-ok="1"', false)->assertSee('408');
        $this->assertSame($entries, JournalEntry::count());
        $this->assertFalse($accrual->fresh()->is_reversed);
    }

    public function test_the_routes_close_and_reopen_and_the_pages_render(): void
    {
        $this->post(route('admin.accounting-periods.close', $this->month(1)), ['reviewed' => 1])->assertSessionHas('success');
        $this->assertTrue($this->month(1)->is_closed);

        $this->get(route('admin.accounting-periods.index', $this->year))->assertOk()
            ->assertSee(__('Reopen'))->assertSee(__('Close month'))->assertSee('review-dialog', false);

        $this->post(route('admin.accounting-periods.reopen', $this->month(1)), ['reviewed' => 1])->assertSessionHasErrors('reason');
        $this->post(route('admin.accounting-periods.reopen', $this->month(1)), ['reviewed' => 1, 'reason' => 'Late invoice'])->assertSessionHas('success');
        $this->assertFalse($this->month(1)->is_closed);
        $this->assertStringContainsString('Late invoice', $this->month(1)->closing_note);

        $accrual = $this->manual('661', '408', 1000, $this->date(1));
        $this->get(route('admin.journal-entries.show', $accrual))->assertOk()->assertSee('reverse-form', false);
        $this->get(route('admin.fiscal-years.index'))->assertOk()->assertSee(route('admin.accounting-periods.index', $this->year), false);
    }

    /** A month still running cannot be closed (paxhitestbed round 4, U10). */
    public function test_a_month_still_running_cannot_be_closed(): void
    {
        $this->travelTo(now()->startOfYear()->addMonths(2)->day(15)->setTime(10, 0));   // 15 March
        $this->controls()->closeMonth($this->month(1), $this->admin->id);
        $this->controls()->closeMonth($this->month(2), $this->admin->id);

        $this->expectRefusal(fn () => $this->controls()->closeMonth($this->month(3), $this->admin->id));
        $this->assertFalse((bool) $this->month(3)->fresh()->is_closed);

        try {
            $this->controls()->closeMonth($this->month(3), $this->admin->id);
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('still running', $e->getMessage());
        }

        $this->travelTo(now()->startOfYear()->addMonths(3)->day(1)->setTime(8, 0));        // 1 April
        $this->controls()->closeMonth($this->month(3), $this->admin->id);
        $this->assertTrue((bool) $this->month(3)->fresh()->is_closed);
    }

    /** A running month closed before this rule existed: a receipt is refused in words, never a 500 (U10). */
    public function test_a_receipt_into_a_closed_running_month_is_refused_in_words(): void
    {
        $this->travelTo(now()->startOfYear()->addMonths(2)->day(15)->setTime(10, 0));
        AccountingPeriod::where('fiscal_year_id', $this->year->id)->where('period_number', '<=', 3)->update(['is_closed' => true]);

        $category = IncomeCategory::create(['branch_id' => $this->branch->id, 'title' => 'Hall hire', 'slug' => 'hall-hire', 'status' => true]);
        DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => 'income', 'category_id' => $category->id,
            'debit_account_id' => $this->a['571']->id, 'credit_account_id' => $this->a['758']->id, 'status' => 'active']);

        $response = $this->post(route('admin.account.income.store'), ['category_id' => $category->id, 'title' => 'Hall', 'amount' => 75000, 'date' => now()->toDateString()]);

        $this->assertTrue($response->getStatusCode() < 500, "no server error: ".($response->exception ? get_class($response->exception).": ".$response->exception->getMessage()." @ ".$response->exception->getFile().":".$response->exception->getLine() : ""));
        $response->assertSessionHas('error', fn ($m) => str_contains($m, 'closed'));
        $this->assertSame(0, Income::count(), 'nothing half-saved');
    }


    public function test_a_long_description_leaves_room_for_the_whole_reason(): void
    {
        $accrual = $this->manual('661', '408', 120000, $this->date(1, 31));
        \Illuminate\Support\Facades\DB::table('journal_entries')->where('id', $accrual->id)->update(['description' => str_repeat('Electricity of the boarding house. ', 7)]);
        $reason = str_repeat('The bill was for the other school. ', 5).'End.';

        $this->post(route('admin.journal-entries.reverse', $accrual), ['date' => $this->date(2, 1), 'reason' => $reason, 'reviewed' => 1])->assertSessionHasNoErrors();
        $said = JournalEntry::where('reversed_entry_id', $accrual->id)->sole()->description;
        $this->assertStringContainsString($accrual->entry_number, $said);
        $this->assertStringEndsWith('('.$reason.')', $said);
        $this->assertLessThanOrEqual(255, mb_strlen($said));
    }
}
