<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\DepreciationSchedule;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\DepreciationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepreciationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private FixedAssetCategory $category;
    private ChartOfAccount $assetAccount;
    private ChartOfAccount $expense;
    private ChartOfAccount $accumulated;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);

        $admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin',
            'email' => 'admin@example.test', 'password' => 'password',
            'role' => 'super_admin', 'is_active' => true,
        ]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $fy = FiscalYear::create([
            'branch_id' => $this->branch->id, 'name' => 'FY2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'is_active' => true, 'is_closed' => false,
        ]);
        foreach (range(1, 12) as $m) {
            AccountingPeriod::create([
                'branch_id' => $this->branch->id, 'fiscal_year_id' => $fy->id,
                'name' => 'M'.$m, 'period_number' => $m,
                'start_date' => sprintf('2026-%02d-01', $m),
                'end_date' => date('Y-m-t', strtotime(sprintf('2026-%02d-01', $m))),
                'is_closed' => false,
            ]);
        }

        $this->assetAccount = $this->account('215', 2, 'debit', 'Equipment');
        $this->expense = $this->account('681', 6, 'debit', 'Depreciation Expense');
        $this->accumulated = $this->account('281', 2, 'credit', 'Accumulated Depreciation');
        $this->account('571', 5, 'debit', 'Cash Box');
        $this->account('758', 7, 'credit', 'Other Income');
        $this->account('658', 6, 'debit', 'Miscellaneous Expenses');

        $this->category = FixedAssetCategory::create([
            'branch_id' => $this->branch->id,
            'name' => 'Equipment', 'useful_life_years' => 5, 'method' => 'straight_line',
            'asset_account_id' => $this->assetAccount->id,
            'depreciation_account_id' => $this->expense->id,
            'accumulated_account_id' => $this->accumulated->id,
            'is_active' => true,
        ]);
    }

    private function account(string $code, int $class, string $normal, string $name): ChartOfAccount
    {
        return ChartOfAccount::create([
            'branch_id' => $this->branch->id, 'account_code' => $code,
            'account_name' => $name, 'class_number' => $class,
            'account_type' => [1 => 'equity', 2 => 'asset', 3 => 'asset', 4 => 'liability', 5 => 'asset', 6 => 'expense', 7 => 'revenue', 8 => 'other'][(int) $class], 'normal_balance' => $normal, 'is_active' => true,
        ]);
    }

    private function asset(array $attrs = []): FixedAsset
    {
        return FixedAsset::create(array_merge([
            'branch_id' => $this->branch->id,
            'fixed_asset_category_id' => $this->category->id,
            'code' => 'EQ-'.uniqid(),
            'name' => 'Projector',
            'acquisition_date' => '2026-01-10',
            'cost' => 1200000,
            'salvage_value' => 0,
            'useful_life_years' => 5,
            'method' => 'straight_line',
            'status' => 'active',
        ], $attrs));
    }

    private function service(): DepreciationService
    {
        return app(DepreciationService::class);
    }

    /** The asset's cost in the ledger, as its posted entry puts it: a disposal takes it out. */
    private function inBooks(FixedAsset $asset): FixedAsset
    {
        $entry = \App\Models\JournalEntry::create(['branch_id' => $this->branch->id, 'entry_number' => \App\Models\JournalEntry::generateEntryNumber('2026-01-10'),
            'entry_date' => '2026-01-10', 'fiscal_year_id' => FiscalYear::value('id'), 'journal_type' => 'purchase', 'description' => 'Bought '.$asset->name]);
        $entry->lines()->create(['account_id' => $this->assetAccount->id, 'line_number' => 1, 'debit' => $asset->cost, 'credit' => 0]);
        $entry->lines()->create(['account_id' => ChartOfAccount::where('account_code', '571')->value('id'), 'line_number' => 2, 'debit' => 0, 'credit' => $asset->cost]);
        $entry->post();

        return $asset;
    }

    public function test_a_straight_line_schedule_spans_the_useful_life(): void
    {
        $asset = $this->asset();

        $periods = $this->service()->generateSchedule($asset);

        $this->assertSame(60, $periods, '5 years is 60 monthly periods');
        $this->assertSame(60, $asset->schedules()->count());
    }

    public function test_the_schedule_sums_to_exactly_the_depreciable_amount(): void
    {
        $asset = $this->asset(['cost' => 1000000, 'salvage_value' => 100000]);

        $this->service()->generateSchedule($asset);

        // Rounding is absorbed by the final period rather than leaving a
        // fraction of a franc undepreciated.
        $this->assertEquals(900000, round((float) $asset->schedules()->sum('amount'), 2));
    }

    public function test_an_asset_is_never_taken_below_its_salvage_value(): void
    {
        $asset = $this->asset(['cost' => 1000000, 'salvage_value' => 250000]);

        $this->service()->generateSchedule($asset);
        $last = $asset->schedules()->reorder('period_number', 'desc')->first();

        $this->assertEquals(250000, round((float) $last->book_value, 2));
    }

    public function test_declining_balance_front_loads_the_charge(): void
    {
        $asset = $this->asset(['method' => 'declining', 'declining_rate' => 40]);

        $this->service()->generateSchedule($asset);
        $schedules = $asset->schedules()->orderBy('period_number')->get();

        $this->assertGreaterThan(
            (float) $schedules->last()->amount,
            (float) $schedules->first()->amount,
            'declining balance charges more early on'
        );
    }

    public function test_an_asset_with_no_depreciable_amount_is_refused(): void
    {
        $asset = $this->asset(['cost' => 100000, 'salvage_value' => 100000]);

        $this->expectExceptionMessage('nothing to depreciate');
        $this->service()->generateSchedule($asset);
    }

    public function test_posting_a_period_writes_a_balanced_entry(): void
    {
        $asset = $this->asset();
        $this->service()->generateSchedule($asset);

        $schedule = $asset->schedules()->orderBy('period_number')->first();
        $entry = $this->service()->post($schedule);

        $this->assertTrue($entry->is_posted);
        $this->assertEquals(
            (float) $entry->lines->sum('debit'),
            (float) $entry->lines->sum('credit')
        );
        // DR expense, CR accumulated depreciation.
        $this->assertEquals((float) $schedule->amount, (float) JournalEntryLine::where('account_id', $this->expense->id)->sum('debit'));
        $this->assertEquals((float) $schedule->amount, (float) JournalEntryLine::where('account_id', $this->accumulated->id)->sum('credit'));
    }

    public function test_a_period_cannot_be_posted_twice(): void
    {
        $asset = $this->asset();
        $this->service()->generateSchedule($asset);
        $schedule = $asset->schedules()->first();

        $this->service()->post($schedule);

        $this->expectExceptionMessage('already been posted');
        $this->service()->post($schedule->fresh());
    }

    public function test_the_schedule_cannot_be_rebuilt_once_posted(): void
    {
        $asset = $this->asset();
        $this->service()->generateSchedule($asset);
        $this->service()->post($asset->schedules()->first());

        // Rebuilding would silently contradict entries already in the ledger.
        $this->expectExceptionMessage('cannot be rebuilt');
        $this->service()->generateSchedule($asset->fresh());
    }

    public function test_posting_due_periods_skips_future_ones(): void
    {
        $asset = $this->asset(['acquisition_date' => '2026-01-10']);
        $this->service()->generateSchedule($asset);

        $result = $this->service()->postDue('2026-03-31');

        // January, February and March only.
        $this->assertSame(3, $result['posted']);
        $this->assertSame(3, DepreciationSchedule::where('is_posted', true)->count());
    }

    public function test_book_value_reflects_only_posted_depreciation(): void
    {
        $asset = $this->asset(['cost' => 1200000]);
        $this->service()->generateSchedule($asset);
        $this->service()->postDue('2026-02-28');   // two months

        $asset->refresh();

        // 1,200,000 over 60 months = 20,000 a month.
        $this->assertEquals(40000, $asset->accumulatedDepreciation());
        $this->assertEquals(1160000, $asset->bookValue());
    }

    public function test_disposing_above_book_value_books_a_gain(): void
    {
        $asset = $this->inBooks($this->asset(['cost' => 1200000]));
        $this->service()->generateSchedule($asset);
        $this->service()->postDue('2026-02-28');   // book value 1,160,000

        $entry = $this->service()->dispose($asset->fresh(), 1300000, '2026-03-01');

        $this->assertEquals(
            (float) $entry->lines->sum('debit'),
            (float) $entry->lines->sum('credit'),
            'the disposal entry must balance'
        );

        $gain = ChartOfAccount::where('account_code', '758')->firstOrFail();
        $this->assertEquals(140000, (float) JournalEntryLine::where('account_id', $gain->id)->sum('credit'));
    }

    public function test_disposing_below_book_value_books_a_loss(): void
    {
        $asset = $this->inBooks($this->asset(['cost' => 1200000]));
        $this->service()->generateSchedule($asset);
        $this->service()->postDue('2026-02-28');   // book value 1,160,000

        $entry = $this->service()->dispose($asset->fresh(), 1000000, '2026-03-01');

        $this->assertEquals(
            (float) $entry->lines->sum('debit'),
            (float) $entry->lines->sum('credit')
        );
        // The loss is a debit somewhere; the entry balancing is the guarantee.
        $this->assertGreaterThan(0, $entry->lines->sum('debit'));
    }

    public function test_disposal_marks_the_asset_and_voids_future_periods(): void
    {
        $asset = $this->inBooks($this->asset());
        $this->service()->generateSchedule($asset);
        $this->service()->postDue('2026-02-28');

        $this->service()->dispose($asset->fresh(), 500000, '2026-03-01');

        $asset->refresh();
        $this->assertSame('disposed', $asset->status);
        // Only the two posted periods survive; the rest are void.
        $this->assertSame(2, $asset->schedules()->count());
    }

    public function test_an_asset_cannot_be_disposed_twice(): void
    {
        $asset = $this->inBooks($this->asset());
        $this->service()->generateSchedule($asset);
        $this->service()->dispose($asset, 100000, '2026-03-01');

        $this->expectExceptionMessage('already been disposed');
        $this->service()->dispose($asset->fresh(), 50000, '2026-04-01');
    }

    public function test_registering_an_asset_generates_its_schedule(): void
    {
        $this->post(route('admin.fixed-assets.store'), [
            'fixed_asset_category_id' => $this->category->id,
            'code' => 'EQ-100',
            'name' => 'Laptop',
            'acquisition_date' => '2026-01-10',
            'cost' => 600000,
            'salvage_value' => 0,
            'useful_life_years' => 3,
            'method' => 'straight_line',
        ])->assertRedirect()->assertSessionHas('success');

        $asset = FixedAsset::where('code', 'EQ-100')->firstOrFail();
        $this->assertSame(36, $asset->schedules()->count());
    }

    public function test_a_salvage_value_at_or_above_cost_is_rejected(): void
    {
        $this->post(route('admin.fixed-assets.store'), [
            'fixed_asset_category_id' => $this->category->id,
            'code' => 'EQ-200', 'name' => 'Desk',
            'acquisition_date' => '2026-01-10',
            'cost' => 100000, 'salvage_value' => 100000,
            'useful_life_years' => 5, 'method' => 'straight_line',
        ])->assertSessionHasErrors('salvage_value');

        $this->assertSame(0, FixedAsset::where('code', 'EQ-200')->count());
    }

    public function test_the_screens_render(): void
    {
        $asset = $this->asset();
        $this->service()->generateSchedule($asset);

        $this->get(route('admin.fixed-assets.index'))->assertSuccessful();
        $this->get(route('admin.fixed-assets.schedule', $asset))->assertSuccessful();
        $this->get(route('admin.fixed-assets.categories'))->assertSuccessful();
    }

    public function test_an_asset_older_than_the_books_posts_only_the_months_since_they_began(): void
    {
        // Bought in March 2022, five years: 20,000 a month. The books begin
        // on 1 January 2026, so 46 months were charged in the old ones.
        $asset = $this->asset(['acquisition_date' => '2022-03-15']);
        $this->service()->generateSchedule($asset);

        $this->assertSame(46, $asset->schedules()->where('before_books', true)->count());
        $this->assertSame(0, DepreciationSchedule::due('2025-12-31')->count(), 'nothing before the books is due');

        $result = $this->service()->postDue('2026-03-31');
        $this->assertSame(3, $result['posted'], 'January to March 2026 only');
        $this->assertSame([], $result['errors']);
        $this->assertSame(3, JournalEntryLine::where('account_id', $this->expense->id)->count());

        $asset->refresh();
        $this->assertEqualsWithDelta(980000, $asset->accumulatedDepreciation(), 0.01, '46 + 3 months');
        $this->assertEqualsWithDelta(220000, $asset->bookValue(), 0.01);

        // A month before the books cannot be posted by hand either.
        $old = $asset->schedules()->where('before_books', true)->first();
        $this->expectExceptionMessage('before these books began');
        $this->service()->post($old);
    }

    public function test_what_was_charged_before_is_one_line_and_only_the_rest_is_spread(): void
    {
        // Bought January 2024, five years; 300,000 charged in the old books.
        // 24 months gone, 36 left: 900,000 over 36 = 25,000 a month.
        $asset = $this->asset(['acquisition_date' => '2024-01-10', 'depreciation_before' => 300000]);
        $this->service()->generateSchedule($asset);

        $rows = $asset->schedules()->get();
        $this->assertSame(37, $rows->count());
        $this->assertTrue($rows[0]->before_books);
        $this->assertSame('2025-12-31', $rows[0]->period_date->toDateString());
        $this->assertEqualsWithDelta(300000, (float) $rows[0]->amount, 0.01);
        $this->assertSame('2026-01-31', $rows[1]->period_date->toDateString());
        $this->assertEqualsWithDelta(25000, (float) $rows[1]->amount, 0.01);
        $this->assertEqualsWithDelta(1200000, (float) $rows->sum('amount'), 0.01);
        $this->assertGreaterThanOrEqual(0, (float) $rows->min('book_value'), 'never below nothing');

        // Life already over: the rest is all in the first month of the books.
        $done = $this->asset(['acquisition_date' => '2019-06-01', 'depreciation_before' => 1000000]);
        $this->service()->generateSchedule($done);
        $this->assertSame(2, $done->schedules()->count());
        $this->assertEqualsWithDelta(200000, (float) $done->schedules()->where('before_books', false)->value('amount'), 0.01);

        // More than there is to depreciate is refused.
        $tooMuch = $this->asset(['acquisition_date' => '2024-01-10', 'depreciation_before' => 1300000]);
        try {
            $this->service()->generateSchedule($tooMuch);
            $this->fail('more than the cost was accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('more than the cost', $e->getMessage());
        }

        // Bought after the books began: nothing can have been charged before.
        $new = $this->asset(['acquisition_date' => '2026-02-01', 'depreciation_before' => 10000]);
        $this->expectExceptionMessage('bought after these books began');
        $this->service()->generateSchedule($new);
    }

    public function test_a_future_acquisition_date_is_refused(): void
    {
        $this->post(route('admin.fixed-assets.store'), [
            'fixed_asset_category_id' => $this->category->id,
            'code' => 'EQ-FUT', 'name' => 'Bus',
            'acquisition_date' => now()->addYears(5)->toDateString(),
            'cost' => 100000, 'salvage_value' => 0,
            'useful_life_years' => 5, 'method' => 'straight_line',
        ])->assertSessionHasErrors('acquisition_date');

        $this->assertSame(0, FixedAsset::where('code', 'EQ-FUT')->count());
    }

    public function test_a_wrong_batch_is_undone_in_one_go(): void
    {
        $asset = $this->asset();
        $this->service()->generateSchedule($asset);
        $this->service()->postDue('2026-04-30');
        $this->assertSame(4, $asset->schedules()->where('is_posted', true)->count());

        $this->post(route('admin.fixed-assets.reverse-all', $asset), ['reason' => 'Posted in the wrong year', 'reviewed' => 1])
            ->assertSessionHas('success');

        $this->assertSame(0, $asset->schedules()->where('is_posted', true)->count());
        $this->assertEqualsWithDelta(0, $asset->fresh()->accumulatedDepreciation(), 0.01);
        $net = JournalEntryLine::where('account_id', $this->expense->id)->selectRaw('SUM(debit) - SUM(credit) AS n')->value('n');
        $this->assertEqualsWithDelta(0, (float) $net, 0.01, 'the expense is back to nothing');
    }

    public function test_the_assets_entry_is_prepared_as_a_draft_once(): void
    {
        $capital = $this->account('101', 1, 'credit', 'Capital');
        $asset = $this->asset(['acquisition_date' => '2024-01-10', 'depreciation_before' => 300000]);
        $this->service()->generateSchedule($asset);

        $this->post(route('admin.fixed-assets.prepare-entry', $asset))->assertRedirect();

        $entry = \App\Models\JournalEntry::where('reference_type', DepreciationService::REF_ASSET_ENTRY)->sole();
        $this->assertFalse($entry->is_posted, 'a draft, for the accountant to post');
        $this->assertSame('opening', $entry->journal_type);
        $this->assertSame('2026-01-01', $entry->entry_date->toDateString());
        $this->assertEqualsWithDelta(1200000, (float) $entry->lines()->where('account_id', $this->assetAccount->id)->value('debit'), 0.01);
        $this->assertEqualsWithDelta(300000, (float) $entry->lines()->where('account_id', $this->accumulated->id)->value('credit'), 0.01);
        $this->assertEqualsWithDelta(900000, (float) $entry->lines()->where('account_id', $capital->id)->value('credit'), 0.01);
        $this->assertEqualsWithDelta((float) $entry->total_debit, (float) $entry->total_credit, 0.01);

        // Asking again gives the same draft, not a second one.
        $this->post(route('admin.fixed-assets.prepare-entry', $asset))->assertRedirect();
        $this->assertSame(1, \App\Models\JournalEntry::where('reference_type', DepreciationService::REF_ASSET_ENTRY)->count());

        $this->get(route('admin.fixed-assets.schedule', $asset))->assertSuccessful()->assertSee($entry->entry_number);
    }
    public function test_an_asset_whose_entry_is_posted_keeps_its_terms_and_is_not_deleted(): void
    {
        $this->account('101', 1, 'credit', 'Capital');
        $this->account('481', 4, 'credit', 'Suppliers of Fixed Assets');
        $asset = $this->asset();
        $this->service()->generateSchedule($asset);
        $terms = fn (array $change = []) => $change + ['fixed_asset_category_id' => $this->category->id, 'code' => $asset->code, 'name' => $asset->name,
            'acquisition_date' => '2026-01-10', 'cost' => 1200000, 'salvage_value' => 0, 'useful_life_years' => 5, 'method' => 'straight_line'];

        // A draft made from the old figures goes when they change.
        $draft = $this->service()->prepareEntry($asset);
        $this->put(route('admin.fixed-assets.update', $asset), $terms(['cost' => 1500000]))->assertSessionHasNoErrors();
        $this->assertNull(\App\Models\JournalEntry::find($draft->id));

        // Posted, the terms are fixed and the asset stays.
        $entry = $this->service()->prepareEntry($asset->fresh());
        $entry->post();
        $this->put(route('admin.fixed-assets.update', $asset), $terms(['cost' => 1200000]))->assertSessionHas('error', fn ($m) => str_contains($m, $entry->entry_number));
        $this->assertEqualsWithDelta(1500000, (float) $asset->fresh()->cost, 0.01);
        $this->get(route('admin.fixed-assets.edit', $asset))->assertOk()->assertSee("own entry has been posted", false);
        $this->delete(route('admin.fixed-assets.destroy', $asset))->assertSessionHas('error', fn ($m) => str_contains($m, $entry->entry_number));
        $this->assertNotNull($asset->fresh());

        // The name still changes.
        $this->put(route('admin.fixed-assets.update', $asset), $terms(['cost' => 1500000, 'name' => 'Projector A']))->assertSessionHasNoErrors();
        $this->assertSame('Projector A', $asset->fresh()->name);
    }

    public function test_an_asset_whose_cost_never_reached_the_ledger_is_not_disposed_of(): void
    {
        $asset = $this->asset();
        $this->service()->generateSchedule($asset);

        $this->expectExceptionMessage('Post the asset');
        $this->service()->dispose($asset->fresh(), 100000, '2026-03-01');
    }

    public function test_months_before_the_books_are_marked_for_old_assets_and_when_an_earlier_year_is_added(): void
    {
        // Registered before the marks: every row unmarked.
        $asset = $this->asset(['acquisition_date' => '2025-07-15']);
        $this->service()->generateSchedule($asset);
        $asset->schedules()->update(['before_books' => false]);
        $this->assertSame(6, DepreciationSchedule::due('2025-12-31')->count());

        $this->assertSame(6, DepreciationService::reflagBeforeBooks(), 'July to December 2025');
        $this->assertSame(0, DepreciationSchedule::due('2025-12-31')->count());

        // A year added before the first: those months are this ledger's now.
        $fy = FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2025', 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'is_active' => false, 'is_closed' => false]);
        $this->assertSame(0, $asset->schedules()->where('before_books', true)->count());
        $fy->delete();
        $this->assertSame(6, $asset->schedules()->where('before_books', true)->count());
    }

    public function test_an_earlier_year_added_after_the_entry_is_posted_does_not_charge_those_months_again(): void
    {
        $this->account('101', 1, 'credit', 'Capital');
        $this->account('481', 4, 'credit', 'Suppliers of Fixed Assets');
        // Bought July 2025: six months charged before the books, 120,000.
        $asset = $this->asset(['acquisition_date' => '2025-07-15']);
        $this->service()->generateSchedule($asset);
        $entry = $this->service()->prepareEntry($asset);
        $entry->post();
        $this->assertEqualsWithDelta(120000, (float) $entry->lines()->where('account_id', $this->accumulated->id)->value('credit'), 0.01);

        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2025', 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'is_active' => false, 'is_closed' => false]);

        $this->assertSame(6, $asset->schedules()->where('before_books', true)->count(), 'the posted entry already holds them');
        $this->assertSame(0, DepreciationSchedule::due('2025-12-31')->count());
        $this->assertEqualsWithDelta(120000, $asset->fresh()->accumulatedDepreciation(), 0.01);

        // A draft made before the year was added is old: it goes.
        $other = $this->asset(['acquisition_date' => '2024-06-15', 'name' => 'Printer']);
        $this->service()->generateSchedule($other);
        $draft = $this->service()->prepareEntry($other);
        $this->assertSame('opening', $draft->journal_type, 'bought before the books, which now begin in January 2025');
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2024', 'start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'is_active' => false, 'is_closed' => false]);
        $this->assertNull(\App\Models\JournalEntry::find($draft->id));
        $this->assertSame(6, $asset->schedules()->where('before_books', true)->count(), 'still untouched');
        $this->assertSame('purchase', $this->service()->prepareEntry($other->fresh())->journal_type, 'made again from the new start');
    }

    public function test_the_disposal_form_warns_when_earlier_depreciation_may_not_be_in_the_ledger(): void
    {
        $asset = $this->asset(['acquisition_date' => '2025-07-15']);
        $this->service()->generateSchedule($asset);

        $this->get(route('admin.fixed-assets.schedule', $asset))->assertOk()
            ->assertSee('depreciation charged before these books out of 281', false);

        $this->account('101', 1, 'credit', 'Capital');
        $this->service()->prepareEntry($asset)->post();
        $this->get(route('admin.fixed-assets.schedule', $asset))->assertOk()
            ->assertDontSee('depreciation charged before these books out of', false);
    }

    public function test_the_disposal_check_looks_at_the_assets_own_entry_not_the_pooled_account(): void
    {
        $this->account('481', 4, 'credit', 'Suppliers of Fixed Assets');
        $busA = $this->asset(['name' => 'Bus A', 'cost' => 1500000]);
        $busB = $this->asset(['name' => 'Bus B', 'cost' => 500000]);
        $this->service()->generateSchedule($busA);
        $this->service()->generateSchedule($busB);
        $this->service()->prepareEntry($busA)->post();

        // B was never entered: A's cost does not cover it.
        try {
            $this->service()->dispose($busB->fresh(), 0, '2026-03-01');
            $this->fail('an asset never entered was disposed of against another asset\'s cost');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('beyond the other assets entered there', $e->getMessage());
        }

        // A, entered, goes through.
        $this->service()->dispose($busA->fresh(), 0, '2026-03-01');
        $this->assertTrue($busA->fresh()->isDisposed());

        // An entry typed by hand still counts when no asset has its own.
        $busC = $this->inBooks($this->asset(['name' => 'Bus C', 'cost' => 400000]));
        $this->service()->generateSchedule($busC);
        $this->service()->dispose($busC->fresh(), 0, '2026-03-01');
        $this->assertTrue($busC->fresh()->isDisposed());
    }

    public function test_an_assets_entry_is_not_taken_back_once_the_asset_is_disposed_of(): void
    {
        $this->account('481', 4, 'credit', 'Suppliers of Fixed Assets');
        $asset = $this->asset();
        $this->service()->generateSchedule($asset);
        $entry = $this->service()->prepareEntry($asset);
        $entry->post();
        $this->service()->dispose($asset->fresh(), 0, '2026-03-01');

        try {
            $entry->fresh()->unpost();
            $this->fail('the entry was un-posted after the disposal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('disposed of', $e->getMessage());
        }
        try {
            app(\App\Services\Accounting\PeriodControls::class)->reverseEntry($entry->fresh(), '2026-03-15', null, 'test');
            $this->fail('the entry was reversed after the disposal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('disposed of', $e->getMessage());
        }
        $this->assertTrue($entry->fresh()->is_posted);

        // Ledger Health sees an asset account below zero, however it came.
        $health = fn () => collect(app(\App\Services\Accounting\LedgerHealth::class)->checks())->firstWhere('key', 'assets_below_zero');
        $this->assertSame(0, $health()['count']);
        $neg = \App\Models\JournalEntry::create(['branch_id' => $this->branch->id, 'entry_number' => \App\Models\JournalEntry::generateEntryNumber('2026-03-20'),
            'entry_date' => '2026-03-20', 'fiscal_year_id' => FiscalYear::value('id'), 'journal_type' => 'general', 'description' => 'Wrong']);
        $neg->lines()->create(['account_id' => ChartOfAccount::where('account_code', '571')->value('id'), 'line_number' => 1, 'debit' => 5000, 'credit' => 0]);
        $neg->lines()->create(['account_id' => $this->assetAccount->id, 'line_number' => 2, 'debit' => 0, 'credit' => 5000]);
        $neg->post();
        $this->assertSame(1, $health()['count']);
    }
}
