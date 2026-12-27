<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\Accounting\OpeningEntries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Accounting review A3: a bank opened in December with the balance it had on
 * 1 September. The account book must start on 1 September, not on the day it
 * was typed, and the ledger is offered the opening entry it lacks.
 */
class OpeningBalanceDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        SchoolSetting::create(['school_name' => 'Trial College', 'school_code' => 'TC', 'school_level_mode' => 'secondary']);
        $bursar = User::create(['first_name' => 'Ben', 'last_name' => 'Bursar', 'email' => 'ben@open.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);
        $bursar->roles()->sync(Role::whereIn('name', ['admin', 'accountant'])->pluck('id'));
        $bursar->branches()->attach(Branch::value('id'), ['is_default' => true]);
        $this->actingAs($bursar);

        if (! FiscalYear::forDate('2026-09-01')) {
            FiscalYear::create(['branch_id' => Branch::value('id'), 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-08-31', 'is_active' => true, 'is_closed' => false]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_balance_is_dated_when_it_was_counted_and_the_ledger_is_offered_its_entry(): void
    {
        $bank = ChartOfAccount::postable()->where('account_code', '521')->value('id');
        $this->assertNotNull($bank);

        $this->post(route('admin.payment-account.store'), [
            'title' => 'NFC Bank', 'account_type_id' => PaymentAccountType::where('slug', 'bank-account')->value('id'),
            'chart_of_account_id' => $bank, 'opening_balance' => 4500000, 'opening_date' => '2026-09-01', 'status' => 1,
        ])->assertSessionHasNoErrors()->assertSessionHas('opening_entry_for');

        $account = PaymentAccount::where('title', 'NFC Bank')->sole();
        $opening = $account->transactions()->sole();
        $this->assertSame('2026-09-01', $opening->transaction_date->toDateString());
        $this->assertSame(PaymentAccountTransaction::OPENING_TITLE, $opening->title);

        // The list says the ledger lacks it, and offers the entry.
        $this->withSession(['opening_entry_for' => $account->id])->get(route('admin.payment-account.index'))
            ->assertOk()->assertSee(route('admin.payment-account.prepare-opening', $account), false);

        // A balance cannot be counted in the future.
        $this->post(route('admin.payment-account.store'), [
            'title' => 'Later Bank', 'account_type_id' => PaymentAccountType::where('slug', 'bank-account')->value('id'),
            'opening_balance' => 1000, 'opening_date' => '2027-01-15', 'status' => 1,
        ])->assertSessionHasErrors('opening_date');

        // The draft: DR the bank, CR opening capital, on 1 September, not posted.
        $this->post(route('admin.payment-account.prepare-opening', $account))->assertRedirect();
        $entry = JournalEntry::where('reference_type', OpeningEntries::REF_PAYMENT_ACCOUNT)->sole();
        $this->assertFalse($entry->is_posted);
        $this->assertSame('opening', $entry->journal_type);
        $this->assertSame('2026-09-01', $entry->entry_date->toDateString());
        $this->assertEqualsWithDelta(4500000, (float) $entry->lines()->where('account_id', $bank)->value('debit'), 0.01);
        $this->assertEqualsWithDelta(4500000, (float) $entry->total_credit, 0.01);
        $this->assertStringStartsWith('1', (string) ChartOfAccount::find($entry->lines()->where('credit', '>', 0)->value('account_id'))->account_code);

        // Asked again, the same draft comes back.
        $this->post(route('admin.payment-account.prepare-opening', $account))->assertRedirect();
        $this->assertSame(1, JournalEntry::where('reference_type', OpeningEntries::REF_PAYMENT_ACCOUNT)->count());
        $this->get(route('admin.payment-account.edit', $account))->assertOk()->assertSee($entry->entry_number);

        // The opening line stands behind the entry: not deleted, nor the box.
        $line = $account->transactions()->sole();
        $this->delete(route('admin.payment-account.transaction.destroy', $line))->assertSessionHas('error', fn ($m) => str_contains($m, $entry->entry_number));
        $entry->post();
        $this->delete(route('admin.payment-account.transaction.destroy', $line))->assertSessionHas('error', fn ($m) => str_contains($m, 'Reverse that entry'));
        $this->assertNotNull($line->fresh());
        $this->delete(route('admin.payment-account.destroy', $account))->assertSessionHas('error');
        $this->assertNotNull($account->fresh());
    }

    public function test_an_account_with_no_link_to_the_books_is_told_to_link_first(): void
    {
        $this->post(route('admin.payment-account.store'), [
            'title' => 'Old Box', 'account_type_id' => PaymentAccountType::where('slug', 'cash-box')->value('id'),
            'opening_balance' => 20000, 'status' => 1,
        ])->assertSessionHasNoErrors();
        $box = PaymentAccount::where('title', 'Old Box')->sole();
        $this->assertSame('2026-12-26', $box->transactions()->sole()->transaction_date->toDateString(), 'no date given: today, as before');

        $this->from(route('admin.payment-account.index'))->post(route('admin.payment-account.prepare-opening', $box))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Link this account'));
        $this->assertSame(0, JournalEntry::where('reference_type', OpeningEntries::REF_PAYMENT_ACCOUNT)->count());
    }
}
