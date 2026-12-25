<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountType;
use App\Models\SchoolSetting;
use App\Models\TransactionMapping;
use App\Models\User;
use App\Services\Accounting\LedgerHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Money put into or taken out of a cash box or bank by hand says what it is
 * for and reaches the ledger account that goes with it (24 December 2026).
 * Before, it moved the cash book alone.
 */
class DepositReasonTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    /** @var array<string, ChartOfAccount> */
    private array $a = [];

    private PaymentAccount $till;
    private PaymentAccount $bank;
    private PaymentAccount $tin;      // a box that is not in the ledger

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 10:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();

        foreach ([
            ['104', 1, 'equity', 'credit', "Owner's Account"], ['162', 1, 'liability', 'credit', 'Loans from Banks'],
            ['411', 4, 'asset', 'debit', 'Pupils'], ['471', 4, 'liability', 'credit', 'Sundry'],
            ['521', 5, 'asset', 'debit', 'Bank'], ['571', 5, 'asset', 'debit', 'Cash'],
            ['631', 6, 'expense', 'debit', 'Bank Charges'], ['758', 7, 'revenue', 'credit', 'Miscellaneous Income'],
        ] as [$code, $class, $type, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => $type, 'account_category' => 'detail', 'normal_balance' => $normal, 'is_active' => true]);
        }
        $type = PaymentAccountType::firstOrCreate(['slug' => 'cash'], ['branch_id' => $this->branch->id, 'title' => 'Cash', 'status' => true]);
        $box = fn (string $title, ?string $code) => PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => $title, 'account_type_id' => $type->id,
            'chart_of_account_id' => $code ? $this->a[$code]->id : null, 'ledger_linked_at' => $code ? now() : null, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        [$this->till, $this->bank, $this->tin] = [$box('Till', '571'), $box('School bank', '521'), $box('Tin', null)];
    }

    private function deposit(array $fields, ?PaymentAccount $into = null)
    {
        return $this->post(route('admin.payment-account.deposit', $into ?? $this->till), $fields + ['amount' => 50000, 'transaction_date' => '2026-03-09', 'reviewed' => 1]);
    }

    private function withdraw(array $fields, ?PaymentAccount $from = null)
    {
        return $this->post(route('admin.payment-account.withdraw', $from ?? $this->bank), $fields + ['amount' => 2500, 'transaction_date' => '2026-03-09', 'reviewed' => 1]);
    }

    /** What the ledger holds on an account: debits less credits. */
    private function ledger(string $code): float
    {
        return (float) $this->a[$code]->postedBalance() * ($this->a[$code]->normal_balance === 'credit' ? -1 : 1);
    }

    private function healthy(): bool
    {
        return collect(app(LedgerHealth::class)->checks())->firstWhere('key', 'book_vs_ledger')['count'] === 0;
    }

    public function test_a_deposit_says_what_it_is_and_reaches_the_ledger(): void
    {
        $this->get(route('admin.payment-account.deposit-form', $this->till))->assertOk()
            ->assertSee('What is this money?')->assertSee('Money put in by the owner')->assertSee('104 · Owner')->assertDontSee('571 · Cash')->assertDontSee('411 · Pupils');

        $this->deposit([])->assertSessionHasErrors('reason');
        $this->assertSame(0, PaymentAccountTransaction::count());

        $this->deposit(['reason' => 'owner'])->assertSessionHas('success');
        $line = PaymentAccountTransaction::sole();
        $this->assertSame(['owner', $this->a['104']->id, 'Money put in by the owner'], [$line->reason, $line->chart_of_account_id, $line->title]);
        $this->assertSame([50000.0, -50000.0], [$this->ledger('571'), $this->ledger('104')]);
        $entry = JournalEntry::sole();
        $this->assertSame(['deposit', $line->id, true], [$entry->reference_type, (int) $entry->reference_id, (bool) $entry->is_posted]);
        $this->assertStringContainsString('Till', $entry->description);
        $this->assertTrue($this->healthy(), 'the cash book and the ledger agree');

        $this->get(route('admin.payment-account.account-book', $this->till))->assertOk()->assertSee('Money put in by the owner')->assertSee('104 · Owner');
    }

    public function test_a_withdrawal_goes_to_its_account_and_the_accountant_may_choose_another(): void
    {
        $this->deposit(['reason' => 'bank_loan', 'amount' => 400000], $this->bank)->assertSessionHas('success');
        $this->assertSame(-400000.0, $this->ledger('162'));

        $this->withdraw(['reason' => 'bank_charges', 'title' => 'March statement'])->assertSessionHas('success');
        $this->assertSame([2500.0, 397500.0], [$this->ledger('631'), $this->ledger('521')]);
        $this->assertSame('March statement', PaymentAccountTransaction::latest('id')->first()->title);

        // Part of the loan paid back, on the account the accountant names.
        $this->withdraw(['reason' => 'bank_loan', 'amount' => 100000, 'ledger_account_id' => $this->a['471']->id])->assertSessionHas('success');
        $this->assertSame([-400000.0, 100000.0], [$this->ledger('162'), $this->ledger('471')]);
        $this->assertTrue($this->healthy());
    }

    public function test_something_else_says_what_and_names_its_account(): void
    {
        $this->deposit(['reason' => 'other'])->assertSessionHasErrors('description');
        $this->deposit(['reason' => 'other', 'description' => 'Caution money of the canteen'])->assertSessionHasErrors('ledger_account_id');
        // The chart has no 168 for a loan from a person.
        $this->deposit(['reason' => 'other_loan'])->assertSessionHasErrors('ledger_account_id');
        $this->assertSame(0, PaymentAccountTransaction::count());

        $this->deposit(['reason' => 'other', 'description' => 'Caution money of the canteen', 'ledger_account_id' => $this->a['471']->id])->assertSessionHas('success');
        $this->assertSame(-50000.0, $this->ledger('471'));
    }

    public function test_another_cash_box_or_what_pupils_owe_is_not_the_other_side(): void
    {
        $this->deposit(['reason' => 'other', 'description' => 'From the bank', 'ledger_account_id' => $this->a['521']->id])
            ->assertSessionHasErrors(['ledger_account_id' => 'Money moved between two cash boxes or banks is a transfer: record it under Fund Transfers.']);
        $this->deposit(['reason' => 'other', 'description' => 'Fees of Bih', 'ledger_account_id' => $this->a['411']->id])->assertSessionHasErrors('ledger_account_id');
        $this->assertSame([0, 0], [PaymentAccountTransaction::count(), JournalEntry::count()]);
    }

    public function test_deleting_the_line_takes_its_entry_back(): void
    {
        $this->deposit(['reason' => 'surplus', 'amount' => 700])->assertSessionHas('success');
        $line = PaymentAccountTransaction::sole();
        $this->assertSame(-700.0, $this->ledger('758'));

        $this->delete(route('admin.payment-account.transaction.destroy', $line))->assertSessionHas('success');
        $this->assertSame([0.0, 0.0, 0.0], [$this->ledger('758'), $this->ledger('571'), (float) $this->till->fresh()->current_balance]);
        $this->assertSame('reversed', TransactionMapping::sole()->status);
        $this->assertTrue($this->healthy());
        $this->assertSame(0, collect(app(LedgerHealth::class)->checks())->firstWhere('key', 'source_missing')['count']);
    }

    public function test_a_box_that_is_not_in_the_ledger_keeps_the_reason_and_posts_nothing(): void
    {
        $this->get(route('admin.payment-account.deposit-form', $this->tin))->assertOk()->assertSee('What is this money?')->assertDontSee('name="ledger_account_id"', false)
            ->assertSee('not linked to the ledger');
        $this->deposit([], $this->tin)->assertSessionHasErrors('reason');
        $this->deposit(['reason' => 'other_loan'], $this->tin)->assertSessionHas('success');

        $this->assertSame(['other_loan', null, 0], [PaymentAccountTransaction::sole()->reason, PaymentAccountTransaction::sole()->chart_of_account_id, JournalEntry::count()]);
        $this->assertSame(50000.0, (float) $this->tin->fresh()->current_balance);
    }

    public function test_what_the_ledger_already_has_corrects_the_book_alone(): void
    {
        // A receipt posted to 571 without naming the till: the ledger is ahead of the book.
        $entry = JournalEntry::create(['branch_id' => $this->branch->id, 'entry_number' => 'JE-T1', 'entry_date' => '2026-03-02', 'description' => 'Receipts of 2 March',
            'total_debit' => 30000, 'total_credit' => 30000, 'is_posted' => true, 'fiscal_year_id' => FiscalYear::sole()->id]);
        $entry->lines()->create(['account_id' => $this->a['571']->id, 'debit' => 30000, 'credit' => 0]);
        $entry->lines()->create(['account_id' => $this->a['758']->id, 'debit' => 0, 'credit' => 30000]);
        $this->assertFalse($this->healthy());

        $this->deposit(['reason' => 'book_only', 'amount' => 30000])->assertSessionHasErrors(['description' => 'Write in the description where the ledger has this money, and why the book does not.']);
        // An account sent along with it changes nothing: nothing is posted.
        $this->deposit(['reason' => 'book_only', 'amount' => 30000, 'description' => 'JE-T1 did not name the till', 'ledger_account_id' => $this->a['758']->id])->assertSessionHas('success');

        $this->assertSame([1, 30000.0, 30000.0], [JournalEntry::count(), $this->ledger('571'), (float) $this->till->fresh()->current_balance]);
        $this->assertNull(PaymentAccountTransaction::sole()->chart_of_account_id);
        $this->assertTrue($this->healthy(), 'the gap is closed');
        $this->get(route('admin.payment-account.account-book', $this->till))->assertOk()->assertSee('Already in the ledger: correct this book only')->assertSee('JE-T1 did not name the till');

        // And back again when the line was a mistake.
        $this->delete(route('admin.payment-account.transaction.destroy', PaymentAccountTransaction::sole()))->assertSessionHas('success');
        $this->assertSame([1, 0.0], [JournalEntry::count(), (float) $this->till->fresh()->current_balance]);

        // A box outside the ledger has nothing to be brought in line with.
        $this->get(route('admin.payment-account.deposit-form', $this->tin))->assertOk()->assertDontSee('Already in the ledger');
        $this->deposit(['reason' => 'book_only', 'description' => 'x'], $this->tin)->assertSessionHasErrors('reason');
    }

    public function test_the_review_shows_the_entry_before_it_is_posted(): void
    {
        $html = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(route('admin.review.dry-run'), [
            'amount' => 50000, 'transaction_date' => '2026-03-09', 'reason' => 'owner',
            '_review_target' => route('admin.payment-account.deposit', $this->till), '_review_method' => 'POST',
        ])->assertOk()->getContent();

        $this->assertStringContainsString('data-ok="1"', $html);
        $this->assertStringContainsString("Owner&#039;s Account", $html);
        $this->assertSame([0, 0], [PaymentAccountTransaction::count(), JournalEntry::count()], 'looking is not doing');
    }

    public function test_a_school_already_running_gets_the_accounts_and_keeps_its_own(): void
    {
        $update = require database_path('migrations/2026_12_25_110000_what_a_deposit_or_withdrawal_is_for.php');
        (new \ReflectionMethod($update, 'addAccounts'))->invoke($update);

        $this->assertSame("Owner's Account", $this->a['104']->fresh()->account_name, 'the one it had is left alone');
        $loan = ChartOfAccount::where('account_code', '168')->sole();
        $this->assertSame(['liability', 'detail', ChartOfAccount::where('account_code', '16')->value('id')], [$loan->account_type, $loan->account_category, $loan->parent_id]);
        $this->deposit(['reason' => 'other_loan'])->assertSessionHas('success');
        $this->assertSame(-50000.0, (float) $loan->postedBalance() * -1);
    }
}
