<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetAllocation;
use App\Models\BudgetLine;
use App\Models\DefaultAccountMapping;
use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPayRun;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\StudentCredit;
use App\Models\SupplierPayment;
use App\Models\TaxRemittance;
use App\Services\EdutrustPay\BudgetSheetExporter;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\LedgerSummaryService;
use App\Services\StudentCreditRefundService;
use EdutrustPay\Contract\BudgetSheet;
use EdutrustPay\Contract\Daybook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the daybook says each movement was, and a budget sheet that adds up to
 * the money that moved (see SchoolWithBooks for the story).
 */
class EdutrustPayDaybookAndSheetTest extends TestCase
{
    use RefreshDatabase, SchoolWithBooks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
    }

    private function daybook(string $period): array
    {
        $document = app(DaybookExporter::class)->document($this->branch->id, $period);
        $this->assertSame([], Daybook::errors($document));

        return $document;
    }

    /** @return array<string, array{string, string, string}> heading => kind, direction, amount */
    private function byHeading(array $document): array
    {
        return collect($document['lines'])->mapWithKeys(fn ($l) => [$l['heading'] => [$l['kind'], $l['direction'], $l['amount']]])->all();
    }

    public function test_money_that_is_neither_income_nor_spending_says_what_it_is(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->playNovember();
        $this->withdraw($this->bank, 5000, 'owner');
        $this->withdraw($this->bank, 700, 'shortage');
        $this->deposit($this->till, 300, 'surplus');

        // An account opened with money in it, and a deposit from before reasons were asked for.
        $of = ['branch_id' => $this->branch->id, 'payment_account_id' => $this->bank->id, 'transaction_type' => 'credit', 'transaction_date' => '2026-11-02', 'reference_type' => 'deposit', 'balance_after' => 0];
        PaymentAccountTransaction::create($of + ['amount' => 1200, 'title' => PaymentAccountTransaction::OPENING_TITLE]);
        PaymentAccountTransaction::create($of + ['amount' => 80, 'title' => 'From the safe']);

        $this->assertSame(['other', 'in', '1000000.00'], $this->byHeading($this->daybook('2026-09'))['Money put in by the owner']);
        $this->assertSame(['other', 'out', '50000.00'], $this->byHeading($this->daybook('2026-10'))['Loans and advances to staff']);

        $november = $this->byHeading($this->daybook('2026-11'));
        $this->assertSame(['other', 'in', '100000.00'], $november['A loan from someone else']);
        $this->assertSame(['other', 'out', '5000.00'], $november['Money taken by the owner']);
        $this->assertSame(['other', 'in', '1200.00'], $november['Balances when the accounts were opened']);
        $this->assertSame(['other', 'in', '80.00'], $november['Money put into an account, reason not given']);
        // These went to class 6 and 7 of the books.
        $this->assertSame(['expense', 'out', '2500.00'], $november['Bank charges']);
        $this->assertSame(['expense', 'out', '700.00'], $november['Less money counted than the book says']);
        $this->assertSame(['income', 'in', '300.00'], $november['More money counted than the book says']);
    }

    public function test_a_receipt_taken_back_after_its_month_was_closed_is_a_fee_going_out(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $this->playNovember();

        // Boris's 15,000 of October, taken back on 10 November.
        $back = collect($this->daybook('2026-11')['lines'])->where('direction', 'out')->where('kind', 'fee')->values();
        $this->assertCount(1, $back);
        $this->assertSame(['15000.00', '2026-11-10'], [$back[0]['amount'], $back[0]['date']]);
        $this->assertStringContainsString('reversed', $back[0]['description']);
        $this->assertStringStartsWith('payment_reversal:', $back[0]['source_id']);
        $this->assertCount(1, collect($this->daybook('2026-10')['lines'])->where('amount', '15000.00'), 'October keeps it');
        $this->assertSame([], collect($this->daybook('2026-11')['lines'])->filter(fn ($l) => (float) $l['amount'] < 0)->all());
    }

    public function test_a_payment_voided_after_its_month_was_closed_stays_in_it_and_comes_back_later(): void
    {
        $this->playSeptember();
        $this->playOctober();
        $october = $this->daybook('2026-10');
        $this->playNovember();

        // The supplier's cheque of 50,000 and the tax of 20,000, both of October, voided in November.
        $this->on('2026-11-18');
        $this->void();
        $this->assertSame($october['lines'], $this->daybook('2026-10')['lines'], 'October keeps both');

        $back = collect($this->daybook('2026-11')['lines'])->filter(fn ($l) => str_contains($l['source_id'], '_reversal:') && $l['kind'] !== 'fee')
            ->mapWithKeys(fn ($l) => [$l['heading'] => [$l['date'], $l['kind'], $l['direction'], $l['amount'], $l['description']]])->all();
        $this->assertSame([
            'Suppliers' => ['2026-11-18', 'expense', 'in', '50000.00', 'Supplier payment of a closed month voided — Wood and Iron'],
            'Taxes and contributions' => ['2026-11-18', 'remittance', 'in', '20000.00', 'Payment of taxes and contributions of a closed month voided — 2026-10'],
        ], $back);

        foreach (['2026-10', '2026-11'] as $period) {
            $this->assertEquals($this->movement($period), $this->net($this->daybook($period)), $period.': as in the books');
        }
    }

    public function test_a_payment_voided_while_its_month_is_open_is_gone(): void
    {
        $this->playSeptember();
        $this->playOctober();

        $this->void();
        $lines = collect($this->daybook('2026-10')['lines']);
        $this->assertCount(0, $lines->filter(fn ($l) => in_array($l['heading'], ['Suppliers', 'Taxes and contributions'], true)));
        $this->assertCount(0, collect($this->daybook('2026-11')['lines']));
        $this->assertEquals($this->movement('2026-10'), $this->net($this->daybook('2026-10')));
    }

    public function test_with_one_branch_what_names_none_is_its_own(): void
    {
        $this->playSeptember();
        $this->playOctober();
        [$september, $october] = [$this->daybook('2026-09')['lines'], $this->daybook('2026-10')['lines']];

        // As an old import left them.
        foreach (['payments', 'expenses', 'payrolls', 'tax_remittances', 'staff_loans', 'payment_account_transactions', 'payment_accounts'] as $table) {
            DB::table($table)->update(['branch_id' => null]);
        }

        $this->assertSame([$september, $october], [$this->daybook('2026-09')['lines'], $this->daybook('2026-10')['lines']]);
    }

    private function void(): void
    {
        $this->post(route('admin.supplier-payments.void', SupplierPayment::sole()), ['reason' => 'The cheque was never cashed', 'reviewed' => 1])->assertSessionHasNoErrors();
        $this->post(route('admin.tax-remittances.void', TaxRemittance::sole()), ['void_reason' => 'Paid to the wrong office', 'reviewed' => 1])->assertSessionHasNoErrors();
        $this->assertNull(session('error'));
        $this->assertSame([1, 1], [SupplierPayment::whereNotNull('voided_at')->count(), TaxRemittance::whereNotNull('voided_at')->count()]);
    }

    /** The three jobs of a night, with everything received by the console. @return array<string, int> kind and month => version */
    private function night(string $day): array
    {
        Http::fake(['*' => Http::response(['status' => 'accepted'], 202)]);
        $this->on($day);

        foreach (['report', 'daybook', 'budget-sheet'] as $job) {
            $this->artisan("edutrustpay:$job --months=3 --to-date --send");
        }

        return EdutrustPayOutbox::orderBy('sequence')->get()->mapWithKeys(fn ($o) => [$o->kind.' '.$o->period => (int) $o->sequence])->sortKeys()->all();
    }

    private function loseTheBooks(): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('supplier_payments')->update(['journal_entry_id' => null, 'void_journal_entry_id' => null]);
        DB::table('tax_remittances')->update(['journal_entry_id' => null, 'void_journal_entry_id' => null]);
        DB::table('journal_entry_lines')->delete();
        DB::table('journal_entries')->delete();
    }

    public function test_with_the_books_lost_no_poorer_daybook_or_sheet_goes_over_a_good_one(): void
    {
        $this->sheetLines();
        $this->playSeptember();
        $this->playOctober();
        $this->playNovember();
        $this->on('2026-11-18');
        $this->void();
        $sent = $this->night('2026-12-10');

        // Only the books have the day on which the cheque and the tax were voided.
        $this->loseTheBooks();
        $this->assertNotEquals(json_decode(EdutrustPayOutbox::where('kind', 'daybook')->where('period', '2026-10')->sole()->payload, true)['money_out'], (string) $this->daybook('2026-10')['money_out']);

        $still = fn (array $versions) => array_filter($versions, fn ($k) => ! str_starts_with($k, 'report'), ARRAY_FILTER_USE_KEY);
        $this->assertSame($still($sent), $still($this->night('2026-12-11')));

        foreach (['daybook', 'budget_sheet'] as $job) {
            $run = EdutrustPayRun::where('job', $job)->sole();
            $this->assertSame(['data_gone', false], [$run->problem, $run->ok], $job);
        }

        // Lost on purpose: said once for the report of each month, and the rest follows.
        foreach (['2026-09', '2026-10', '2026-11'] as $period) {
            $this->artisan("edutrustpay:report $period --allow-empty --send")->assertSuccessful();
        }

        $after = $this->night('2026-12-12');
        $this->assertSame([2, 2, 2, 2], [$after['daybook 2026-10'], $after['daybook 2026-11'], $after['budget_sheet 2026-10'], $after['budget_sheet 2026-11']]);
        $this->assertTrue(EdutrustPayRun::where('job', 'daybook')->sole()->ok);
    }

    public function test_with_the_books_lost_a_daybook_that_needs_none_is_not_complained_about(): void
    {
        $this->sheetLines();
        $this->playSeptember();
        $this->playOctober();
        $this->playNovember();
        $sent = $this->night('2026-12-10');
        $this->loseTheBooks();
        $now = $this->night('2026-12-11');

        foreach (['daybook', 'budget_sheet'] as $job) {
            $this->assertTrue(EdutrustPayRun::where('job', $job)->sole()->ok, $job);
            $this->assertSame([$sent["$job 2026-10"], $sent["$job 2026-11"]], [$now["$job 2026-10"], $now["$job 2026-11"]], $job);
        }
    }

    /** What the cash and the bank moved by in the month, in the books. */
    private function movement(string $period): float
    {
        return (float) (new LedgerSummaryService($this->branch->id, $period))->cash()['movement']->value();
    }

    private function net(array $daybook): float
    {
        return (float) $daybook['money_in'] - (float) $daybook['money_out'];
    }

    public function test_the_sheet_adds_up_to_the_money_received_and_says_what_is_on_no_line(): void
    {
        $lines = $this->sheetLines();
        $this->playSeptember();
        $this->playOctober();
        $this->playNovember();
        $this->deposit($this->till, 300, 'surplus');

        /*
         * November. Tuition has a line: 40,000 less the 15,000 taken back. The
         * 300 found at the count has none. October: Anne's 40,000 and Boris's
         * 15,000 of tuition; the 30,000 held for her is on no line, and using it
         * on her exam fee brought no money.
         */
        $sheet = $this->sheet('2026-10');
        $this->assertSame(['55000.00', '115000.00'], $this->figures($sheet, 'Tuition received', 'income'));
        $this->assertSame(['30000.00', '30000.00'], $this->figures($sheet, 'Not on a budget line', 'income'));
        // Chalk has a line. The roof (120,000) and the salary have none. The salary is
        // 188,400 on the sheet here, less the 20,000 of an advance he paid back,
        // where the books and the monthly report have its full cost, 208,400.
        $this->assertSame(['8000.00', '33000.00'], $this->figures($sheet, 'Chalk and paper', 'expenditure'));
        $this->assertSame(['308400.00', '308400.00'], $this->figures($sheet, 'Not on a budget line', 'expenditure'));

        $sheet = $this->sheet('2026-11');
        $this->assertSame(['25000.00', '140000.00'], $this->figures($sheet, 'Tuition received', 'income'));
        $this->assertSame(['300.00', '30300.00'], $this->figures($sheet, 'Not on a budget line', 'income'));
        $this->assertSame(['2500.00', '310900.00'], $this->figures($sheet, 'Not on a budget line', 'expenditure'));

        $soFar = 0.0;
        foreach (['2026-09', '2026-10', '2026-11'] as $period) {
            // As the console reads the daybook: fees and income, corrections taken off.
            $received = collect($this->daybook($period)['lines'])->whereIn('kind', ['fee', 'income'])->sum(fn ($l) => (float) $l['amount'] * ($l['direction'] === 'in' ? 1 : -1));
            $soFar += $received;
            $totals = $this->sheet($period)['totals']['income'];
            $this->assertEquals([$received, $soFar], [(float) $totals['month'], (float) $totals['to_date']], $period);
        }

        // A line taken off the sheet since does not take its money with it.
        $lines['Tuition received']->update(['status' => false]);
        $this->assertSame(['25300.00', '170300.00'], $this->figures($this->sheet('2026-11'), 'Not on a budget line', 'income'));
    }

    public function test_the_sheet_leads_to_the_money_that_moved_in_the_daybook(): void
    {
        $this->sheetLines();
        $this->playSeptember();
        $this->playOctober();
        $this->playNovember();

        // Given back to Anne's family, once somebody pays too much again; and October's cheque and tax voided.
        $this->on('2026-11-21');
        $this->receipt($this->anne, 'Exam fee', 50000, 'cash');
        $refunds = app(StudentCreditRefundService::class);
        $refunds->process($refunds->approve($refunds->request(StudentCredit::where('balance', '>', 0)->sole(), 12000, 'The family asked for it')), 'cash', paymentAccountId: $this->till->id);
        $this->void();
        // A bill of December, not paid yet, for the building: on the capital part of the sheet.
        $this->on('2026-12-03');
        $roof = BudgetLine::create(['branch_id' => $this->branch->id, 'code' => 'C.1', 'name' => 'Building', 'section' => 'capital', 'is_header' => false, 'sort_order' => 9, 'status' => true]);
        DefaultAccountMapping::where('mapping_type', 'expense')->where('category_id', $this->cat['Repairs']->id)->update(['budget_line_id' => $roof->id]);

        $names = ['neither' => 'Loans, capital, transfers and refunds (money in has a minus)', 'paid' => 'Salaries, taxes and supplier bills: paid in cash, less the cost counted above'];
        $other = fn (string $period) => collect($this->sheet($period)['lines'])->where('section', 'other')->mapWithKeys(fn ($l) => [$l['name'] => [$l['month'], $l['to_date'], $l['budget']]])->all();

        // The owner's 1,000,000 came in.
        $this->assertSame([$names['neither'] => ['-1000000.00', '-1000000.00', '0.00']], $other('2026-09'));
        /*
         * October: 50,000 advanced to Sam. Paid 151,600 to him, 20,000 to the tax
         * office and 50,000 to the supplier: 221,600. The sheet counts 188,400 for
         * the salary and 120,000 for the roof.
         */
        $this->assertSame([$names['neither'] => ['50000.00', '-950000.00', '0.00'], $names['paid'] => ['-86800.00', '-86800.00', '0.00']], $other('2026-10'));
        // November: 100,000 borrowed, 12,000 given back; the cheque and the tax came back.
        $this->assertSame([$names['neither'] => ['-88000.00', '-1038000.00', '0.00'], $names['paid'] => ['-70000.00', '-156800.00', '0.00']], $other('2026-11'));

        $soFar = 0.0;
        foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $period) {
            $moved = $this->net($this->daybook($period));
            $soFar += $moved;
            $t = $this->sheet($period)['totals'];
            $adds = fn (string $column) => (float) $t['income'][$column] - (float) $t['expenditure'][$column] - (float) ($t['capital'][$column] ?? 0) - (float) $t['other'][$column];
            $this->assertEquals([$moved, $soFar], [$adds('month'), $adds('to_date')], $period);
        }
        $this->assertSame('120000.00', $this->sheet('2026-12')['totals']['capital']['to_date']);
    }

    public function test_a_sheet_says_what_it_cannot_explain(): void
    {
        $this->sheetLines();
        $this->playSeptember();

        // Money of a branch since closed: on the sheet here, which adds up everything, and not in this branch's daybook.
        $closed = Branch::create(['code' => 'OLD', 'name' => 'OLD CAMPUS', 'is_active' => false]);
        DB::table('expenses')->update(['branch_id' => $closed->id]);

        $sheet = $this->sheet('2026-09');
        $this->assertSame(['-25000.00', '-25000.00'], $this->figures($sheet, 'Counted in another month, or for another amount, in the daybook', 'other'));
        $t = $sheet['totals'];
        $this->assertEquals($this->net($this->daybook('2026-09')), (float) $t['income']['month'] - (float) $t['expenditure']['month'] - (float) $t['other']['month']);
    }

    public function test_a_sheet_whose_lines_hold_everything_has_no_such_line(): void
    {
        $this->sheetLines();
        $this->playSeptember();

        $this->assertNull(collect($this->sheet('2026-09')['lines'])->firstWhere('name', 'Not on a budget line'));
    }

    public function test_the_same_lines_go_whatever_the_language_of_the_person_who_sends(): void
    {
        $this->playSeptember();
        $english = $this->daybook('2026-09')['lines'];
        app()->setLocale('fr');

        $this->assertSame($english, $this->daybook('2026-09')['lines']);
        $this->assertSame('fr', app()->getLocale());
    }

    private function withdraw(PaymentAccount $from, float $amount, string $reason): void
    {
        $this->post(route('admin.payment-account.withdraw', $from), ['amount' => $amount, 'transaction_date' => today()->toDateString(), 'reason' => $reason, 'reviewed' => 1])->assertSessionHasNoErrors();
        $this->assertNull(session('error'));
    }

    private function sheet(string $period): array
    {
        $sheet = app(BudgetSheetExporter::class)->document($this->branch->id, $period);
        $this->assertSame([], BudgetSheet::errors($sheet));

        return $sheet;
    }

    /** @return array{string, string} month, so far */
    private function figures(array $sheet, string $name, string $section): array
    {
        $line = collect($sheet['lines'])->where('section', $section)->where('name', $name)->sole();

        return [$line['month'], $line['to_date']];
    }

    /** @return array<string, BudgetLine> */
    private function sheetLines(): array
    {
        BudgetLine::query()->update(['status' => false]);
        $of = ['branch_id' => $this->branch->id];
        $budget = Budget::create($of + ['title' => '2026/2027', 'budget_code' => 'B-2026', 'type' => 'annual', 'fiscal_year' => '2026', 'is_institutional' => true,
            'start_date' => '2026-09-01', 'end_date' => '2027-08-31', 'total_amount' => 0, 'status' => 'draft']);

        $lines = [];
        foreach ([['Tuition received', 'income', 'fee_payment', 'Tuition'], ['Chalk and paper', 'expenditure', 'expense', 'Chalk']] as $i => [$name, $section, $mapping, $category]) {
            $lines[$name] = BudgetLine::create($of + ['code' => 'T.'.$i, 'name' => $name, 'section' => $section, 'is_header' => false, 'sort_order' => $i, 'status' => true]);
            BudgetAllocation::create($of + ['budget_id' => $budget->id, 'budget_line_id' => $lines[$name]->id, 'title' => $name, 'allocated_amount' => 500000, 'spent_amount' => 0, 'remaining_amount' => 500000]);
            DefaultAccountMapping::where('mapping_type', $mapping)->where('category_id', $this->cat[$category]->id)->update(['budget_line_id' => $lines[$name]->id]);
        }

        return $lines;
    }
}
