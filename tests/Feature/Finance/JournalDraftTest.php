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
    }
}
