<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\DepreciationSchedule;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\Accounting\PeriodControls;
use App\Services\DepreciationService;
use App\Services\PaymentAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * Fixed assets in the ledger, through the real screens: paxhitestbed's
 * scripts/fixed_assets_test.php ported (2026-11-25).
 *
 * An asset is bought, depreciated, a month reversed and charged again, the
 * due months posted twice (charged once), months closed and a late charge
 * filed on the day, then the asset sold at a gain into the bank; a second
 * asset is scrapped at a loss. After every step the ledger and the cash
 * books must have moved exactly as the step should move them, and nowhere
 * else (LedgerSteps).
 */
class FixedAssetLedgerTest extends TestCase
{
    use LedgerSteps;
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private FiscalYear $year;
    private array $a = [];
    private PaymentAccount $bank;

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

        foreach ([
            ['101', 'equity', 'credit', 'Capital'],
            ['244', 'asset', 'debit', 'Office equipment'],
            ['284', 'asset', 'credit', 'Accumulated depreciation'],
            ['521', 'asset', 'debit', 'Bank'],
            ['571', 'asset', 'debit', 'Cash'],
            ['681', 'expense', 'debit', 'Depreciation'],
            ['758', 'revenue', 'credit', 'Other income'],
            ['812', 'expense', 'debit', 'Book value of disposals'],
            ['822', 'revenue', 'credit', 'Disposal proceeds'],
        ] as [$code, $type, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => (int) $code[0], 'account_type' => $type, 'normal_balance' => $normal, 'account_category' => 'detail', 'is_active' => true]);
        }

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Bank', 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
    }

    /** A hand entry through Journal Entries, with the bank book moved alongside when it touches 521. */
    private function handEntry(string $date, string $description, array $lines, float $bankMove = 0): void
    {
        $this->post(route('admin.journal-entries.store'), ['entry_date' => $date, 'journal_type' => 'general', 'description' => $description,
            'lines' => $lines])->assertRedirect();
        $this->post(route('admin.journal-entries.post', JournalEntry::latest('id')->firstOrFail()), ['reviewed' => 1])->assertSessionHas('success');

        $books = app(PaymentAccountService::class);
        if ($bankMove > 0) {
            $books->credit($this->bank->fresh(), $bankMove, ['transaction_date' => $date, 'title' => $description, 'reference_type' => 'deposit']);
        } elseif ($bankMove < 0) {
            $books->debit($this->bank->fresh(), -$bankMove, ['transaction_date' => $date, 'title' => $description, 'reference_type' => 'withdrawal']);
        }
    }

    private function buy(string $code, string $acquired, float $cost, int $years): FixedAsset
    {
        $this->post(route('admin.fixed-assets.store'), [
            'fixed_asset_category_id' => FixedAssetCategory::firstOrFail()->id, 'code' => $code, 'name' => 'Laptop '.$code,
            'acquisition_date' => $acquired, 'cost' => $cost, 'salvage_value' => 0, 'useful_life_years' => $years, 'method' => 'straight_line',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return FixedAsset::where('code', $code)->firstOrFail();
    }

    private function period(FixedAsset $asset, string $date): DepreciationSchedule
    {
        return $asset->schedules()->whereDate('period_date', $date)->firstOrFail();
    }

    public function test_an_assets_life_keeps_the_ledger_true(): void
    {
        $this->step('0. Capital paid into the bank', fn () => $this->handEntry('2026-01-02', 'Capital', [
            ['account_id' => $this->a['521']->id, 'debit' => 1000000], ['account_id' => $this->a['101']->id, 'credit' => 1000000],
        ], 1000000), ['521' => 1000000, '101' => -1000000], ['Bank' => 1000000]);

        // A category from its screen: where an asset and its depreciation are booked.
        $this->post(route('admin.fixed-assets.categories.store'), ['name' => 'Computers', 'useful_life_years' => 3, 'method' => 'straight_line',
            'asset_account_id' => $this->a['244']->id, 'depreciation_account_id' => $this->a['681']->id, 'accumulated_account_id' => $this->a['284']->id,
        ])->assertSessionHasNoErrors();

        $this->step('1. A laptop bought from the bank for 360,000', fn () => $this->handEntry('2026-01-15', 'Laptop', [
            ['account_id' => $this->a['244']->id, 'debit' => 360000], ['account_id' => $this->a['521']->id, 'credit' => 360000],
        ], -360000), ['244' => 360000, '521' => -360000], ['Bank' => -360000]);

        $this->step('2. Registering the asset builds its schedule and posts nothing', fn () => $this->buy('EQ-001', '2026-01-15', 360000, 3), []);
        $laptop = FixedAsset::where('code', 'EQ-001')->firstOrFail();
        $this->assertSame(36, $laptop->schedules()->count(), '3 years is 36 months');
        $this->assertEquals(360000, (float) $laptop->schedules()->sum('amount'), 'the schedule sums to the cost');
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], $laptop->schedules()->limit(3)->get()->map(fn ($s) => $s->period_date->toDateString())->all(),
            'February follows 31 January: no month is skipped');
        $this->assertEquals([10000.0], $laptop->schedules()->pluck('amount')->map(fn ($v) => (float) $v)->unique()->values()->all(), '10,000 a month');

        // ── One month's depreciation, reviewed ──
        $january = $this->period($laptop, '2026-01-31');
        $this->step('3a. Posting without the review is refused', function () use ($january) {
            $this->post(route('admin.depreciation.post', $january))->assertSessionHasErrors('reviewed');
        }, []);
        $this->step('3b. The review shows the entry it would write and saves nothing', function () use ($january) {
            $this->dryRun(route('admin.depreciation.post', $january))->assertOk()->assertSee('data-ok="1"', false)->assertSee('681')->assertSee('284');
        }, []);
        $this->assertFalse($january->fresh()->is_posted);

        $written = $this->step('3. January charged: Dr 681 / Cr 284, 10,000', function () use ($january) {
            $this->post(route('admin.depreciation.post', $january), ['reviewed' => 1])->assertSessionHas('success');
        }, ['681' => 10000, '284' => -10000]);
        $entry = $written->sole();
        $this->assertSame('depreciation', $entry->reference_type);
        $this->assertSame($january->id, (int) $entry->reference_id);
        $this->assertSame('2026-01-31', $entry->entry_date->toDateString(), 'dated on the last day of the month it charges');
        $this->assertTrue($entry->is_system_generated);
        $this->assertSame($entry->id, (int) $january->fresh()->journal_entry_id);
        $this->assertEquals(350000, $laptop->fresh()->bookValue());
        $this->assertTrue(AuditLog::where('action', 'depreciation_posted')->where('model_id', $january->id)->exists());

        $this->step('4. Posting January again charges nothing more', function () use ($january) {
            $this->post(route('admin.depreciation.post', $january), ['reviewed' => 1])->assertSessionHas('error');
        }, []);

        // ── Reversed, then charged again on the same row ──
        $reversal = $this->step('5. January reversed: the books are back where they were', function () use ($january) {
            app(DepreciationService::class)->reverse($january->fresh(), 'Charged before the laptop was in use');
        }, ['681' => -10000, '284' => 10000])->sole();
        $this->assertSame($entry->id, (int) $reversal->reversed_entry_id);
        $this->assertTrue($entry->fresh()->is_reversed);
        $this->assertSame('2026-01-31', $reversal->entry_date->toDateString(), 'taken out of the month it was charged in');
        $this->assertFalse($january->fresh()->is_posted);
        $this->assertNull($january->fresh()->journal_entry_id);
        $this->assertEquals(360000, $laptop->fresh()->bookValue(), 'back to cost');
        $this->assertTrue(AuditLog::where('action', 'depreciation_reversed')->where('model_id', $january->id)->exists(), 'the reversal is audited');
        $this->assertTrue(DepreciationSchedule::due()->whereKey($january->id)->exists(), 'after the reversal the month is due again');

        $this->step('6. Everything due posted: January again, then February to May', function () {
            $this->post(route('admin.fixed-assets.post-due'), ['reviewed' => 1])
                ->assertRedirect()->assertSessionHas('success')->assertSessionMissing('error');
        }, ['681' => 50000, '284' => -50000]);
        $this->assertSame(36, $laptop->schedules()->count(), 'the reversed month was charged on its own row, not a new one');
        $this->assertSame(5, $laptop->schedules()->where('is_posted', true)->count());
        $this->assertEquals(310000, $laptop->fresh()->bookValue());

        $this->step('7. Running it again charges nothing more', function () {
            $this->post(route('admin.fixed-assets.post-due'), ['reviewed' => 1])->assertRedirect();
        }, []);

        // ── Closed months: a late charge and a late reversal are filed on the day ──
        $may = $this->period($laptop, '2026-05-31');
        $this->step('8. May reversed while its month is open', fn () => app(DepreciationService::class)->reverse($may->fresh(), 'Wrong rate'),
            ['681' => -10000, '284' => 10000]);
        foreach (AccountingPeriod::whereDate('end_date', '<=', '2026-05-31')->orderBy('start_date')->get() as $month) {
            app(PeriodControls::class)->closeMonth($month, $this->admin->id);
        }

        $late = $this->step('9. May charged after May closed: filed on the day it is posted', function () use ($may) {
            $this->post(route('admin.depreciation.post', $may), ['reviewed' => 1])->assertSessionHas('success');
        }, ['681' => 10000, '284' => -10000])->sole();
        $this->assertSame('2026-06-20', $late->entry_date->toDateString());
        $this->assertStringContainsString('month closed', $late->description);
        $this->assertTrue($may->fresh()->is_posted, 'the period still reads as May');

        $april = $this->period($laptop, '2026-04-30');
        $lateReversal = $this->step('10. April reversed after April closed: the reversal is filed on the day', fn () => app(DepreciationService::class)->reverse($april->fresh(), 'Wrong rate'),
            ['681' => -10000, '284' => 10000])->sole();
        $this->assertSame('2026-06-20', $lateReversal->entry_date->toDateString());
        $this->step('11. And charged again, on the day', function () use ($april) {
            $this->post(route('admin.depreciation.post', $april), ['reviewed' => 1])->assertSessionHas('success');
        }, ['681' => 10000, '284' => -10000]);

        // ── The screens ──
        $this->get(route('admin.fixed-assets.index'))->assertOk();
        $this->get(route('admin.fixed-assets.schedule', $laptop))->assertOk()
            ->assertSee('data-review=', false)->assertSee('name="payment_account_id"', false)
            ->assertDontSee(__('Dispose of this asset and post the entry?'));
        $this->get(route('admin.fixed-assets.depreciation-report'))->assertOk()->assertSee('EQ-001');
        $this->get(route('admin.fixed-assets.register'))->assertOk()->assertSee('EQ-001');

        // ── Sold at a gain, into the bank ──
        $sale = ['disposal_date' => '2026-06-20', 'disposal_amount' => 380000, 'disposal_note' => 'Sold to a parent', 'payment_account_id' => $this->bank->id];
        $this->step('12a. A disposal dated before months already charged is refused', function () use ($laptop, $sale) {
            $this->post(route('admin.fixed-assets.dispose', $laptop), ['disposal_date' => '2026-03-15'] + $sale + ['reviewed' => 1])->assertSessionHas('error');
        }, []);
        $this->step('12b. Proceeds with no cash box or bank named are refused', function () use ($laptop, $sale) {
            $this->post(route('admin.fixed-assets.dispose', $laptop), ['payment_account_id' => null] + $sale + ['reviewed' => 1])->assertSessionHasErrors('payment_account_id');
        }, []);
        $this->step('12c. Disposing without the review is refused', function () use ($laptop, $sale) {
            $this->post(route('admin.fixed-assets.dispose', $laptop), $sale)->assertSessionHasErrors('reviewed');
        }, []);
        $this->step('12d. The review shows the disposal entry and saves nothing', function () use ($laptop, $sale) {
            $this->dryRun(route('admin.fixed-assets.dispose', $laptop), $sale)->assertOk()->assertSee('data-ok="1"', false)->assertSee('822')->assertSee('244');
        }, []);
        $this->assertSame('active', $laptop->fresh()->status);

        // Charged January to May: 50,000. Book value 310,000; 380,000 received.
        $disposal = $this->step('12. Sold for 380,000 into the bank: cost and depreciation cleared, 70,000 gain on 822', function () use ($laptop, $sale) {
            $this->post(route('admin.fixed-assets.dispose', $laptop), $sale + ['reviewed' => 1])->assertSessionHas('success');
        }, ['284' => 50000, '521' => 380000, '244' => -360000, '822' => -70000], ['Bank' => 380000])->sole();
        $this->assertSame('asset_disposal', $disposal->reference_type);
        $this->assertSame($laptop->id, (int) $disposal->reference_id);
        $laptop->refresh();
        $this->assertSame('disposed', $laptop->status);
        $this->assertSame(5, $laptop->schedules()->count(), 'the months not charged are void');
        $this->assertSame(1, PaymentAccountTransaction::where('reference_type', 'asset_disposal')->where('reference_id', $laptop->id)->count(), 'the bank book shows the money');
        $this->assertTrue(PaymentAccountTransaction::where('reference_type', 'asset_disposal')->firstOrFail()->isLinked(), 'and it belongs to the disposal');

        $this->step('13. Disposing of it again moves nothing', function () use ($laptop, $sale) {
            $this->post(route('admin.fixed-assets.dispose', $laptop), $sale + ['reviewed' => 1])->assertSessionHas('error');
        }, []);
        try {
            app(DepreciationService::class)->reverse($laptop->schedules()->firstOrFail());
            $this->fail('A disposed asset\'s depreciation cannot be reversed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('disposed', $e->getMessage());
        }
        $this->get(route('admin.fixed-assets.schedule', $laptop))->assertOk();

        // ── A second asset scrapped at a loss, nothing received ──
        $this->step('14. A printer acquired on 31 January, entered today for 120,000', fn () => $this->handEntry('2026-06-20', 'Printer', [
            ['account_id' => $this->a['244']->id, 'debit' => 120000], ['account_id' => $this->a['521']->id, 'credit' => 120000],
        ], -120000), ['244' => 120000, '521' => -120000], ['Bank' => -120000]);
        $printer = $this->buy('EQ-002', '2026-01-31', 120000, 1);
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], $printer->schedules()->limit(3)->get()->map(fn ($s) => $s->period_date->toDateString())->all(),
            'acquired on the 31st, February is still the next month');

        $this->step('15. Its five months due (January to May, closed) posted on the day', function () {
            $this->post(route('admin.fixed-assets.post-due'), ['reviewed' => 1])->assertSessionHas('success');
        }, ['681' => 50000, '284' => -50000]);

        $this->step('16. Scrapped for nothing: book value of 70,000 lost on 812, no cash book moves', function () use ($printer) {
            $this->post(route('admin.fixed-assets.dispose', $printer), ['disposal_date' => '2026-06-20', 'disposal_amount' => 0, 'reviewed' => 1])
                ->assertSessionHasNoErrors()->assertSessionHas('success');
        }, ['284' => 50000, '244' => -120000, '812' => 70000]);

        $this->assertEquals(0.0, $this->ledger()['244'] ?? 0.0, 'nothing left on the asset account');
        $this->assertEquals(0.0, $this->ledger()['284'] ?? 0.0, 'nothing left in accumulated depreciation');
    }
}
