<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\Payroll;
use App\Models\StudentCredit;
use App\Models\StudentFee;
use App\Models\User;
use App\Services\Accounting\FinancialStatements;
use App\Services\CashFlowStatementService;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\LedgerSummaryService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\EdutrustPay\RecordsBehind;
use App\Services\PaymentRecorder;
use App\Services\StudentCreditRefundService;
use App\Services\YearEndClosingService;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Fingerprint;
use EdutrustPay\Contract\Validator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a school that keeps its books sends about them, checked franc by franc
 * (see SchoolWithBooks for the story), and what one that keeps none sends.
 */
class EdutrustPayBooksTest extends TestCase
{
    use RefreshDatabase, SchoolWithBooks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
    }

    /** The report as it travels: every amount a decimal string. */
    private function report(string $period, ?int $branchId = null): array
    {
        $payload = Canonical::decode(Canonical::encode(app(PeriodReportBuilder::class)->build($branchId ?? $this->branch->id, $period)));
        $this->assertSame([], app(Validator::class)->validate($payload)['errors'], $period.' is a valid report');

        return $payload;
    }

    private function why(string $part, string $period): ?string
    {
        return app(PeriodReportBuilder::class)->part($this->branch->id, $period, $part)['why'];
    }

    public function test_three_months_of_books_add_up_by_hand(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->playNovember();
        $this->on('2026-11-24');

        /*
         * September. In: the owner's 1,000,000 (not income) and Anne's 60,000.
         * Out: chalk 25,000. Three entries.
         */
        $m = $this->report('2026-09');
        $this->assertSame('final', $m['status'], 'its month is closed in the accounts');
        $this->assertSame(['70' => '60000.00'], $m['financial']['income_by_group']);
        $this->assertSame(['60' => '25000.00'], $m['financial']['expenditure_by_group']);
        $this->assertSame('35000.00', $m['financial']['surplus_deficit']);
        $this->assertSame(['closing' => '1035000.00', 'movement' => '1035000.00', 'opening' => '0.00'], $m['financial']['cash']);
        $this->assertSame(['journal_entry_count' => 3, 'total_credits' => '1085000.00', 'total_debits' => '1085000.00', 'unposted_count' => 0], $m['financial']['control']);
        foreach (['payroll', 'payables', 'bank_recon'] as $notYet) {
            $this->assertArrayNotHasKey($notYet, $m['financial']);
            $this->assertNotContains($notYet, $m['capabilities']);
        }
        // Two bills of 100,000 less 60,000. Boris's has no day: he was billed 23 days before.
        $this->assertSame(['ageing' => ['0_30' => '140000.00', '31_60' => '0.00', '61_90' => '0.00', '90_plus' => '0.00'], 'total' => '140000.00'], $m['financial']['receivables']);
        $this->assertSame(['200000.00', '60000.00', '0.3000', '1.0000'], $this->fees($m));
        $this->assertSame(['60' => 'Purchases', '62' => 'Outside services', '63' => 'Other outside services', '66' => 'Staff costs', '70' => 'School fees', '75' => 'Other income'], $m['financial']['group_names']);

        /*
         * October.
         * Fees earned: Anne's last 40,000, her credit of 30,000 used on the exam
         * fee, Boris's 15,000 = 85,000.
         * Spent: chalk 8,000 + electricity 30,000 = 38,000 (60); roof 120,000 (62);
         * salary 200,000 + employer 8,400 = 208,400 (66). 366,400 in all.
         * Cash: +70,000 +15,000 -50,000 supplier -50,000 advance -151,600 net pay
         * -20,000 tax -8,000 chalk = -194,600.
         * Debits: 40,000 + 30,000 + 30,000 + 15,000 + 120,000 + 50,000 + 50,000
         * + 208,400 + 20,000 + 30,000 + 8,000 = 601,400, in eleven entries.
         */
        $m = $this->report('2026-10');
        $this->assertSame('final', $m['status']);
        $this->assertSame(['70' => '85000.00'], $m['financial']['income_by_group']);
        $this->assertSame(['60' => '38000.00', '62' => '120000.00', '66' => '208400.00'], $m['financial']['expenditure_by_group']);
        $this->assertSame('-281400.00', $m['financial']['surplus_deficit']);
        $this->assertSame(['closing' => '840400.00', 'movement' => '-194600.00', 'opening' => '1035000.00'], $m['financial']['cash']);
        $this->assertSame(['journal_entry_count' => 11, 'total_credits' => '601400.00', 'total_debits' => '601400.00', 'unposted_count' => 0], $m['financial']['control']);
        // The cost before the 20,000 of the advance comes back; the tax paid over is no longer owed, the 8,400 + 8,400 of social insurance is.
        $this->assertSame(['staff_cost' => '208400.00', 'statutory_liabilities' => '16800.00'], $m['financial']['payroll']);
        // 120,000 less 50,000. The electricity on 408 has no bill, and is not added to what the bills say.
        $this->assertSame(['ageing' => ['0_30' => '70000.00', '31_60' => '0.00', '61_90' => '0.00', '90_plus' => '0.00'], 'total' => '70000.00'], $m['financial']['payables']);
        // The bank has not seen the cheque of 50,000.
        $this->assertSame(['divergence' => '50000.00', 'ledger_closing' => '798400.00', 'statement_closing' => '848400.00', 'statement_ref' => '521 STMT-10 2026-10-31'], $m['financial']['bank_recon']);
        // Anne: exam fee 20,000, 11 days late. Boris: 85,000, billed 54 days before.
        $this->assertSame(['ageing' => ['0_30' => '20000.00', '31_60' => '85000.00', '61_90' => '0.00', '90_plus' => '0.00'], 'total' => '105000.00'], $m['financial']['receivables']);
        // 250,000 billed; 130,000 + 15,000 set against it. Of 145,000 received, 75,000 was cash.
        $this->assertSame(['250000.00', '145000.00', '0.5800', '0.5172'], $this->fees($m));
        $this->assertSame([0, 1], [$m['integrity']['reversals'], $m['integrity']['backdated_entries']], 'the chalk found in a drawer was entered on 3 November');

        /*
         * November. The electricity and Boris's 15,000 are taken back, he pays
         * 40,000, the bank charges 2,500 and someone lends 100,000.
         * Income 40,000 - 15,000. Spending 2,500 - 30,000.
         */
        $m = $this->report('2026-11');
        $this->assertSame('provisional', $m['status'], 'its month is open in the accounts');
        $this->assertSame(['70' => '25000.00'], $m['financial']['income_by_group']);
        $this->assertSame(['60' => '-30000.00', '63' => '2500.00'], $m['financial']['expenditure_by_group']);
        $this->assertSame('52500.00', $m['financial']['surplus_deficit']);
        $this->assertSame(['closing' => '962900.00', 'movement' => '122500.00', 'opening' => '840400.00'], $m['financial']['cash']);
        $this->assertSame(['journal_entry_count' => 5, 'total_credits' => '187500.00', 'total_debits' => '187500.00', 'unposted_count' => 1], $m['financial']['control']);
        // Nobody was paid in November, which is a zero; the insurance is still to pay over.
        $this->assertSame(['staff_cost' => '0.00', 'statutory_liabilities' => '16800.00'], $m['financial']['payroll']);
        // Due on 11 November: 19 days late.
        $this->assertSame('70000.00', $m['financial']['payables']['ageing']['0_30']);
        $this->assertArrayNotHasKey('bank_recon', $m['financial']);
        // Anne's 20,000 is 41 days late; Boris owes 60,000, billed 84 days before.
        $this->assertSame(['ageing' => ['0_30' => '0.00', '31_60' => '20000.00', '61_90' => '60000.00', '90_plus' => '0.00'], 'total' => '80000.00'], $m['financial']['receivables']);
        $this->assertSame(['250000.00', '170000.00', '0.6800', '0.5882'], $this->fees($m));
        $this->assertSame([2, 0], [$m['integrity']['reversals'], $m['integrity']['backdated_entries']]);
    }

    /** @return array<int, string> billed, collected, rate, share of cash */
    private function fees(array $m): array
    {
        return array_map(fn (string $key) => $m['operational'][$key], ['expected_fees', 'collected', 'collection_rate', 'cash_share']);
    }

    public function test_the_parts_agree_with_each_other_and_with_the_schools_own_statements(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->playNovember();
        $this->on('2026-11-24');
        $before = null;

        foreach (['2026-09' => '2026-09-30', '2026-10' => '2026-10-31', '2026-11' => '2026-11-30'] as $period => $end) {
            $m = $this->report($period);
            $cash = $m['financial']['cash'];

            $statement = app(CashFlowStatementService::class)->statement($period.'-01', $end);
            $this->assertEquals([(float) $cash['opening'], (float) $cash['closing']], [$statement['opening_cash'], $statement['closing_cash']], $period.': the cash flow statement');
            $this->assertEquals((float) $m['financial']['surplus_deficit'], app(FinancialStatements::class)->incomeStatement($period.'-01', $end)['netResult'], $period.': the income statement');
            $this->assertTrue($before === null || $before === $cash['opening'], $period.' opens where the month before closed');
            $before = $cash['closing'];

            // One school year: what is owed is what the fee position says is owed.
            $fees = $m['operational']['fees'];
            $this->assertSame([$fees['expected'], $fees['owed']], [$m['operational']['expected_fees'], $m['financial']['receivables']['total']], $period.': fees');
            $this->assertEquals((float) $m['operational']['collection_rate'], round(((float) $fees['expected'] - (float) $fees['owed']) / (float) $fees['expected'], 4), $period.': the rate');

            // Every franc that moved is in the daybook, so its difference is the change in cash.
            $book = app(DaybookExporter::class)->document($this->branch->id, $period);
            $this->assertEquals((float) $cash['movement'], (float) $book['money_in'] - (float) $book['money_out'], $period.': the daybook');
        }
    }

    public function test_collected_is_all_the_money_received_and_kept_and_the_rate_only_what_paid_the_bills(): void
    {
        $this->playSeptember();
        // Boris had paid 20,000 in the system before this one.
        app(PaymentRecorder::class)->record(['student_enrollment_id' => $this->boris->id, 'amount' => 20000, 'payment_method' => 'prior_system', 'payment_date' => '2026-09-08']);

        // Anne owes 40,000 and pays 70,000: 30,000 is held for her.
        $this->on('2026-10-05');
        $this->receipt($this->anne, 'Tuition', 70000, 'bank_transfer');

        /*
         * 200,000 billed. Received 60,000 + 20,000 + 70,000 = 150,000, of which
         * 120,000 paid the bills: 6 francs in 10. Of the 130,000 that came in
         * here, 60,000 was cash.
         */
        $october = $this->report('2026-10');
        $this->assertSame(['200000.00', '150000.00', '0.6000', '0.4615'], $this->fees($october));
        $this->assertSame('30000.00', $this->onNoFee($october));

        // 10,000 is given back to her family, and the rest pays part of the exam fee.
        $this->on('2026-11-12');
        $refunds = app(StudentCreditRefundService::class);
        $refund = $refunds->approve($refunds->request(StudentCredit::sole(), 10000, 'The family asked for it'));
        $refunds->process($refund, 'cash', paymentAccountId: $this->till->id);
        $this->assertSame(['200000.00', '140000.00', '0.6000', '0.4615'], $this->fees($this->report('2026-11')));
        $this->assertSame('20000.00', $this->onNoFee($this->report('2026-11')));

        $exam = $this->bill($this->anne, 'Exam fee', 50000, '2026-11-20');
        $this->done($this->post(route('admin.student-credits.apply'), ['student_enrollment_id' => $this->anne->id, 'student_fee_id' => $exam->id, 'reviewed' => 1]));

        // Using it is not receiving it again: 140,000 of 250,000.
        $november = $this->report('2026-11');
        $this->assertSame(['250000.00', '140000.00', '0.5600', '0.4615'], $this->fees($november));
        $this->assertSame('0.00', $this->onNoFee($november));

        // October is as it was, before the refund.
        $this->assertSame(['200000.00', '150000.00', '0.6000', '0.4615'], $this->fees($this->report('2026-10')));

        // 10,000 off a bill already paid: too much was paid, and it pays nobody else's.
        $tuition = StudentFee::where('student_enrollment_id', $this->anne->id)->where('fee_category_id', $this->cat['Tuition']->id)->sole();
        $tuition->update(['discount_amount' => 10000, 'net_amount' => 90000]);
        $november = $this->report('2026-11');
        $this->assertSame(['240000.00', '140000.00', '0.5417', '0.4615'], $this->fees($november), '130,000 of 240,000');
        $this->assertSame('10000.00', $this->onNoFee($november));
        $this->assertSame('10000.00', $november['operational']['fees']['overpaid']);
    }

    /** Collected, less the part of the bills that was paid: what the console shows as set against no fee. */
    private function onNoFee(array $m): string
    {
        $year = $m['operational']['fees'];
        $this->assertEquals((float) $year['expected'] - (float) $year['collected'], (float) $year['owed'] - (float) $year['overpaid']);

        return number_format((float) $m['operational']['collected'] - ((float) $m['operational']['expected_fees'] - (float) $m['financial']['receivables']['total']), 2, '.', '');
    }

    public function test_a_bill_typed_after_its_first_receipt_counts_from_the_receipt(): void
    {
        // Money taken in October. The bills are typed in November.
        $this->on('2026-11-05');
        $this->bill($this->anne, 'Tuition', 100000, null);
        $this->bill($this->boris, 'Tuition', 100000, null);
        $this->receipt($this->anne, 'Tuition', 40000, 'cash', '2026-10-20');

        $this->on('2026-12-20');
        $october = $this->report('2026-10');
        $this->assertSame(['100000.00', '40000.00', '0.4000', '1.0000'], $this->fees($october));
        $this->assertSame(['ageing' => ['0_30' => '60000.00', '31_60' => '0.00', '61_90' => '0.00', '90_plus' => '0.00'], 'total' => '60000.00'], $october['financial']['receivables']);
        $this->assertSame([['amount' => '100000.00', 'category' => 'Tuition', 'level' => 'Form 1', 'students' => 1]], $october['operational']['fees_charged']['rows']);
        $this->assertSame(['100000.00', '40000.00'], [$october['operational']['fees']['expected'], $october['operational']['fees']['collected']]);

        // Hers has no day: it is 41 days old at the end of November, his 25.
        $this->assertSame(['0_30' => '100000.00', '31_60' => '60000.00', '61_90' => '0.00', '90_plus' => '0.00'], $this->report('2026-11')['financial']['receivables']['ageing']);

        // The year is sent from the month of that receipt on, books or none.
        JournalEntry::query()->delete();
        $this->assertSame('2026-10', RecordsBehind::firstMonth($this->branch->id, 'report'));
    }

    public function test_money_received_before_anything_was_billed_is_not_sent_as_nothing_collected(): void
    {
        // Paid in August for the year that begins in September.
        $this->on('2026-08-25');
        $this->bill($this->anne, 'Tuition', 100000, null);
        $this->receipt($this->anne, 'Tuition', 40000, 'cash');

        $this->on('2026-11-20');
        $august = $this->report('2026-08');
        $this->assertNotContains('enrolment', $august['capabilities']);
        $this->assertArrayNotHasKey('collected', $august['operational'] ?? []);
        $this->assertSame('No fee had been billed by the end of August 2026. What was received by then is in the daybook.', $this->why(Capability::ENROLMENT, '2026-08'));
        $this->assertSame('40000.00', app(DaybookExporter::class)->document($this->branch->id, '2026-08')['money_in']);

        $this->assertSame(['100000.00', '40000.00', '0.4000', '1.0000'], $this->fees($this->report('2026-09')));

        // Every bill waived in full: nothing was asked, so no part of it was paid.
        StudentFee::query()->update(['waiver_amount' => 100000, 'net_amount' => 0]);
        $this->assertNotContains('enrolment', $this->report('2026-09')['capabilities']);
    }

    public function test_in_the_month_still_running_a_debt_is_as_old_as_it_is_today(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->on('2026-12-02');
        $ages = fn (string $of) => array_filter($this->report('2026-12')['financial'][$of]['ageing'], fn ($v) => $v !== '0.00');

        // The roof was to be paid by 11 November: 21 days ago. By the 31st it is 50.
        $this->assertSame(['0_30' => '70000.00'], $ages('payables'));
        // Anne's exam fee was due on 20 October, 43 days ago; Boris was billed on 7 September, 86 days ago.
        $this->assertSame(['31_60' => '20000.00', '61_90' => '85000.00'], $ages('receivables'));

        foreach (['2026-12-31', '2027-01-20'] as $day) {
            $this->on($day);
            $this->assertSame(['31_60' => '70000.00'], $ages('payables'), $day);
            $this->assertSame(['61_90' => '20000.00', '90_plus' => '85000.00'], $ages('receivables'), $day);
        }
    }

    public function test_the_tax_of_a_salary_the_books_do_not_have_is_no_longer_owed_once_it_is_paid_over(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $owed = fn () => $this->report('2026-11')['financial']['payroll']['statutory_liabilities'];

        // Paid in October before the books began: 10,000 of income tax and 3,000 of insurance.
        $slip = Payroll::create(['branch_id' => $this->branch->id, 'user_id' => User::where('email', 'sam@example.test')->value('id'), 'basic_salary' => 100000, 'gross_salary' => 100000,
            'tax' => 11500, 'employer_tax' => 1500, 'net_salary' => 88500, 'total_cost' => 101500, 'salary_month' => '2026-08', 'pay_date' => '2026-10-02', 'status' => Payroll::STATUS_PAID]);
        $this->on('2026-11-20');
        $this->assertSame('29800.00', $owed(), '16,800 in the books and 13,000 outside them');

        // The tax office is paid its 10,000. The payslip says only how much, not to whom.
        $this->done($this->post(route('admin.tax-remittances.store'), ['liability_account_id' => $this->a['447']->id, 'source_account_id' => $this->a['521']->id,
            'salary_month' => '2026-08', 'amount' => 10000, 'payment_date' => '2026-11-20', 'payment_account_id' => $this->bank->id, 'allow_overpayment' => 1, 'reviewed' => 1]));
        $this->assertSame('19800.00', $owed());

        // The same when it does say to whom.
        $slip->taxLines()->createMany([
            ['user_id' => $slip->user_id, 'salary_month' => '2026-08', 'label' => 'Income tax', 'employee_amount' => 10000, 'employer_amount' => 0, 'liability_account_id' => $this->a['447']->id],
            ['user_id' => $slip->user_id, 'salary_month' => '2026-08', 'label' => 'Social insurance', 'employee_amount' => 1500, 'employer_amount' => 1500, 'liability_account_id' => $this->a['431']->id],
        ]);
        $this->assertSame('19800.00', $owed());

        // 5,000 more than the tax office was owed does not settle the insurance.
        $this->entry('2026-11-20', 'Income tax, paid twice', '447', '521', 5000);
        $this->assertSame('19800.00', $owed());
    }

    public function test_what_happens_after_a_month_is_closed_does_not_change_it(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->on('2026-11-05');
        $before = $this->report('2026-10');

        $this->playNovember();
        $this->on('2026-11-24');
        $after = $this->report('2026-10');

        // Closing the month made it final; nothing else moved, receipt taken back or not.
        unset($before['generated_at'], $after['generated_at']);
        $this->assertSame(['provisional', 'final'], [$before['status'], $after['status']]);
        $before['status'] = 'final';
        $this->assertSame($before, $after);
    }

    public function test_closing_the_year_leaves_its_months_as_they_were(): void
    {
        $this->playSeptember();
        $this->on('2026-12-20');
        $this->entry('2026-12-20', 'Hall hired', '571', '758', 9000);
        $this->on('2027-01-10');
        $this->closeMonthsUpTo('2026-12');
        $before = $this->report('2026-12');

        $this->on('2027-02-01');
        app(YearEndClosingService::class)->close($this->year->fresh());
        $this->assertSame(1, JournalEntry::where('journal_type', 'closing')->where('is_posted', true)->count());
        $after = $this->report('2026-12');

        $this->assertSame(['75' => '9000.00'], $after['financial']['income_by_group'], 'the closing entry would have taken the year away');
        $this->assertSame(Fingerprint::of($before), Fingerprint::of($after));
        $this->assertFalse(Fingerprint::needsRefiling(Canonical::encode($before), $after));
    }

    public function test_out_of_the_ordinary_items_go_to_the_side_they_belong_to(): void
    {
        // 81 is the book value of what was sold, 82 what it was sold for.
        $this->assertSame(['expenditure', '81'], LedgerSummaryService::placeOf('812', 8));
        $this->assertSame(['income', '82'], LedgerSummaryService::placeOf('822', 8));
        $this->assertSame(['income', '70'], LedgerSummaryService::placeOf('7', 7));
        $this->assertNull(LedgerSummaryService::placeOf('571', 5)[0]);
        // A code that is not a number: its class is what the chart says it is.
        $this->assertSame(['expenditure', '60'], LedgerSummaryService::placeOf('A-1', 6));
    }

    public function test_a_school_with_no_books_sends_none_and_says_why(): void
    {
        $this->on('2026-09-07');
        $this->bill($this->anne, 'Tuition', 100000, null);

        $m = $this->report('2026-09');
        $this->assertSame(['receivables', 'fees_charged', 'students', 'staff', 'fees'], $m['capabilities']);
        $this->assertSame(['receivables'], array_keys($m['financial']), 'left out, not sent as zero');
        $this->assertArrayNotHasKey('integrity', $m);

        $this->assertStringContainsString('Nothing is posted in the books of this school yet', $this->why(Capability::LEDGER, '2026-09'));
        $this->assertStringContainsString('No salary has been paid', $this->why(Capability::PAYROLL, '2026-09'));
        $this->assertStringContainsString('as a budget sheet', $this->why(Capability::BUDGET, '2026-09'));
        $this->assertStringContainsString('No fee has been received', $this->why(Capability::ENROLMENT, '2026-09'));

        // Without books, a month is final ten days after it ends, as before.
        $this->on('2026-10-12');
        $this->assertSame('final', $this->report('2026-09')['status']);
    }

    public function test_the_books_are_sent_from_the_month_of_the_first_posted_entry_on(): void
    {
        $this->on('2026-10-02');
        $draft = $this->entry('2026-10-02', 'Hall hired', '571', '758', 9000, post: false);
        $this->assertStringContainsString('One entry is waiting as a draft', $this->why(Capability::LEDGER, '2026-10'));
        $this->assertNotContains('ledger', $this->report('2026-10')['capabilities']);

        $draft->post();
        $this->assertContains('ledger', $this->report('2026-10')['capabilities']);
        $this->assertNotContains('ledger', $this->report('2026-09')['capabilities']);

        // A month with nothing posted is not a month without income.
        $this->on('2026-11-24');
        $this->assertSame('Nothing is posted in the books for November 2026.', $this->why(Capability::LEDGER, '2026-11'));
    }

    public function test_another_campus_is_not_in_the_books_and_an_entry_of_no_branch_stops_them(): void
    {
        $this->playSeptember();
        $other = Branch::create(['code' => 'OTHER', 'name' => 'OTHER CAMPUS', 'is_active' => true]);
        $entry = $this->entry('2026-09-20', 'Hall hired', '571', '758', 9000);
        $entry->forceFill(['branch_id' => $other->id])->save();

        $this->assertSame(['70' => '60000.00'], $this->report('2026-09')['financial']['income_by_group']);

        $entry->forceFill(['branch_id' => null])->save();
        $this->assertNotContains('ledger', $this->report('2026-09')['capabilities']);
        $this->assertStringContainsString('One entry of the books names no branch', $this->why(Capability::LEDGER, '2026-09'));
    }

    public function test_supplier_debts_come_from_the_books_when_no_bill_is_kept_here(): void
    {
        // Two debts typed by hand, and a payment that settles the older one and part of the next.
        $this->on('2026-10-31');
        $this->entry('2026-08-10', 'Benches bought on credit', '601', '401', 40000);
        $this->entry('2026-10-20', 'Paint bought on credit', '601', '401', 30000);
        $this->entry('2026-10-25', 'Paid to the shop', '401', '571', 45000);

        $this->assertSame(['ageing' => ['0_30' => '25000.00', '31_60' => '0.00', '61_90' => '0.00', '90_plus' => '0.00'], 'total' => '25000.00'], $this->report('2026-10')['financial']['payables']);
        $this->assertSame('40000.00', $this->report('2026-08')['financial']['payables']['total']);
    }

    public function test_a_part_taken_out_of_the_configuration_is_not_sent(): void
    {
        $this->playSeptember();
        config(['edutrustpay.capabilities' => array_diff(config('edutrustpay.capabilities'), ['ledger', 'integrity'])]);

        $this->assertNotContains('ledger', $this->report('2026-09')['capabilities']);
        $this->assertStringContainsString('Switched off', $this->why(Capability::LEDGER, '2026-09'));
    }
}
