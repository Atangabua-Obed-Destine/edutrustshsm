<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\RecurringJournalEntry;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\Accounting\PeriodControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Recurring entries in the ledger, through the real screens: paxhitestbed's
 * scripts/recurring_entries_test.php ported (2026-11-25).
 *
 * A template is made from its screen, reviewed and run into a draft, the
 * draft posted and reversed from Journal Entries; an auto-posting template
 * runs month by month (February after 31 January), is refused for a closed
 * month, skips it, and stops when paused. After every step the ledger must
 * have moved exactly as the step should move it (LedgerSteps).
 */
class RecurringEntryLedgerTest extends TestCase
{
    use LedgerSteps;
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private FiscalYear $year;
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-06-20 10:00'));

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->year = FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $this->year->generatePeriods();

        // Real account types: the template's account picker used to filter on
        // account_type = 'detail', which no real account has.
        foreach ([
            ['521', 'asset', 'debit', 'Bank'],
            ['616', 'expense', 'debit', 'Insurance'],
            ['622', 'expense', 'debit', 'Rent'],
        ] as [$code, $type, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => (int) $code[0], 'account_type' => $type, 'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }
        // A heading is never offered.
        ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => '62', 'account_name' => 'External services heading',
            'class_number' => 6, 'account_type' => 'expense', 'normal_balance' => 'debit', 'account_category' => 'heading', 'is_active' => true]);
    }

    private function make(string $title, string $start, string $debit, float $amount, bool $autoPost): RecurringJournalEntry
    {
        $this->post(route('admin.recurring-entries.store'), [
            'title' => $title, 'description' => $title, 'frequency' => 'monthly', 'start_date' => $start, 'auto_post' => $autoPost ? '1' : '0',
            'lines' => [
                ['account_id' => $this->a[$debit]->id, 'debit' => $amount, 'credit' => null, 'description' => $title],
                ['account_id' => $this->a['521']->id, 'debit' => null, 'credit' => $amount, 'description' => 'Standing order'],
            ],
        ])->assertSessionHasNoErrors();

        return RecurringJournalEntry::where('title', $title)->firstOrFail();
    }

    public function test_a_template_runs_into_the_ledger_and_can_be_undone(): void
    {
        // ── Made from the screen, with its accounts offered ──
        $create = $this->get(route('admin.recurring-entries.create'))->assertOk();
        $create->assertSee('622')->assertSee('521')->assertDontSee('External services heading');

        $rent = $this->make('Rent of the annex', '2026-06-01', '622', 250000, false);
        $this->assertSame([1, 2], $rent->lines->pluck('line_number')->map(fn ($n) => (int) $n)->all(), 'its two lines, numbered');
        $this->assertSame('2026-06-01', $rent->next_run_date->toDateString());

        foreach ([route('admin.recurring-entries.index'), route('admin.recurring-entries.show', $rent), route('admin.recurring-entries.edit', $rent)] as $url) {
            $this->get($url)->assertOk()->assertSee('Rent of the annex');
        }
        $this->get(route('admin.recurring-entries.show', $rent))->assertSee('data-review=', false);

        // ── Run, reviewed ──
        $this->step('1a. Running without the review is refused', function () use ($rent) {
            $this->post(route('admin.recurring-entries.process', $rent))->assertSessionHasErrors('reviewed');
        }, []);
        $this->step('1b. The review shows the entry it would write and saves nothing', function () use ($rent) {
            $this->dryRun(route('admin.recurring-entries.process', $rent))->assertOk()->assertSee('data-ok="1"', false)->assertSee('622');
        }, []);
        $this->assertSame(0, JournalEntry::count());

        $draft = $this->step('1. Run: a numbered draft for 250,000 dated on its run day; the ledger does not move', function () use ($rent) {
            $this->post(route('admin.recurring-entries.process', $rent), ['reviewed' => 1])->assertSessionHas('success');
        }, [], posted: false)->sole();
        $this->assertSame('2026-06-01', $draft->entry_date->toDateString());
        $this->assertSame('recurring_entry', $draft->reference_type);
        $this->assertSame($rent->id, (int) $draft->reference_id);
        $this->assertEquals(250000, (float) $draft->total_debit, 'a draft carries its totals');
        $this->assertFalse($draft->is_system_generated, 'the person\'s own entry, on a schedule');
        $this->assertSame($this->admin->id, (int) $draft->created_by);
        $rent->refresh();
        $this->assertSame('2026-07-01', $rent->next_run_date->toDateString(), 'the template moves on a month');
        $this->assertSame(1, $rent->runs_generated);
        $this->get(route('admin.recurring-entries.show', $rent))->assertSee($draft->entry_number);

        $this->step('2. Running it again before July writes nothing', function () use ($rent) {
            $this->post(route('admin.recurring-entries.process', $rent), ['reviewed' => 1])->assertSessionHas('error');
        }, []);

        $this->step('3. The draft posted from Journal Entries', function () use ($draft) {
            $this->post(route('admin.journal-entries.post', $draft), ['reviewed' => 1])->assertSessionHas('success');
        }, ['622' => 250000, '521' => -250000]);

        $reversal = $this->step('4. And reversed from Journal Entries, reviewed', function () use ($draft) {
            $this->post(route('admin.journal-entries.reverse', $draft), ['date' => '2026-06-20', 'reason' => 'Rent waived', 'reviewed' => 1])->assertRedirect();
        }, ['622' => -250000, '521' => 250000])->sole();
        $this->assertSame($draft->id, (int) $reversal->reversed_entry_id);
        $this->assertTrue($draft->fresh()->is_reversed);
        $this->assertTrue(AuditLog::where('action', 'journal_entry_reversed')->where('model_id', $draft->id)->exists(), 'the reversal is audited');
        $this->get(route('admin.recurring-entries.show', $rent))->assertSee(__('Reversed'));

        // ── Auto-posting, month by month ──
        $insurance = $this->make('Insurance', '2026-01-31', '616', 30000, true);

        $jan = $this->step('5. Everything due run, reviewed: January\'s insurance posts itself', function () {
            $this->post(route('admin.recurring-entries.process-all'), ['reviewed' => 1])->assertSessionHas('success');
        }, ['616' => 30000, '521' => -30000])->sole();
        $this->assertSame('2026-01-31', $jan->entry_date->toDateString());
        $this->assertSame('2026-02-28', $insurance->fresh()->next_run_date->toDateString(), 'February follows 31 January');

        $feb = $this->step('6. Run again: February, on its last day', function () {
            $this->post(route('admin.recurring-entries.process-all'), ['reviewed' => 1])->assertSessionHas('success');
        }, ['616' => 30000, '521' => -30000])->sole();
        $this->assertSame('2026-02-28', $feb->entry_date->toDateString());

        // ── A closed month is refused, not moved ──
        foreach (AccountingPeriod::whereDate('end_date', '<=', '2026-03-31')->orderBy('start_date')->get() as $month) {
            app(PeriodControls::class)->closeMonth($month, $this->admin->id);
        }
        $this->step('7a. The review says March is closed', function () use ($insurance) {
            $this->dryRun(route('admin.recurring-entries.process', $insurance))->assertOk()->assertSee('data-ok="0"', false)->assertSee('closed');
        }, []);
        $this->step('7. March\'s run is refused: its month is closed', function () use ($insurance) {
            $this->post(route('admin.recurring-entries.process', $insurance), ['reviewed' => 1])->assertSessionHas('error');
        }, []);
        $this->assertSame('2026-03-31', $insurance->fresh()->next_run_date->toDateString(), 'it waits on that run');
        $this->assertStringContainsString('closed', (string) session('error'));

        $this->post(route('admin.recurring-entries.skip-next', $insurance))->assertSessionHas('success');
        $apr = $this->step('8. March skipped: April runs', function () use ($insurance) {
            $this->post(route('admin.recurring-entries.process', $insurance), ['reviewed' => 1])->assertSessionHas('success');
        }, ['616' => 30000, '521' => -30000])->sole();
        $this->assertSame('2026-04-30', $apr->entry_date->toDateString());

        // ── Paused ──
        $this->post(route('admin.recurring-entries.pause', $insurance))->assertSessionHas('success');
        $this->step('9. A paused template writes nothing, even when run by hand', function () use ($insurance) {
            $this->post(route('admin.recurring-entries.process', $insurance), ['reviewed' => 1])->assertSessionHas('error');
            $this->post(route('admin.recurring-entries.process-all'), ['reviewed' => 1]);
        }, []);

        $this->assertSame(3, $insurance->fresh()->runs_generated);
        $this->assertSame(4, JournalEntry::where('reference_type', 'recurring_entry')->count());
    }
}
