<?php

namespace Tests\Feature\Admin;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\DefaultAccountMapping;
use App\Models\EdutrustPaySetting;
use App\Models\Payment;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Services\EdutrustPay\BudgetSheetExporter;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\PaymentRecorder;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Fingerprint;
use EdutrustPay\Contract\Validator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A receipt of a closed month taken back, and the payment typed again with its
 * real date: it is one payment, and counts once at every month end.
 *
 * In every test October holds 70,000 of Anne's by bank and 15,000 of Boris's in
 * cash on the 12th; September 60,000 of Anne's in cash. 250,000 is billed.
 * September to November are closed on 3 December, and the correction is made
 * on the 20th.
 */
class EdutrustPayCorrectedReceiptsTest extends TestCase
{
    use RefreshDatabase, SchoolWithBooks;

    private const MONTHS = ['2026-09' => '2026-09-30', '2026-10' => '2026-10-31', '2026-11' => '2026-11-30', '2026-12' => '2026-12-31'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
    }

    private function threeClosedMonths(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2026-12-20');
    }

    private function takeBack(float $amount, string $why = 'Wrong amount'): void
    {
        $this->done($this->post(route('admin.payments.reverse', Payment::where('amount', $amount)->where('verification_status', 'verified')->latest('id')->firstOrFail()), ['reason' => $why]));
    }

    /** Typed past the counter, which refuses a closed month: as by a version from before it did. */
    private function typeInClosedMonth(StudentEnrollment $pupil, string $fee, float $amount, string $method, string $day): void
    {
        app(PaymentRecorder::class)->record(['student_enrollment_id' => $pupil->id, 'amount' => $amount, 'payment_method' => $method, 'payment_date' => $day,
            'target_fee_id' => StudentFee::where('student_enrollment_id', $pupil->id)->where('fee_category_id', $this->cat[$fee]->id)->value('id'),
            'payment_account_id' => ($method === 'cash' ? $this->till : $this->bank)->id]);
    }

    /** A budget with one line and no fee on it: what comes in is "Not on a budget line". */
    private function budget(): void
    {
        Budget::create(['branch_id' => $this->branch->id, 'title' => '2026/2027', 'budget_code' => 'B-2026', 'type' => 'annual', 'fiscal_year' => '2026', 'is_institutional' => true,
            'start_date' => '2026-09-01', 'end_date' => '2027-08-31', 'total_amount' => 0, 'status' => 'draft']);
        BudgetLine::create(['branch_id' => $this->branch->id, 'code' => 'T.1', 'name' => 'Fees', 'section' => 'income', 'is_header' => false, 'sort_order' => 1, 'status' => true]);
    }

    private function openAgain(string ...$months): void
    {
        foreach ($months as $month) {
            $this->done($this->post(route('admin.accounting-periods.reopen', AccountingPeriod::where('fiscal_year_id', $this->year->id)->whereDate('start_date', $month.'-01')->sole()), ['reason' => 'A receipt to correct', 'reviewed' => 1]));
        }
    }

    private function report(string $period): array
    {
        $payload = Canonical::decode(Canonical::encode(app(PeriodReportBuilder::class)->build($this->branch->id, $period)));
        $this->assertSame([], app(Validator::class)->validate($payload)['errors'], $period.' is a valid report');

        // One school year: the parts of a report agree, whatever was corrected.
        $fees = $payload['operational']['fees'];
        $this->assertSame([$fees['expected'], $fees['owed']], [$payload['operational']['expected_fees'], $payload['financial']['receivables']['total']], $period);
        $this->assertEquals((float) $fees['expected'] - (float) $fees['collected'], (float) $fees['owed'] - (float) $fees['overpaid'], $period);

        return $payload;
    }

    /** @return array<string, array{int, int}> month => collected and owed, in francs */
    private function monthEnds(): array
    {
        return collect(self::MONTHS)->map(function (string $end, string $period) {
            $m = $this->report($period);

            return [(int) $m['operational']['collected'], (int) $m['financial']['receivables']['total']];
        })->all();
    }

    /** @return array<string, int> month => the fee money in the accounts by its end */
    private function ledger(): array
    {
        return collect(self::MONTHS)->map(fn (string $end) => (int) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('e.reference_type', ['fee_payment', 'student_credit'])->where('e.is_posted', true)->whereDate('e.entry_date', '<=', $end)
            ->where('a.class_number', 5)->sum(DB::raw('l.debit - l.credit')))->all();
    }

    /** @return list<string> the fee lines of a month's daybook, which adds up to the change in cash where there are books */
    private function lines(string $period): array
    {
        $book = app(DaybookExporter::class)->document($this->branch->id, $period);
        $cash = $this->report($period)['financial']['cash']['movement'] ?? null;

        if ($cash !== null) {
            $this->assertEquals((float) $cash, (float) $book['money_in'] - (float) $book['money_out'], $period.': the daybook and the change in cash');
        }

        return collect($book['lines'])->where('kind', 'fee')->map(fn (array $l) => substr($l['date'], 5).' '.$l['direction'].' '.(int) (string) $l['amount'].' '.$l['method'])->values()->all();
    }

    public function test_typed_again_in_a_month_that_was_closed_it_counts_from_the_day_the_accounts_have_it(): void
    {
        $this->threeClosedMonths();
        $asClosed = collect(['2026-09', '2026-10', '2026-11'])->mapWithKeys(fn (string $p) => [$p => $this->report($p)]);
        $this->assertSame(['2026-09' => [60000, 140000], '2026-10' => [145000, 105000], '2026-11' => [145000, 105000], '2026-12' => [145000, 105000]], $this->monthEnds());

        $this->takeBack(15000);
        $this->typeInClosedMonth($this->boris, 'Tuition', 12000, 'cash', '2026-10-12');

        $this->assertSame(['2026-09' => [60000, 140000], '2026-10' => [145000, 105000], '2026-11' => [145000, 105000], '2026-12' => [142000, 108000]], $this->monthEnds());
        $this->assertSame($this->ledger(), array_map(fn (array $m) => $m[0], $this->monthEnds()), 'as the accounts have it, at every month end');
        foreach ($asClosed as $period => $before) {
            $this->assertSame(Fingerprint::of($before), Fingerprint::of($this->report($period)), $period.' stays as it was closed, and does not go again');
        }
        $this->assertSame(['10-05 in 70000 bank', '10-12 in 15000 cash'], $this->lines('2026-10'));
        $this->assertEqualsCanonicalizing(['12-20 out 15000 cash', '12-20 in 12000 cash'], $this->lines('2026-12'));
    }

    public function test_typed_again_at_the_counter_in_a_month_opened_for_it(): void
    {
        $this->threeClosedMonths();
        $this->takeBack(15000);
        $this->postJson(route('admin.collect-fees.store-payment'), ['student_fee_id' => StudentFee::where('student_enrollment_id', $this->boris->id)->value('id'), 'amount' => 12000,
            'payment_method' => 'cash', 'payment_date' => '2026-10-12', 'payment_account_id' => $this->till->id])->assertStatus(422)->assertSee('October 2026 is closed');

        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->boris, 'Tuition', 12000, 'cash', '2026-10-12');
        $this->closeMonthsUpTo('2026-11');

        $this->assertSame(['2026-09' => [60000, 140000], '2026-10' => [142000, 108000], '2026-11' => [142000, 108000], '2026-12' => [142000, 108000]], $this->monthEnds());

        // The accounts hold both in October until 20 December, and so does the book of what moved.
        $this->assertSame(['2026-09' => 60000, '2026-10' => 157000, '2026-11' => 157000, '2026-12' => 142000], $this->ledger());
        $this->assertSame(['10-05 in 70000 bank', '10-12 in 15000 cash', '10-12 in 12000 cash'], $this->lines('2026-10'));
        $this->assertSame(['12-20 out 15000 cash'], $this->lines('2026-12'));
    }

    public function test_the_same_amount_another_way_of_paying_another_day_or_another_pupil(): void
    {
        $this->threeClosedMonths();
        $share = fn (string $period) => $this->report($period)['operational']['cash_share'];
        $this->assertSame('0.5172', $share('2026-10'), '75,000 of 145,000');

        // By bank, not in cash.
        $this->takeBack(15000, 'It came by bank');
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->boris, 'Tuition', 15000, 'bank_transfer', '2026-10-12');
        $once = ['2026-09' => [60000, 140000], '2026-10' => [145000, 105000], '2026-11' => [145000, 105000], '2026-12' => [145000, 105000]];
        $this->assertSame($once, $this->monthEnds());
        $this->assertSame(['0.4138', '0.4138'], [$share('2026-10'), $share('2026-12')], '60,000 of 145,000');

        // Taken back again now that October is open: it is gone, and a third one is typed, for the 20th.
        $this->takeBack(15000, 'Wrong day');
        $this->receipt($this->boris, 'Tuition', 15000, 'cash', '2026-10-20');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame($once, $this->monthEnds());

        // A second time after the months were closed. It was Anne's money, for her exam.
        $this->on('2026-12-22');
        $this->takeBack(15000, 'Entered for the wrong pupil');
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->anne, 'Exam fee', 15000, 'cash', '2026-10-20');
        $this->assertSame($once, $this->monthEnds());
        $rows = $this->report('2026-10')['operational']['fees']['rows'];
        $this->assertSame(['Exam fee' => '45000.00', 'Tuition' => '100000.00'], collect($rows)->pluck('collected', 'category')->sortKeys()->all());
        $this->assertSame('0.5172', $share('2026-10'));
    }

    public function test_a_receipt_with_several_parts_and_money_held_as_credit(): void
    {
        $this->playSeptember();
        $this->playOctober();
        // 100,000 for the 85,000 he owes on tuition, 10,000 of books, and 5,000 to keep.
        $this->on('2026-11-10');
        $this->bill($this->boris, 'Exam fee', 10000, null);
        $this->receipt($this->boris, 'Tuition', 100000, 'cash');
        $this->assertSame(2, Payment::where('amount', 100000)->sole()->allocations()->count());
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2027-01-15');
        $before = ['2026-10' => [145000, 105000], '2026-11' => [245000, 20000], '2026-12' => [245000, 20000]];
        $ends = fn () => array_intersect_key($this->monthEnds(), $before);
        $this->assertSame($before, $ends());

        // It was two payments: 50,000 by bank and 40,000 in cash.
        $this->takeBack(100000);
        $this->openAgain('2026-11');
        $this->receipt($this->boris, 'Tuition', 50000, 'bank_transfer', '2026-11-10');
        $this->receipt($this->boris, 'Tuition', 40000, 'cash', '2026-11-12');
        $this->closeMonthsUpTo('2026-11');

        $this->assertSame(['2026-10' => [145000, 105000], '2026-11' => [235000, 25000], '2026-12' => [235000, 25000]], $ends());
        $this->assertSame('0.00', $this->report('2026-11')['operational']['fees']['overpaid']);
    }

    public function test_what_was_paid_before_this_system_put_right_with_a_new_file(): void
    {
        $file = fn (int $amount) => $this->done($this->post(route('admin.prior-payments.upload'), ['csv_file' => UploadedFile::fake()
            ->createWithContent('before.csv', "matricule,amount,date,old_receipt\nTS2,$amount,08/09/2026,0457\n")]));
        $this->playSeptember();
        $file(20000);
        $this->playOctober();
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2026-12-20');
        $this->assertSame(['2026-09' => [80000, 120000], '2026-10' => [165000, 85000], '2026-11' => [165000, 85000], '2026-12' => [165000, 85000]], $this->monthEnds());

        $this->takeBack(20000);
        $file(12000);
        $this->assertSame(['2026-09' => [72000, 128000], '2026-10' => [157000, 93000], '2026-11' => [157000, 93000], '2026-12' => [157000, 93000]], $this->monthEnds());

        // A file sent in later says nothing about a receipt of the counter that was taken back.
        $this->on('2026-12-21');
        $this->takeBack(15000);
        $this->assertSame([157000, 157000, 142000], array_column(array_slice($this->monthEnds(), 1), 0));
        $this->done($this->post(route('admin.prior-payments.upload'), ['csv_file' => UploadedFile::fake()->createWithContent('more.csv', "matricule,amount,date,old_receipt\nTS2,3000,09/09/2026,0458\n")]));
        $this->assertSame([160000, 160000, 145000], array_column(array_slice($this->monthEnds(), 1), 0));
        $this->assertSame(['2026-10' => 145000, '2026-11' => 145000, '2026-12' => 130000], array_slice($this->ledger(), 1), 'and 15,000 of before');
    }

    public function test_typed_again_before_the_first_one_was_taken_back(): void
    {
        $this->threeClosedMonths();
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->boris, 'Tuition', 15000, 'bank_transfer', '2026-10-12');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2027-01-10');
        $this->done($this->post(route('admin.payments.reverse', Payment::where('amount', 15000)->where('payment_method', 'cash')->sole()), ['reason' => 'It came by bank']));

        $this->assertSame(['2026-09' => [60000, 140000], '2026-10' => [145000, 105000], '2026-11' => [145000, 105000], '2026-12' => [145000, 105000]], $this->monthEnds());
    }

    public function test_a_school_that_keeps_no_books_has_it_once_in_the_daybook_too(): void
    {
        DefaultAccountMapping::query()->delete();
        $this->on('2026-09-10');
        $this->bill($this->anne, 'Tuition', 100000, null);
        $this->bill($this->boris, 'Tuition', 100000, null);
        $this->receipt($this->anne, 'Tuition', 60000, 'cash');
        $this->on('2026-10-12');
        $this->receipt($this->boris, 'Tuition', 15000, 'cash');
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2026-12-20');
        $this->takeBack(15000);
        $this->assertSame(['10-12 in 15000 cash'], $this->lines('2026-10'));
        $this->assertSame(['12-20 out 15000 cash'], $this->lines('2026-12'));

        // It was paid in November, by bank. November alone is opened for it.
        $this->openAgain('2026-11');
        $this->receipt($this->boris, 'Tuition', 12000, 'bank_transfer', '2026-11-04');
        $this->closeMonthsUpTo('2026-11');

        $this->assertSame(['10-12 in 15000 cash'], $this->lines('2026-10'), 'as it was closed');
        $this->assertEqualsCanonicalizing(['11-04 out 15000 cash', '11-04 in 12000 bank'], $this->lines('2026-11'));
        $this->assertSame([], $this->lines('2026-12'));
        $this->assertSame(['2026-09' => [60000, 140000], '2026-10' => [75000, 125000], '2026-11' => [72000, 128000], '2026-12' => [72000, 128000]], $this->monthEnds());

        // The budget sheet has the receipts as the page here has them, and says what the daybook has otherwise: this school has no accounts.
        $this->budget();
        $said = fn (string $period) => collect(app(BudgetSheetExporter::class)->document($this->branch->id, $period)['lines'])->where('section', 'other')
            ->map(fn (array $l) => [$l['name'], (int) (string) $l['month'], (int) (string) $l['to_date']])->values()->all();
        $words = 'Counted in another month, or for another amount, in the daybook';
        $this->assertSame([[], [[$words, 15000, 15000]], [[$words, -15000, 0]]], array_map($said, ['2026-10', '2026-11', '2026-12']));
    }

    public function test_what_was_not_typed_again_is_as_before(): void
    {
        $this->playSeptember();
        $this->playOctober();
        // Another payment of his, typed a little late as many are, and long before.
        $this->on('2026-11-03');
        $this->receipt($this->boris, 'Tuition', 5000, 'cash', '2026-10-28');
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2026-12-20');
        $this->takeBack(15000);
        // He pays that day; somebody else pays as much.
        $this->receipt($this->boris, 'Tuition', 12000, 'cash');
        $this->receipt($this->anne, 'Exam fee', 15000, 'cash', '2026-12-18');

        $this->assertSame(['2026-09' => 60000, '2026-10' => 150000, '2026-11' => 150000, '2026-12' => 162000], array_map(fn (array $m) => $m[0], $this->monthEnds()));
        $this->assertSame($this->ledger(), array_map(fn (array $m) => $m[0], $this->monthEnds()));

        // A month still open: taken back, it is gone, and only the new one counts.
        $this->takeBack(12000);
        $this->receipt($this->boris, 'Tuition', 11000, 'cash', '2026-12-19');
        $this->assertSame($this->ledger(), array_map(fn (array $m) => $m[0], $this->monthEnds()));
        $this->assertSame(161000, $this->monthEnds()['2026-12'][0]);
        $this->assertEqualsCanonicalizing(['12-18 in 15000 cash', '12-19 in 11000 cash', '12-20 out 15000 cash'], $this->lines('2026-12'));
    }

    /** @return array<string, int> month => collected, in francs */
    private function collected(): array
    {
        return array_map(fn (array $m) => $m[0], $this->monthEnds());
    }

    public function test_one_typed_again_leaves_a_receipt_taken_back_before_it_where_it_was(): void
    {
        $this->playSeptember();
        $this->playOctober();
        // Boris's 15,000 of October was somebody else's: in October, until it was taken back on 10 November. He pays 40,000 on the 12th.
        $this->on('2026-11-10');
        $this->closeMonthsUpTo('2026-10');
        $this->takeBack(15000);
        $this->on('2026-11-12');
        $this->receipt($this->boris, 'Tuition', 40000, 'cash');
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2026-12-20');
        $this->assertSame(['2026-09' => 60000, '2026-10' => 145000, '2026-11' => 170000, '2026-12' => 170000], $this->collected());

        // The 40,000 were 25,000 that day and 15,000 on 30 October.
        $this->takeBack(40000);
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->boris, 'Tuition', 15000, 'cash', '2026-10-30');
        $this->receipt($this->boris, 'Tuition', 25000, 'cash', '2026-11-12');
        $this->closeMonthsUpTo('2026-11');

        $this->assertSame(['2026-09' => [60000, 140000], '2026-10' => [160000, 90000], '2026-11' => [170000, 80000], '2026-12' => [170000, 80000]], $this->monthEnds());
    }

    /** November holds 40,000 of Boris's of the 12th and 20,000 of the 20th, and both are taken back on 20 December. */
    private function twoTakenBack(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->on('2026-11-12');
        $this->receipt($this->boris, 'Tuition', 40000, 'cash');
        $this->on('2026-11-20');
        $this->receipt($this->boris, 'Tuition', 20000, 'cash');
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2026-12-20');
        $this->assertSame(['2026-09' => 60000, '2026-10' => 145000, '2026-11' => 205000, '2026-12' => 205000], $this->collected());
        $this->takeBack(40000);
        $this->takeBack(20000);
        $this->openAgain('2026-11', '2026-10');
    }

    /** @param  list<array{float, string}>  $typed  amount, day */
    #[DataProvider('whatIsTypedAgain')]
    public function test_of_two_taken_back_the_same_day_each_new_receipt_stands_for_one(array $typed, int $october, int $november, int $december): void
    {
        $this->twoTakenBack();

        foreach ($typed as [$amount, $day]) {
            $this->receipt($this->boris, 'Tuition', $amount, 'cash', $day);
        }

        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(['2026-09' => 60000, '2026-10' => $october, '2026-11' => $november, '2026-12' => $december], $this->collected());
    }

    public static function whatIsTypedAgain(): array
    {
        return [
            // The 20,000 did not come: in November until 20 December.
            'the day says which' => [[[30000, '2026-11-12']], 145000, 195000, 175000],
            'the day says which, the amount is nearer to the other' => [[[25000, '2026-11-12']], 145000, 190000, 170000],
            'the amount says which' => [[[20000, '2026-11-18']], 145000, 205000, 165000],
            'nothing says which: the nearest to what November was' => [[[38000, '2026-11-14']], 145000, 203000, 183000],
            'both' => [[[30000, '2026-11-12'], [18000, '2026-11-20']], 145000, 193000, 193000],
            'both, one with another day, typed first' => [[[28000, '2026-11-13'], [20000, '2026-11-20']], 145000, 193000, 193000],
            'one of them in two parts' => [[[25000, '2026-11-12'], [15000, '2026-11-14']], 145000, 205000, 185000],
        ];
    }

    /**
     * Receipts of a closed month put right in one go, or after a payment that was forgotten.
     *
     * @param  list<array{string, float, string}>  $paid  pupil, amount, day
     * @param  list<array{float, string}>  $back  amount, the day it is taken back
     * @param  list<array{string, float, string}>  $typed  pupil, amount, day, in the order they are typed on 20 December
     */
    #[DataProvider('whatIsPutRightTogether')]
    public function test_receipts_put_right_together_count_once_in_every_closed_month(array $paid, array $back, array $typed, int $october, int $november, int $december): void
    {
        $receipt = fn (string $pupil, float $amount, string $day) => $this->receipt($this->$pupil, $pupil === 'anne' ? 'Exam fee' : 'Tuition', $amount, 'cash', $day);
        $this->playSeptember();
        $this->playOctober();
        foreach ($paid as [$pupil, $amount, $day]) {
            $this->on($day);
            $receipt($pupil, $amount, $day);
        }
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');

        foreach ($back as [$amount, $day]) {
            $this->on($day);
            $this->takeBack($amount);
        }
        $this->on('2026-12-20');
        $this->openAgain('2026-11', '2026-10');
        foreach ($typed as $one) {
            $receipt(...$one);
        }
        $this->closeMonthsUpTo('2026-11');

        $this->assertSame(['2026-09' => 60000, '2026-10' => $october, '2026-11' => $november, '2026-12' => $december], $this->collected());
    }

    public static function whatIsPutRightTogether(): array
    {
        $today = '2026-12-20';

        return [
            'the amount of one in October, the day of one in November' => [
                [['boris', 55000, '2026-10-05'], ['boris', 20000, '2026-11-07']], [[55000, $today], [20000, $today]],
                [['boris', 30000, '2026-10-05'], ['boris', 20000, '2026-11-11']], 175000, 195000, 195000],
            'the same with both in November' => [
                [['boris', 40000, '2026-11-12'], ['boris', 16000, '2026-11-20']], [[40000, $today], [16000, $today]],
                [['boris', 22000, '2026-11-12'], ['boris', 16000, '2026-11-19']], 145000, 183000, 183000],
            'amount and day of both, the later month typed first' => [
                [['boris', 40000, '2026-10-12'], ['boris', 45000, '2026-11-12']], [[40000, $today], [45000, $today]],
                [['boris', 42000, '2026-11-10'], ['boris', 38000, '2026-10-10']], 183000, 225000, 225000],
            'a forgotten payment typed before the right day' => [
                [['boris', 40000, '2026-10-12']], [[40000, $today]],
                [['boris', 25000, '2026-11-20'], ['boris', 40000, '2026-10-10']], 185000, 210000, 210000],
            'a forgotten payment typed before the right pupil' => [
                [['boris', 20000, '2026-10-12']], [[20000, $today]],
                [['boris', 12000, '2026-11-20'], ['anne', 20000, '2026-10-12']], 165000, 177000, 177000],
            // The 5,000 did not come: in November until 4 December.
            'a day on which another receipt had been taken back before' => [
                [['boris', 5000, '2026-11-12'], ['boris', 40000, '2026-11-15']], [[5000, '2026-12-04'], [40000, $today]],
                [['boris', 40000, '2026-11-12']], 145000, 190000, 185000],
            'a pupil of whom another receipt of that day had been taken back before' => [
                [['boris', 5000, '2026-11-12'], ['anne', 20000, '2026-11-12']], [[5000, '2026-12-04'], [20000, $today]],
                [['boris', 20000, '2026-11-12']], 145000, 170000, 165000],

            // The 50,000 did not come: in November until 20 December.
            'the month of one, the other did not come' => [
                [['boris', 20000, '2026-10-09'], ['boris', 50000, '2026-11-11']], [[20000, $today], [50000, $today]],
                [['boris', 20000, '2026-11-21']], 165000, 215000, 165000],
            'a forgotten payment as large as one of the two, typed before both' => [
                [['boris', 30000, '2026-10-22'], ['boris', 20000, '2026-11-16']], [[30000, $today], [20000, $today]],
                [['boris', 20000, '2026-11-20'], ['boris', 25000, '2026-10-22'], ['boris', 20000, '2026-11-16']], 170000, 210000, 210000],
            // 15,000 of 10 October and 25,000 of 5 November, or 25,000 instead and a late 15,000: nobody can tell. October has 15,000 more, and November is as it was.
            'one receipt that was two payments in two months' => [
                [['boris', 40000, '2026-10-12']], [[40000, $today]],
                [['boris', 15000, '2026-10-10'], ['boris', 25000, '2026-11-05']], 200000, 185000, 185000],
        ];
    }

    public function test_two_alike_each_typed_again(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->on('2026-11-12');
        $this->receipt($this->boris, 'Tuition', 20000, 'cash');
        $this->receipt($this->boris, 'Tuition', 20000, 'cash');
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $was = ['2026-09' => 60000, '2026-10' => 145000, '2026-11' => 185000, '2026-12' => 185000];
        $this->assertSame($was, $this->collected());

        $this->on('2026-12-20');
        $this->takeBack(20000, 'It came by bank');
        $this->openAgain('2026-11');
        $this->receipt($this->boris, 'Tuition', 20000, 'bank_transfer', '2026-11-12');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame($was, $this->collected());

        $this->on('2026-12-22');
        $this->done($this->post(route('admin.payments.reverse', Payment::where('amount', 20000)->where('payment_method', 'cash')->where('verification_status', 'verified')->sole()), ['reason' => 'This one too']));
        $this->assertSame(array_replace($was, ['2026-12' => 165000]), $this->collected());
        $this->openAgain('2026-11');
        $this->receipt($this->boris, 'Tuition', 20000, 'bank_transfer', '2026-11-12');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame($was, $this->collected());
    }

    /** Boris's 20,000 of 28 October, brought to the office and typed on 3 November; October is closed after that. */
    private function twentyThousandTypedLate(int $times = 1): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->on('2026-11-03');
        for ($i = 0; $i < $times; $i++) {
            $this->receipt($this->boris, 'Tuition', 20000, 'cash', '2026-10-28');
        }
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2026-12-18');
        $this->takeBack(20000, 'It came by bank');
    }

    public function test_the_same_money_typed_twice_and_taken_back_twice_counts_until_the_second_time(): void
    {
        $this->twentyThousandTypedLate();
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->boris, 'Tuition', 20000, 'bank_transfer', '2026-10-28');
        $this->closeMonthsUpTo('2026-11');
        $once = ['2026-09' => [60000, 140000], '2026-10' => [165000, 85000], '2026-11' => [165000, 85000], '2026-12' => [165000, 85000]];
        $this->assertSame($once, $this->monthEnds());

        // The transfer came to nothing: taken off in January, and not before.
        $this->on('2027-01-05');
        $this->closeMonthsUpTo('2026-12');
        $this->takeBack(20000, 'The bank sent it back');
        $this->assertSame($once, $this->monthEnds());
        $this->assertSame('0.4545', $this->report('2026-12')['operational']['cash_share'], '75,000 of 165,000');
    }

    public function test_two_payments_alike_typed_late_on_one_day_are_two(): void
    {
        $this->twentyThousandTypedLate(times: 2);

        $this->assertSame(['2026-09' => 60000, '2026-10' => 185000, '2026-11' => 185000, '2026-12' => 165000], $this->collected());
        $this->assertSame($this->ledger(), $this->collected());
    }

    public function test_changed_and_changed_back_again(): void
    {
        $this->threeClosedMonths();
        $again = function (string $day, float $was, float $is, string $paidOn) {
            $this->on($day);
            $this->takeBack($was);
            $this->openAgain('2026-11', '2026-10');
            $this->receipt($this->boris, 'Tuition', $is, 'cash', $paidOn);
            $this->closeMonthsUpTo('2026-11');

            return $this->collected();
        };
        $all = fn (int $since) => ['2026-09' => 60000, '2026-10' => $since, '2026-11' => $since, '2026-12' => $since];

        $this->assertSame($all(142000), $again('2026-12-20', 15000, 12000, '2026-10-12'));
        $this->assertSame($all(145000), $again('2026-12-21', 12000, 15000, '2026-10-12'), 'it was right the first time');
        $this->assertSame($all(140000), $again('2026-12-22', 15000, 10000, '2026-10-14'));
        $this->assertSame($all(145000), $again('2026-12-23', 10000, 15000, '2026-10-12'), 'the day too');
    }

    public function test_two_receipts_of_one_day(): void
    {
        $this->playSeptember();
        $this->playOctober();
        // On 12 November Boris pays 10,000 and 40,000, Anne 8,000 and 20,000.
        $this->on('2026-11-12');
        foreach ([10000, 40000] as $amount) {
            $this->receipt($this->boris, 'Tuition', $amount, 'cash');
        }
        foreach ([8000, 20000] as $amount) {
            $this->receipt($this->anne, 'Exam fee', $amount, 'cash');
        }
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(223000, $this->collected()['2026-11']);

        // Boris's 10,000 did not come. His 40,000 were two payments of 20,000.
        $this->on('2026-12-18');
        $this->takeBack(10000, 'It did not come');
        $this->takeBack(20000);
        $this->on('2026-12-20');
        $this->takeBack(40000);
        $this->takeBack(8000);
        $this->openAgain('2026-11');
        $this->receipt($this->boris, 'Tuition', 20000, 'cash', '2026-11-12');
        $this->receipt($this->boris, 'Tuition', 20000, 'bank_transfer', '2026-11-12');
        $this->assertSame(['2026-10' => 145000, '2026-11' => 223000, '2026-12' => 185000], array_slice($this->collected(), 1));

        // Both of Anne's were wrong, and are typed again on the later day.
        $this->receipt($this->anne, 'Exam fee', 9000, 'cash', '2026-11-12');
        $this->receipt($this->anne, 'Exam fee', 19000, 'cash', '2026-11-12');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(['2026-10' => 145000, '2026-11' => 223000, '2026-12' => 213000], array_slice($this->collected(), 1));
    }

    public function test_a_credit_used_goes_with_the_receipt_that_gave_it_and_is_no_receipt_itself(): void
    {
        // Anne's 70,000 of October were 30,000 too many, used on 8 October for her exam.
        $this->threeClosedMonths();
        $credit = fn () => $this->done($this->post(route('admin.payments.reverse', Payment::where('payment_method', 'student_credit')->sole()), ['reason' => 'Taken back']));
        $this->assertSame([145000, 105000], $this->monthEnds()['2026-11']);

        // They were 50,000. What was paid from the credit has to be taken back first.
        DB::beginTransaction();
        $credit();
        $this->takeBack(70000);
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->anne, 'Tuition', 50000, 'bank_transfer', '2026-10-05');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(['2026-09' => [60000, 140000], '2026-10' => [125000, 125000], '2026-11' => [125000, 125000], '2026-12' => [125000, 125000]], $this->monthEnds());
        DB::rollBack();

        // The credit alone is taken back, and she brings 20,000 she paid in November.
        $credit();
        $this->openAgain('2026-11');
        $this->receipt($this->anne, 'Exam fee', 20000, 'cash', '2026-11-28');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(['2026-09' => [60000, 140000], '2026-10' => [145000, 105000], '2026-11' => [165000, 85000], '2026-12' => [165000, 115000]], $this->monthEnds());
    }

    public function test_a_job_looks_for_them_once_and_the_next_job_looks_again(): void
    {
        $this->threeClosedMonths();
        $this->budget();
        $looked = 0;
        DB::listen(function ($query) use (&$looked) {
            $looked += (int) preg_match('/"p"\."taken_back_on" is not null order by/', $query->sql);
        });
        $run = function (string $job) use (&$looked): int {
            $looked = 0;
            $this->artisan("edutrustpay:$job --months=3 --to-date")->assertSuccessful();

            return $looked;
        };
        $sent = fn (string $kind, string $period) => json_decode(app(OutboxService::class)->latest($this->branch->id, $kind, $period)->payload, true);

        $this->takeBack(15000);
        $this->assertSame([1, 1, 1], [$run('report'), $run('daybook'), $run('budget-sheet')]);
        $this->assertSame('130000.00', $sent('report', '2026-12')['operational']['collected']);

        // Typed again between two jobs of one process, as when the hourly delivery prepares them one after the other.
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->boris, 'Tuition', 12000, 'cash', '2026-10-12');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(1, $run('report'));
        $this->assertSame(['142000.00', '142000.00'], array_map(fn (string $p) => $sent('report', $p)['operational']['collected'], ['2026-10', '2026-12']));

        // Each branch looks for itself.
        $other = Branch::create(['code' => 'OTHER', 'name' => 'OTHER CAMPUS', 'is_active' => true]);
        EdutrustPaySetting::create(['branch_id' => $other->id, 'enabled' => true, 'endpoint' => 'https://console.example.test', 'institution_ref' => '22222222-2222-4222-8222-222222222222',
            'key_id' => 'etp_other', 'secret_ciphertext' => 'another-secret-of-sufficient-length']);
        $this->assertSame(2, $run('report'));

        // And nothing is kept once the job is over.
        $this->takeBack(12000);
        $this->assertSame(['2026-10' => 142000, '2026-11' => 142000, '2026-12' => 130000], array_slice($this->collected(), 1));
    }

    public function test_the_settings_page_looks_for_them_once_and_keeps_nothing(): void
    {
        $this->threeClosedMonths();
        $this->takeBack(15000);
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->boris, 'Tuition', 12000, 'cash', '2026-10-12');
        $this->closeMonthsUpTo('2026-11');
        $looked = 0;
        DB::listen(function ($query) use (&$looked) {
            $looked += (int) preg_match('/"p"\."taken_back_on" is not null order by/', $query->sql);
        });

        $this->get(route('admin.edutrustpay.index'))->assertOk()->assertSee('Fees billed and collected so far');
        $this->assertSame(1, $looked);

        $this->takeBack(12000);
        $this->assertSame(['2026-10' => 142000, '2026-11' => 142000, '2026-12' => 130000], array_slice($this->collected(), 1));
    }

    public function test_a_late_payment_of_his_own_does_not_take_a_much_larger_receipt_out_of_a_closed_month(): void
    {
        $this->threeClosedMonths();

        // Anne's 60,000 of September did not come. She brings 5,000 she paid on 28 November.
        $this->takeBack(60000, 'It did not come');
        $this->openAgain('2026-11');
        $this->receipt($this->anne, 'Tuition', 5000, 'cash', '2026-11-28');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(['2026-09' => 60000, '2026-10' => 145000, '2026-11' => 150000, '2026-12' => 90000], $this->collected());
    }

    public function test_a_nought_too_many_and_a_receipt_typed_again_in_three_parts(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->on('2026-11-12');
        $this->receipt($this->boris, 'Tuition', 80000, 'cash');
        $this->on('2026-12-03');
        $this->closeMonthsUpTo('2026-11');
        $this->on('2026-12-20');
        $this->assertSame(225000, $this->collected()['2026-11']);

        // 25,000, 25,000 and 20,000, all on other days.
        $this->takeBack(80000);
        $this->openAgain('2026-11');
        foreach ([[25000, '03'], [25000, '05'], [20000, '09']] as [$amount, $day]) {
            $this->receipt($this->boris, 'Tuition', $amount, 'cash', "2026-11-$day");
        }
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(['2026-09' => 60000, '2026-10' => 145000, '2026-11' => 215000, '2026-12' => 215000], $this->collected());

        // His 15,000 of October were 1,500.
        $this->on('2026-12-22');
        $this->takeBack(15000);
        $this->openAgain('2026-11', '2026-10');
        $this->receipt($this->boris, 'Tuition', 1500, 'cash', '2026-10-12');
        $this->closeMonthsUpTo('2026-11');
        $this->assertSame(['2026-09' => 60000, '2026-10' => 131500, '2026-11' => 201500, '2026-12' => 201500], $this->collected());
    }
}
