<?php

namespace Tests\Feature\Admin;

use App\Models\AccountingPeriod;
use App\Models\DefaultAccountMapping;
use App\Models\Payment;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\PaymentRecorder;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Fingerprint;
use EdutrustPay\Contract\Validator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
}
