<?php

namespace Tests\Feature\Finance;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Accounting review B1 and B2: a draft could only be posted or deleted, and a
 * line on a cash box's account said nothing about its account book.
 */
class JournalDraftTest extends TestCase
{
    use RefreshDatabase;

    private ChartOfAccount $cash;
    private ChartOfAccount $chalk;

    protected function setUp(): void
    {
        parent::setUp();
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin);
        $year = FiscalYear::create(['branch_id' => $branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true, 'is_closed' => false]);
        AccountingPeriod::create(['branch_id' => $branch->id, 'fiscal_year_id' => $year->id, 'name' => 'March', 'period_number' => 3,
            'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'is_closed' => false]);
        $make = fn ($code, $class, $type, $side) => ChartOfAccount::create(['branch_id' => $branch->id, 'account_code' => $code, 'account_name' => 'Account '.$code,
            'class_number' => $class, 'account_type' => $type, 'account_category' => 'detail', 'normal_balance' => $side, 'is_active' => true]);
        $this->cash = $make('571', 5, 'asset', 'debit');
        $this->chalk = $make('6055', 6, 'expense', 'debit');
    }

    private function lines(float $amount): array
    {
        return [
            ['account_id' => $this->chalk->id, 'debit' => $amount, 'credit' => ''],
            ['account_id' => $this->cash->id, 'debit' => '', 'credit' => $amount],
        ];
    }

    public function test_a_draft_is_edited_and_duplicated(): void
    {
        $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-03-10', 'journal_type' => 'general', 'description' => 'Chalk', 'lines' => $this->lines(9000)])
            ->assertRedirect();
        $draft = JournalEntry::sole();

        $this->get(route('admin.journal-entries.show', $draft))->assertOk()
            ->assertSee(route('admin.journal-entries.edit', $draft), false)
            ->assertSee(route('admin.journal-entries.create', ['copy' => $draft->id]), false);
        $this->get(route('admin.journal-entries.edit', $draft))->assertOk()->assertSee('9000');

        $this->put(route('admin.journal-entries.update', $draft), ['entry_date' => '2026-03-12', 'journal_type' => 'general', 'description' => 'Chalk and dusters', 'lines' => $this->lines(9500)])
            ->assertSessionHas('success');
        $draft->refresh();
        $this->assertSame('2026-03-12', $draft->entry_date->toDateString());
        $this->assertEqualsWithDelta(9500, (float) $draft->total_debit, 0.01);
        $this->assertSame(2, $draft->lines()->count());

        // Once posted, it is no longer edited.
        $draft->post();
        $this->get(route('admin.journal-entries.edit', $draft))->assertRedirect(route('admin.journal-entries.show', $draft));
        $this->put(route('admin.journal-entries.update', $draft), ['entry_date' => '2026-03-12', 'journal_type' => 'general', 'lines' => $this->lines(1)])
            ->assertSessionHas('error');
        $this->assertEqualsWithDelta(9500, (float) $draft->fresh()->total_debit, 0.01);

        // A copy opens with its lines, and saves as a new draft.
        $this->get(route('admin.journal-entries.create', ['copy' => $draft->id]))->assertOk()->assertSee('A copy of');
    }

    public function test_a_line_on_a_cash_box_account_says_it_will_not_reach_its_book(): void
    {
        PaymentAccount::create(['title' => 'Main cash box', 'account_type_id' => \App\Models\PaymentAccountType::create(['title' => 'Cash', 'slug' => 'cash-box', 'status' => true])->id,
            'chart_of_account_id' => $this->cash->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);

        $this->get(route('admin.journal-entries.create'))->assertOk()
            ->assertSee('Main cash box')
            ->assertSee('This entry will not appear in its account book', false);

        // Not on the box's own opening draft: that money is already in its book.
        $opening = JournalEntry::create(['entry_number' => JournalEntry::generateEntryNumber('2026-03-01'), 'entry_date' => '2026-03-01',
            'journal_type' => 'opening', 'reference_type' => \App\Services\Accounting\OpeningEntries::REF_PAYMENT_ACCOUNT, 'reference_id' => 1,
            'is_posted' => false, 'is_system_generated' => false]);
        $opening->lines()->create(['account_id' => $this->cash->id, 'line_number' => 1, 'debit' => 100, 'credit' => 0]);
        $this->get(route('admin.journal-entries.edit', $opening))->assertOk()
            ->assertDontSee('Main cash box');
    }

    public function test_the_trail_of_an_edited_draft_keeps_every_line(): void
    {
        $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-03-10', 'journal_type' => 'general', 'lines' => $this->lines(9000)]);
        $draft = JournalEntry::sole();
        $other = ChartOfAccount::create(['account_code' => '6056', 'account_name' => 'Account 6056', 'class_number' => 6, 'account_type' => 'expense',
            'account_category' => 'detail', 'normal_balance' => 'debit', 'is_active' => true]);

        // Same total, another account.
        $this->put(route('admin.journal-entries.update', $draft), ['entry_date' => '2026-03-10', 'journal_type' => 'general', 'lines' => [
            ['account_id' => $other->id, 'debit' => 9000, 'credit' => ''],
            ['account_id' => $this->cash->id, 'debit' => '', 'credit' => 9000],
        ]])->assertSessionHas('success');

        $log = \App\Models\AuditLog::where('action', 'draft_edited')->sole();
        $before = is_array($log->old_values) ? $log->old_values : json_decode($log->old_values, true);
        $after = is_array($log->new_values) ? $log->new_values : json_decode($log->new_values, true);
        $this->assertSame('2026-03-10', $before['entry_date'], 'a plain date');
        $this->assertSame('6055', $before['lines'][0]['account']);
        $this->assertSame('6056', $after['lines'][0]['account']);
        $this->assertEqualsWithDelta(9000, $after['lines'][1]['credit'], 0.01);
    }

    public function test_save_and_post_goes_through_the_review_and_posts(): void
    {
        $this->get(route('admin.journal-entries.create'))->assertOk()->assertSee('Save and post');

        // Without the review: refused, nothing saved.
        $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-03-10', 'journal_type' => 'general', 'lines' => $this->lines(9000), 'post_now' => 1])
            ->assertSessionHasErrors('reviewed');
        $this->assertSame(0, JournalEntry::count());

        $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-03-10', 'journal_type' => 'general', 'lines' => $this->lines(9000), 'post_now' => 1, 'reviewed' => 1])
            ->assertSessionHas('success');
        $this->assertTrue(JournalEntry::sole()->is_posted);

        // A draft saved and posted from its edit page.
        $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-03-11', 'journal_type' => 'general', 'lines' => $this->lines(500)]);
        $draft = JournalEntry::where('is_posted', false)->sole();
        $this->put(route('admin.journal-entries.update', $draft), ['entry_date' => '2026-03-11', 'journal_type' => 'general', 'lines' => $this->lines(600), 'post_now' => 1, 'reviewed' => 1])
            ->assertSessionHas('success');
        $this->assertTrue($draft->fresh()->is_posted);
        $this->assertEqualsWithDelta(600, (float) $draft->fresh()->total_debit, 0.01);
    }

    public function test_only_post_now_1_posts_so_nothing_skips_the_review(): void
    {
        foreach (['true', 'on', 'yes'] as $word) {
            $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-03-10', 'journal_type' => 'general', 'lines' => $this->lines(100), 'post_now' => $word]);
        }
        $this->assertSame(3, JournalEntry::where('is_posted', false)->count());
        $this->assertSame(0, JournalEntry::where('is_posted', true)->count());
    }

    public function test_a_closed_month_keeps_the_draft_and_says_it_once(): void
    {
        AccountingPeriod::query()->update(['is_closed' => true]);
        $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-03-10', 'journal_type' => 'general', 'lines' => $this->lines(100), 'post_now' => 1, 'reviewed' => 1])
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'Saved as a draft. It could not be posted: March is closed') && ! str_contains($m, 'Nothing was saved'));
        $this->assertFalse(JournalEntry::sole()->is_posted);
    }

    public function test_whoever_may_not_post_has_no_save_and_post_and_keeps_a_draft(): void
    {
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $accountant = User::create(['first_name' => 'Ann', 'last_name' => 'Accounts', 'email' => 'acc@example.test', 'password' => 'password', 'role' => 'accountant', 'is_active' => true]);
        $accountant->roles()->sync([\App\Models\Role::where('name', 'accountant')->firstOrFail()->id]);
        $accountant->branches()->attach(Branch::first()->id, ['is_default' => true]);
        $this->actingAs($accountant);

        $this->get(route('admin.journal-entries.create'))->assertOk()->assertDontSee('Save and post');
        $this->post(route('admin.journal-entries.store'), ['entry_date' => '2026-03-10', 'journal_type' => 'general', 'lines' => $this->lines(9000), 'post_now' => 1, 'reviewed' => 1])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Saved as a draft'));
        $this->assertFalse(JournalEntry::sole()->is_posted);
    }
}
