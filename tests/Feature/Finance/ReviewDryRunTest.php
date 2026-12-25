<?php

namespace Tests\Feature\Finance;

use App\Http\Middleware\RequireReview;
use App\Mail\PayslipMail;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentAccountTransfer;
use App\Models\PaymentAccountType;
use App\Models\Payroll;
use App\Models\SchoolSetting;
use App\Models\StaffBankAccount;
use App\Models\StaffLoan;
use App\Models\TaxRemittance;
use App\Models\TaxSetting;
use App\Models\User;
use App\Services\PaymentAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Every action that moves money in the books goes through the review dialog
 * (paxhitestbed's review_dry_run_test, ported 2026-11-25):
 *
 *   - the action itself is refused without reviewed=1, and done with it;
 *   - the dry run shows the ledger lines the action would write, exactly the
 *     ones confirming then posts, and saves nothing: no entry, no cash
 *     movement, no status change, no audit row, no mail, no file;
 *   - a refusal from the action comes back as a problem (data-ok="0");
 *   - only the routes in config/review.php can be dry-run;
 *   - the person's session and flash messages are as they were;
 *   - a page (GET) is never blocked;
 *   - the dialog is on the page with the forms that use it.
 */
class ReviewDryRunTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private User $staff;

    private array $a = [];

    private PaymentAccount $bank;

    private PaymentAccount $till;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'pass_mark' => 10, 'max_mark' => 20]);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);

        $this->staff = User::create(['first_name' => 'Sam', 'last_name' => 'Staff', 'email' => 'sam@example.test', 'password' => 'password',
            'role' => 'teacher', 'is_active' => true, 'staff_id' => 'ST001', 'basic_salary' => 200000, 'salary_type' => 1]);
        StaffBankAccount::create(['user_id' => $this->staff->id, 'bank_name' => 'Afriland', 'account_name' => 'Sam Staff', 'account_number' => '0001234567']);

        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true])->generatePeriods();

        foreach ([
            ['101', 1, 'credit', 'Capital'], ['425', 4, 'debit', 'Staff advances'], ['431', 4, 'credit', 'CNPS'],
            ['447', 4, 'credit', 'State taxes'], ['521', 5, 'debit', 'Bank'], ['571', 5, 'debit', 'Cash'],
            ['661', 6, 'debit', 'Salaries'], ['664', 6, 'debit', 'Social charges'],
        ] as [$code, $class, $normal, $name]) {
            $this->a[$code] = ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => $name,
                'class_number' => $class, 'account_type' => match ($class) {
                    1 => 'equity', 6 => 'expense', default => $normal === 'debit' ? 'asset' : 'liability'
                },
                'normal_balance' => $normal, 'is_active' => true]);
        }

        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'IRPP', 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee',
            'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['447']->id]);
        TaxSetting::create(['branch_id' => $this->branch->id, 'tax_title' => 'CNPS', 'tax_type' => 1, 'percentage' => 4.2, 'employer_percentage' => 4.2,
            'paid_by' => 'both', 'min_amount' => 0, 'max_amount' => 0, 'status' => true, 'liability_account_id' => $this->a['431']->id]);

        $type = PaymentAccountType::firstOrCreate(['slug' => 'bank'], ['branch_id' => $this->branch->id, 'title' => 'Bank', 'status' => true]);
        $this->bank = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'School bank', 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->a['521']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        $this->till = PaymentAccount::create(['branch_id' => $this->branch->id, 'title' => 'Till', 'account_type_id' => $type->id,
            'chart_of_account_id' => $this->a['571']->id, 'opening_balance' => 0, 'current_balance' => 0, 'status' => true]);
        app(PaymentAccountService::class)->credit($this->bank, 5000000, ['transaction_date' => '2026-01-01', 'title' => 'Float']);
        app(PaymentAccountService::class)->credit($this->till, 300000, ['transaction_date' => '2026-01-01', 'title' => 'Float']);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The dialog's request: the form's own fields, its target and method. */
    private function dryRun(string $target, array $fields = [], string $method = 'POST', array $headers = []): TestResponse
    {
        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'] + $headers)
            ->post(route('admin.review.dry-run'), $fields + ['_review_target' => $target, '_review_method' => $method]);
    }

    /** What the books hold, to prove a dry run left them alone. */
    private function snapshot(): array
    {
        return [
            'entries' => JournalEntry::withTrashed()->count(),
            'posted' => JournalEntry::where('is_posted', true)->count(),
            'lines' => JournalEntryLine::count(),
            'movements' => PaymentAccountTransaction::count(),
            'balances' => PaymentAccount::orderBy('id')->pluck('current_balance')->map(fn ($b) => (string) $b)->all(),
            'transfers' => PaymentAccountTransfer::count(),
            'loans' => StaffLoan::count(),
            'remittances' => TaxRemittance::count(),
            'paid' => Payroll::where('status', Payroll::STATUS_PAID)->count(),
            'audit' => AuditLog::count(),
        ];
    }

    private function payroll(): Payroll
    {
        $this->post(route('admin.payroll.store', $this->staff), ['salary_month' => '2026-03'])->assertSessionHas('success');

        return Payroll::where('user_id', $this->staff->id)->where('salary_month', '2026-03')->firstOrFail();
    }

    private function payFields(): array
    {
        return ['payment_method' => 'Bank', 'payment_account_id' => $this->bank->id, 'pay_date' => '2026-03-31'];
    }

    private function draftEntry(float $amount = 75000): JournalEntry
    {
        $entry = JournalEntry::create([
            'branch_id' => $this->branch->id, 'entry_number' => JournalEntry::generateEntryNumber('2026-02-10'),
            'entry_date' => '2026-02-10', 'fiscal_year_id' => FiscalYear::forDate('2026-02-10')?->id,
            'accounting_period_id' => AccountingPeriod::forDate('2026-02-10')?->id, 'journal_type' => 'general', 'description' => 'Owner top-up',
        ]);
        $entry->lines()->create(['account_id' => $this->a['521']->id, 'line_number' => 1, 'debit' => $amount, 'credit' => 0]);
        $entry->lines()->create(['account_id' => $this->a['101']->id, 'line_number' => 2, 'debit' => 0, 'credit' => $amount]);
        $entry->recalcTotals();
        $entry->save();

        return $entry;
    }

    private function assertRefusedThenDone(string $method, string $url, array $fields, callable $done): void
    {
        $before = $this->snapshot();
        $this->call($method, $url, $fields)->assertSessionHasErrors('reviewed');
        $this->assertEquals($before, $this->snapshot(), "$url went through without its review");

        $this->call($method, $url, $fields + ['reviewed' => 1])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertTrue((bool) $done(), "$url was not done once reviewed");
    }

    // ── the action needs its review ─────────────────────────────────────

    public function test_each_money_action_is_refused_without_its_review_and_done_with_it(): void
    {
        // Cash and bank accounts.
        $movement = ['amount' => 10000, 'transaction_date' => '2026-02-01', 'reason' => 'owner', 'ledger_account_id' => $this->a['101']->id, 'title' => 'Slip'];
        $count = PaymentAccountTransaction::count();
        $this->assertRefusedThenDone('POST', route('admin.payment-account.deposit', $this->till), $movement,
            fn () => PaymentAccountTransaction::count() === $count + 1);
        $this->assertRefusedThenDone('POST', route('admin.payment-account.withdraw', $this->till), $movement,
            fn () => PaymentAccountTransaction::count() === $count + 2);

        $transfer = ['from_account_id' => $this->till->id, 'to_account_id' => $this->bank->id, 'amount' => 50000, 'transfer_date' => '2026-02-05'];
        $this->assertRefusedThenDone('POST', route('admin.payment-account-transfer.store'), $transfer, fn () => PaymentAccountTransfer::count() === 1);
        $this->assertRefusedThenDone('DELETE', route('admin.payment-account-transfer.destroy', PaymentAccountTransfer::firstOrFail()), [],
            fn () => PaymentAccountTransfer::count() === 0);

        // Staff money.
        $loan = ['user_id' => $this->staff->id, 'kind' => 'advance', 'amount' => 60000, 'instalment' => 20000,
            'start_month' => '2026-04', 'given_on' => '2026-03-02', 'payment_account_id' => $this->bank->id];
        $this->assertRefusedThenDone('POST', route('admin.staff-loans.store'), $loan, fn () => StaffLoan::count() === 1);
        $this->assertRefusedThenDone('POST', route('admin.staff-loans.cancel', StaffLoan::firstOrFail()), [],
            fn () => StaffLoan::firstOrFail()->status === StaffLoan::STATUS_CANCELLED);

        $payroll = $this->payroll();
        $this->assertRefusedThenDone('POST', route('admin.payroll.pay', $payroll), $this->payFields(), fn () => $payroll->fresh()->isPaid());
        $this->assertRefusedThenDone('POST', route('admin.payroll.unpay', $payroll), [], fn () => ! $payroll->fresh()->isPaid());

        // Bulk payroll: reviewed when it pays, not when it generates or approves.
        $this->post(route('admin.payroll.bulk'), ['action' => 'approve', 'salary_month' => '2026-03', 'users' => [$this->staff->id]])
            ->assertSessionHasNoErrors()->assertSessionHas('payroll_bulk_result');
        $this->assertRefusedThenDone('POST', route('admin.payroll.bulk'),
            ['action' => 'pay', 'salary_month' => '2026-03', 'users' => [$this->staff->id]] + $this->payFields(),
            fn () => $payroll->fresh()->isPaid());

        // Tax paid over, then voided.
        $remit = ['liability_account_id' => $this->a['447']->id, 'salary_month' => '2026-03', 'amount' => 20000,
            'payment_date' => '2026-04-10', 'source_account_id' => $this->a['521']->id, 'payment_account_id' => $this->bank->id, 'reference' => 'DGI-1'];
        $this->assertRefusedThenDone('POST', route('admin.tax-remittances.store'), $remit, fn () => TaxRemittance::count() === 1);
        $this->assertRefusedThenDone('POST', route('admin.tax-remittances.void', TaxRemittance::firstOrFail()), ['void_reason' => 'Wrong office'],
            fn () => TaxRemittance::firstOrFail()->isVoided());

        // The general ledger.
        $entry = $this->draftEntry();
        $this->assertRefusedThenDone('POST', route('admin.journal-entries.post', $entry), [], fn () => $entry->fresh()->is_posted);
        $this->assertRefusedThenDone('POST', route('admin.journal-entries.unpost', $entry), [], fn () => ! $entry->fresh()->is_posted);
    }

    public function test_the_year_end_actions_need_their_review(): void
    {
        $year = FiscalYear::firstOrFail();

        foreach ([
            route('admin.fiscal-years.close', $year) => [],
            route('admin.fiscal-years.reopen', $year) => ['reason' => 'Late supplier invoice'],
            route('admin.fiscal-years.allocate-result', $year) => ['date' => '2027-03-31'],
            route('admin.fiscal-years.allocate-result.undo', $year) => [],
        ] as $url => $fields) {
            $this->post($url, $fields)->assertSessionHasErrors('reviewed');
            // With it, the action has its say (this open year cannot be
            // reopened or allocated, and is not ready to close).
            $this->post($url, $fields + ['reviewed' => 1])->assertSessionDoesntHaveErrors('reviewed');
        }
    }

    public function test_a_json_submission_without_its_review_gets_a_422(): void
    {
        $this->postJson(route('admin.payment-account.deposit', $this->till), ['amount' => 1000, 'transaction_date' => '2026-02-01', 'reason' => 'owner', 'ledger_account_id' => $this->a['101']->id])
            ->assertStatus(422)->assertJsonValidationErrors('reviewed');
    }

    public function test_a_page_is_never_blocked(): void
    {
        $this->get(route('admin.payment-account.deposit-form', $this->till))->assertOk();
        $this->get(route('admin.staff-loans.index'))->assertOk();
        $this->get(route('admin.payroll.index'))->assertOk();

        foreach (['GET', 'HEAD'] as $method) {
            $request = Request::create('/admin/payroll/1/pay', $method);
            $request->setUserResolver(fn () => $this->admin);
            $request->setRouteResolver(fn () => (new Route(['POST'], 'admin/payroll/{payroll}/pay', []))->name('admin.payroll.pay'));
            $this->assertFalse(RequireReview::required($request), "$method is blocked");
        }
    }

    // ── the dry run ─────────────────────────────────────────────────────

    public function test_the_dry_run_shows_the_exact_lines_that_confirming_posts_and_saves_nothing(): void
    {
        Mail::fake();
        setting(['payroll.email_payslip_on_pay' => true]);
        $payroll = $this->payroll();
        $before = $this->snapshot();

        $html = $this->dryRun(route('admin.payroll.pay', $payroll), $this->payFields())->assertOk()->getContent();

        $this->assertStringContainsString('data-ok="1"', $html);
        $this->assertStringContainsString(__('Ledger entry to be posted'), $html);
        $this->assertStringContainsString(e(__('Pay salary')), $html);
        $this->assertStringContainsString(e(trans_choice(':count email will be sent when you confirm.|:count emails will be sent when you confirm.', 1, ['count' => 1])), $html);
        $this->assertStringContainsString(e(__('Nothing has been saved yet: this is what confirming will do.')), $html);

        // Nothing kept: no entry, no cash movement, still unpaid, no audit row, no mail.
        $this->assertEquals($before, $this->snapshot());
        $this->assertFalse($payroll->fresh()->isPaid());
        Mail::assertNothingSent();

        // Confirming posts exactly what the review showed.
        $this->post(route('admin.payroll.pay', $payroll), $this->payFields() + ['reviewed' => 1])->assertSessionHas('success');
        Mail::assertSent(PayslipMail::class);
        $entry = JournalEntry::with('lines.account')->where('id', '>', 0)->latest('id')->firstOrFail();
        $this->assertGreaterThanOrEqual(3, $entry->lines->count());
        foreach ($entry->lines as $line) {
            $this->assertStringContainsString(e($line->account->account_code.' '.$line->account->account_name), $html);
            $amount = $line->debit > 0 ? $line->debit : $line->credit;
            $this->assertStringContainsString(e(format_amount($amount)), $html);
        }
        $this->assertStringContainsString(e(format_amount($entry->total_debit)), $html);
        $this->assertStringContainsString(e(format_amount($payroll->fresh()->net_salary)), $html, 'the cash leaving the bank');
    }

    public function test_a_staff_advance_shows_its_two_lines_and_the_cash_leaving(): void
    {
        $before = $this->snapshot();
        $html = $this->dryRun(route('admin.staff-loans.store'), ['user_id' => $this->staff->id, 'kind' => 'advance', 'amount' => 90000,
            'instalment' => 30000, 'start_month' => '2026-04', 'given_on' => '2026-03-02', 'payment_account_id' => $this->bank->id])
            ->assertOk()->getContent();

        $this->assertStringContainsString('data-ok="1"', $html);
        $this->assertMatchesRegularExpression('/425 Staff advances.*?'.preg_quote(e(format_amount(90000)), '/').'/s', $html);
        $this->assertMatchesRegularExpression('/521 Bank.*?'.preg_quote(e(format_amount(90000)), '/').'/s', $html);
        $this->assertStringContainsString(e(__('Cash and bank accounts')), $html);
        $this->assertStringContainsString('School bank', $html);
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_posting_and_unposting_an_existing_entry_shows_its_lines(): void
    {
        $entry = $this->draftEntry(75000);

        $html = $this->dryRun(route('admin.journal-entries.post', $entry))->assertOk()->getContent();
        $this->assertStringContainsString('data-ok="1"', $html);
        $this->assertStringContainsString(e(__('Entry to be posted')), $html);
        $this->assertStringContainsString('101 Capital', $html);
        $this->assertStringContainsString(e(format_amount(75000)), $html);
        $this->assertFalse($entry->fresh()->is_posted, 'the dry run posted nothing');

        $entry->post($this->admin->id);
        $html = $this->dryRun(route('admin.journal-entries.unpost', $entry))->assertOk()->getContent();
        $this->assertStringContainsString(e(__('Entry to be taken out of the ledger')), $html);
        $this->assertTrue($entry->fresh()->is_posted, 'the dry run un-posted nothing');
    }

    public function test_undoing_a_transfer_is_reviewed_through_its_delete(): void
    {
        $this->post(route('admin.payment-account-transfer.store'), ['from_account_id' => $this->till->id, 'to_account_id' => $this->bank->id,
            'amount' => 40000, 'transfer_date' => '2026-02-05', 'reviewed' => 1])->assertSessionHasNoErrors();
        $transfer = PaymentAccountTransfer::firstOrFail();
        $before = $this->snapshot();

        $html = $this->dryRun(route('admin.payment-account-transfer.destroy', $transfer), [], 'DELETE')->assertOk()->getContent();

        $this->assertStringContainsString('data-ok="1"', $html);
        $this->assertStringContainsString(e(__('Undo a transfer between accounts')), $html);
        $this->assertStringContainsString(e(__('Undone: :what', ['what' => ''])), $html);
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_a_refused_action_shows_as_a_problem(): void
    {
        $before = $this->snapshot();

        // Overdraft: the till holds 300,000.
        $html = $this->dryRun(route('admin.payment-account.withdraw', $this->till), ['amount' => 900000, 'transaction_date' => '2026-02-01', 'reason' => 'owner', 'ledger_account_id' => $this->a['101']->id])
            ->assertOk()->getContent();
        $this->assertStringContainsString('data-ok="0"', $html);
        $this->assertStringContainsString('Insufficient balance', $html);
        $this->assertStringNotContainsString(e(__('Ledger entry to be posted')), $html);

        // A validation refusal: the instalment is larger than the loan.
        $html = $this->dryRun(route('admin.staff-loans.store'), ['user_id' => $this->staff->id, 'kind' => 'advance', 'amount' => 1000,
            'instalment' => 5000, 'start_month' => '2026-04', 'given_on' => '2026-03-02'])->assertOk()->getContent();
        $this->assertStringContainsString('data-ok="0"', $html);

        // Unmapped: no salary expense account in the books, so payroll cannot post.
        $payroll = $this->payroll();
        $before = $this->snapshot();
        ChartOfAccount::where('class_number', 6)->update(['is_active' => false]);
        $html = $this->dryRun(route('admin.payroll.pay', $payroll), $this->payFields())->assertOk()->getContent();
        $this->assertStringContainsString('data-ok="0"', $html);
        $this->assertStringContainsString(e(__('Payroll accounts are not configured in the Chart of Accounts (need salary expense, tax payable, cash/bank).')), $html);
        $this->assertFalse($payroll->fresh()->isPaid());

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_only_listed_actions_can_be_dry_run(): void
    {
        $before = $this->snapshot();

        // A real action, but not one that is reviewed this way.
        $html = $this->dryRun(route('admin.payment-account.recompute', $this->till))->assertOk()->getContent();
        $this->assertStringContainsString('data-ok="0"', $html);
        $this->assertStringContainsString(e(__('This action cannot be reviewed here.')), $html);

        // A page, and a path that is no route at all.
        $this->assertStringContainsString('data-ok="0"', $this->dryRun(route('admin.payroll.index'), [], 'GET')->getContent());
        $this->assertStringContainsString('data-ok="0"', $this->dryRun(url('/admin/no-such-thing'))->getContent());
        $this->assertStringContainsString('data-ok="0"', $this->dryRun('')->getContent());

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_the_session_and_its_flash_messages_are_left_as_they_were(): void
    {
        $this->withSession(['keep' => 'me']);

        // An action that would flash a success, and one that would flash
        // errors and old input. A message flashed for the next screen lasts
        // one request, the dry run's; the replay inside it must not use it up.
        foreach ([['amount' => 5000, 'ok' => '1'], ['amount' => -5, 'ok' => '0']] as $try) {
            session()->flash('status', 'From the last screen');

            $this->dryRun(route('admin.payment-account.deposit', $this->till), ['amount' => $try['amount'], 'transaction_date' => '2026-02-01', 'reason' => 'owner', 'ledger_account_id' => $this->a['101']->id])
                ->assertOk()->assertSee('data-ok="'.$try['ok'].'"', false);

            $this->assertSame('me', session('keep'));
            $this->assertSame('From the last screen', session('status'), 'a flash from before the review survives it');
            $this->assertFalse(session()->has('success'));
            $this->assertFalse(session()->has('error'));
            $this->assertFalse(session()->has('errors'));
            $this->assertFalse(session()->hasOldInput('amount'));
        }

        $this->assertSame($this->admin->id, auth()->id(), 'still logged in as the same person');
        $this->assertSame(route('admin.review.dry-run'), request()->url(), 'the request is the dialog\'s own again');
    }

    public function test_an_attached_file_is_not_kept_by_the_dry_run(): void
    {
        Storage::fake('local');
        $slip = UploadedFile::fake()->image('slip.jpg');

        $html = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post(route('admin.review.dry-run'), [
            'amount' => 5000, 'transaction_date' => '2026-02-01', 'reason' => 'owner', 'ledger_account_id' => $this->a['101']->id, 'attach' => $slip,
            '_review_target' => route('admin.payment-account.deposit', $this->till), '_review_method' => 'POST',
        ])->assertOk()->getContent();

        $this->assertStringContainsString('data-ok="1"', $html);
        $this->assertStringContainsString(e(__('The attached file is kept only when you confirm.')), $html);
        $this->assertSame([], Storage::disk('local')->allFiles(), 'the dry run saved no file');
        $this->assertSame(0, PaymentAccountTransaction::whereNotNull('attach')->count());

        $this->post(route('admin.payment-account.deposit', $this->till), [
            'amount' => 5000, 'transaction_date' => '2026-02-01', 'reason' => 'owner', 'ledger_account_id' => $this->a['101']->id, 'attach' => UploadedFile::fake()->image('slip.jpg'), 'reviewed' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertCount(1, Storage::disk('local')->allFiles(), 'confirming keeps it');
    }

    public function test_the_dry_run_rolls_back_inside_an_open_transaction(): void
    {
        // The test's own transaction stays open and untouched.
        $level = DB::transactionLevel();
        $this->dryRun(route('admin.payment-account.deposit', $this->till), ['amount' => 5000, 'transaction_date' => '2026-02-01', 'reason' => 'owner', 'ledger_account_id' => $this->a['101']->id])->assertOk();
        $this->assertSame($level, DB::transactionLevel());
    }

    // ── the dialog ──────────────────────────────────────────────────────

    public function test_the_dialog_is_on_a_page_with_a_reviewed_form_once(): void
    {
        $page = $this->get(route('admin.staff-loans.index'))->assertOk();
        $page->assertSee('data-review="', false)
            ->assertSee('id="review-dialog"', false)
            ->assertSee(str_replace('/', '\/', route('admin.review.dry-run')), false);
        $this->assertSame(1, substr_count($page->getContent(), 'id="review-dialog"'));

        // A page that includes the dialog itself as well still has one.
        $entry = $this->draftEntry();
        $show = $this->get(route('admin.journal-entries.show', $entry))->assertOk();
        $show->assertSee('data-review="', false);
        $this->assertSame(1, substr_count($show->getContent(), 'id="review-dialog"'));

        // The forms' old confirmations are gone where the review replaced them.
        $this->assertStringNotContainsString("data-confirm='", $this->get(route('admin.payment-account.deposit-form', $this->till))->getContent());
    }

    public function test_every_listed_form_carries_its_review(): void
    {
        foreach ([
            'hr/payroll/generate', 'hr/payroll/index', 'hr/tax/remittances', 'hr/loans/index',
            'payment-account/transfers/create', 'payment-account/transfers/index', 'payment-account/deposit', 'payment-account/withdraw',
            'accounting/journal/show', 'accounting/fiscal-years/closing-preview',
        ] as $view) {
            $source = file_get_contents(resource_path('views/admin/'.$view.'.blade.php'));
            $this->assertStringContainsString('data-review="', $source, "$view has no review on its posting form");
        }
    }
}
