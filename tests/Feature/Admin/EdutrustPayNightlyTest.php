<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\EdutrustPayController;
use App\Models\Branch;
use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPayRun;
use App\Models\EdutrustPaySetting;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\StudentFee;
use App\Services\EdutrustPay\BudgetSheetExporter;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\LedgerSummaryService;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\EdutrustPay\RunLog;
use App\Services\EdutrustPay\SchedulerPulse;
use App\Support\BranchContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What goes to the console from one night to the next: every month that
 * changed, however old, and no other; never an empty month in place of a good
 * one; and when something could not be prepared, somebody is told and it is
 * tried again the same day.
 */
class EdutrustPayNightlyTest extends TestCase
{
    use RefreshDatabase, SchoolWithBooks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
        Http::fake(self::console());
    }

    /** What the console says when all is well. */
    private static function console(): array
    {
        return ['*/heartbeat' => Http::response(['status' => 'ok'], 200), '*' => Http::response(['status' => 'accepted'], 202)];
    }

    /** The three jobs of the night, then delivery. */
    private function night(string $day): void
    {
        $this->on($day);

        foreach (['report', 'daybook', 'budget-sheet'] as $job) {
            $this->artisan("edutrustpay:$job --months=3 --to-date");
        }

        $this->artisan('edutrustpay:flush')->assertSuccessful();
    }

    /** @return array<string, int> month => version, of everything of a kind that has reached the console */
    private function sent(string $kind): array
    {
        return EdutrustPayOutbox::where('kind', $kind)->where('status', 'delivered')->orderBy('period')
            ->selectRaw('period, MAX(sequence) as seq')->groupBy('period')->pluck('seq', 'period')->map(fn ($s) => (int) $s)->all();
    }

    private function run_(string $job): EdutrustPayRun
    {
        return EdutrustPayRun::where('job', $job)->sole();
    }

    public function test_a_school_sends_its_year_from_the_beginning_then_only_what_changes_however_old(): void
    {
        $this->playSeptember();
        $this->playOctober();

        $this->night('2027-02-20');
        $year = ['2026-09' => 1, '2026-10' => 1, '2026-11' => 1, '2026-12' => 1, '2027-01' => 1, '2027-02' => 1];
        $this->assertSame($year, $this->sent('report'));
        $this->assertSame($year, $this->sent('daybook'));

        $this->night('2027-02-21');
        $this->assertSame($year, $this->sent('report'), 'nothing changed, nothing goes');
        $this->assertSame($year, $this->sent('daybook'));

        // Entered in February for November: three months were the limit before.
        $this->expense('Chalk', 4000, '2026-11-20');
        $this->night('2027-02-22');
        $this->assertSame(['2026-09' => 1, '2026-10' => 1, '2026-11' => 2, '2026-12' => 1, '2027-01' => 1, '2027-02' => 1], $this->sent('daybook'));
        $this->assertSame(['2026-09' => 1, '2026-10' => 1, '2026-11' => 2, '2026-12' => 1, '2027-01' => 1, '2027-02' => 1], $this->sent('report'));

        // Money found missing in September lowers the cash each later month with books starts from.
        $this->expense('Chalk', 1000, '2026-09-28');
        $this->night('2027-02-23');
        $this->assertSame(['2026-09' => 2, '2026-10' => 2, '2026-11' => 3, '2026-12' => 1, '2027-01' => 1, '2027-02' => 1], $this->sent('report'));
        $this->assertSame(['2026-09' => 2, '2026-10' => 1, '2026-11' => 2, '2026-12' => 1, '2027-01' => 1, '2027-02' => 1], $this->sent('daybook'));
    }

    public function test_a_month_sent_while_it_was_running_goes_once_more_when_it_is_over(): void
    {
        $this->playSeptember();
        $this->playOctober();

        $this->night('2026-11-20');
        $this->night('2026-11-21');
        $this->assertSame(1, $this->sent('report')['2026-11'], 'nothing changed');
        $ages = fn () => json_decode(EdutrustPayOutbox::where('kind', 'report')->where('period', '2026-11')->latest('sequence')->first()->payload, true)['financial']['receivables']['ageing'];
        $this->assertSame(['20000.00', '85000.00'], [$ages()['31_60'], $ages()['61_90']], '31 and 74 days');

        // The computer was off until January, and nothing was entered for November.
        $this->night('2027-01-20');
        $this->assertSame(['20000.00', '85000.00'], [$ages()['31_60'], $ages()['61_90']], '41 and 84 days on 30 November');
        $this->assertSame(['2026-11' => 2, '2026-12' => 1], array_intersect_key($this->sent('report'), ['2026-11' => 1, '2026-12' => 1]));
        $this->night('2027-01-21');
        $this->assertSame(2, $this->sent('report')['2026-11'], 'once');
        $this->assertSame(1, $this->sent('daybook')['2026-11'], 'what moved in it is the same');
    }

    public function test_a_discount_or_a_new_colleague_does_not_send_old_months_again(): void
    {
        $this->playSeptember();
        $this->night('2027-02-20');

        $fee = StudentFee::firstOrFail();
        $fee->update(['discount_amount' => 10000, 'net_amount' => $fee->net_amount - 10000, 'balance' => $fee->balance - 10000]);
        $this->night('2027-02-21');

        // It is written on a fee of September. Only the months not yet settled say so.
        $this->assertSame(['2026-09' => 1, '2026-10' => 1, '2026-11' => 1, '2026-12' => 1, '2027-01' => 1, '2027-02' => 2], $this->sent('report'));
    }

    public function test_a_month_sent_before_the_figures_were_worked_out_this_way_is_compared_once_more(): void
    {
        $this->playSeptember();
        $this->night('2027-02-20');

        // As the old version sent it: today's debts, and nothing about how it was worked out.
        $old = EdutrustPayOutbox::where('kind', 'report')->where('period', '2026-12')->sole();
        $payload = json_decode($old->payload, true);
        $payload['financial']['receivables'] = ['total' => '1.00', 'ageing' => ['0_30' => '1.00', '31_60' => '0.00', '61_90' => '0.00', '90_plus' => '0.00']];
        $old->update(['payload' => json_encode($payload), 'built_with' => null]);
        EdutrustPayOutbox::where('kind', 'report')->where('period', '2027-01')->update(['built_with' => null]);

        $this->night('2027-02-21');
        $this->assertSame(2, $this->sent('report')['2026-12'], 'what was owed is put right');
        $this->assertSame(1, $this->sent('report')['2027-01'], 'the same figures are not sent twice');
        $this->assertSame(PeriodReportBuilder::RULES, EdutrustPayOutbox::where('kind', 'report')->where('period', '2027-01')->sole()->built_with);

        $this->night('2027-02-22');
        $this->assertSame(2, $this->sent('report')['2026-12'], 'once');
    }

    public function test_a_debt_sent_for_a_month_before_the_first_bill_is_put_right(): void
    {
        // The old version sent today's debt for every month, also for August.
        $this->playSeptember();
        EdutrustPayOutbox::create(['branch_id' => $this->branch->id, 'kind' => 'report', 'period' => '2026-08', 'sequence' => 1, 'status' => 'delivered', 'delivered_at' => now(), 'payload_hash' => 'x',
            'payload' => json_encode(['period' => '2026-08', 'status' => 'final', 'capabilities' => ['receivables'],
                'financial' => ['receivables' => ['total' => '140000.00', 'ageing' => ['0_30' => '140000.00', '31_60' => '0.00', '61_90' => '0.00', '90_plus' => '0.00']]]])]);

        $this->night('2026-10-20');

        $this->assertSame(2, $this->sent('report')['2026-08']);
        $this->assertStringNotContainsString('receivables', EdutrustPayOutbox::where('kind', 'report')->where('period', '2026-08')->where('sequence', 2)->sole()->payload);
        $this->assertTrue($this->run_('report')->ok);
    }

    public function test_a_month_whose_records_are_gone_is_not_replaced_by_an_empty_one(): void
    {
        $this->playSeptember();
        $this->night('2027-02-20');
        $before = EdutrustPayOutbox::where('kind', 'daybook')->where('period', '2026-09')->sole()->payload;

        // The old year is cleared out of the system.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        foreach (['payment_allocations', 'payments', 'expenses', 'payment_account_transactions', 'journal_entry_lines', 'journal_entries', 'student_fees'] as $table) {
            DB::table($table)->delete();
        }

        $this->night('2027-02-21');
        $this->assertSame(1, $this->sent('daybook')['2026-09']);
        $this->assertSame(1, $this->sent('report')['2026-09']);
        $this->assertSame($before, EdutrustPayOutbox::where('kind', 'daybook')->where('period', '2026-09')->sole()->payload);

        $this->assertSame(['data_gone', false], [$this->run_('daybook')->problem, $this->run_('daybook')->ok]);
        $this->get(route('admin.edutrustpay.index'))->assertOk()
            ->assertSee('The records behind September 2026 are no longer in this system.')
            ->assertSee('What was sent before is left as it is on the console');

        // Removed on purpose: somebody says so.
        $this->artisan('edutrustpay:daybook 2026-09 --allow-empty --send')->assertSuccessful();
        $this->assertSame(2, $this->sent('daybook')['2026-09']);
    }

    public function test_something_recorded_for_no_branch_leaves_the_good_reports_and_says_why(): void
    {
        $this->playSeptember();
        $of = ['branch_id' => Branch::create(['code' => 'OTHER', 'name' => 'OTHER CAMPUS', 'is_active' => true])->id];
        EdutrustPaySetting::create($of + ['enabled' => true, 'endpoint' => 'https://console.example.test', 'institution_ref' => '22222222-2222-4222-8222-222222222222',
            'key_id' => 'etp_other', 'secret_ciphertext' => 'another-secret-of-sufficient-length']);
        $this->entry('2026-09-20', 'Hall hired', '571', '758', 9000)->forceFill($of)->save();
        $this->night('2026-10-20');
        $september = fn () => EdutrustPayOutbox::where('kind', 'report')->where('period', '2026-09')->where('status', 'delivered')->orderBy('id')->get();
        $this->assertSame([1, 1], $september()->pluck('sequence')->all());
        $before = $september()->pluck('payload')->all();

        // The owner, looking at all branches at once, records the chalk of September.
        $this->withSession([BranchContext::SESSION_KEY => BranchContext::ALL]);
        BranchContext::flush();
        $this->expense('Chalk', 500, '2026-09-28');
        $this->withSession([BranchContext::SESSION_KEY => $this->branch->id]);
        $nameless = JournalEntry::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame([null, 'Expense - Chalk'], [$nameless->branch_id, $nameless->description]);

        $this->night('2026-10-21');
        $this->assertSame($before, $september()->pluck('payload')->all(), 'both keep what they have');
        $runs = EdutrustPayRun::where('job', 'report')->get();
        $this->assertSame([['no_branch', '2026-09'], ['no_branch', '2026-09']], $runs->map(fn ($r) => [$r->problem, $r->months])->all());
        $this->get(route('admin.edutrustpay.index'))->assertOk()
            ->assertSee('Something in the books names no branch')->assertSee('cannot be told apart for September 2026')->assertSee($nameless->entry_number);
        // The daybook has the expense too, and would look complete without it.
        $daybooks = fn () => EdutrustPayOutbox::where('kind', 'daybook')->where('period', '2026-09')->where('status', 'delivered')->orderBy('id')->pluck('sequence')->all();
        $this->assertSame([1, 1], $daybooks());
        $this->assertSame([['no_branch', '2026-09'], ['no_branch', '2026-09']], EdutrustPayRun::where('job', 'daybook')->get()->map(fn ($r) => [$r->problem, $r->months])->all());

        $this->artisan('edutrustpay:heartbeat');
        $this->assertSame('Alive. Monthly report and daybook not prepared since 21 October: something recorded there names no branch, so what was sent before stands. '
            .'Budget sheet not prepared since 20 October: this system has several branches and their money cannot be told apart.',
            json_decode(EdutrustPayOutbox::where('kind', 'heartbeat')->where('branch_id', $this->branch->id)->sole()->payload, true)['note']);

        // Closing a year for all branches at once is in no figure, and stops nothing.
        $nameless->forceFill(['journal_type' => 'closing'])->save();
        $this->assertSame([], (new LedgerSummaryService($this->branch->id, '2026-09'))->entriesOfNoBranch());

        $nameless->forceFill(['journal_type' => 'general', 'branch_id' => $this->branch->id])->save();
        DB::table('expenses')->whereNull('branch_id')->update(['branch_id' => $this->branch->id]);
        $this->night('2026-10-22');
        $this->assertSame([1, 1, 2], $september()->pluck('sequence')->all());
        $this->assertSame([1, 1, 2], $daybooks());
        $this->assertSame('25500.00', json_decode($september()->last()->payload, true)['financial']['expenditure_by_group']['60']);
        $this->assertTrue($runs->first()->fresh()->ok);
    }

    public function test_an_expense_taken_out_of_a_month_still_being_worked_on_is_a_correction(): void
    {
        $this->on('2026-10-05');
        $this->deposit($this->till, 50000, 'owner');
        $this->expense('Chalk', 7000, '2026-10-05');
        $this->on('2026-11-02');
        $this->expense('Chalk', 9000, '2026-11-02');
        $this->night('2026-11-03');

        Expense::where('amount', 9000)->sole()->delete();
        $this->night('2026-11-04');

        $this->assertSame(['2026-10' => 1, '2026-11' => 2], array_intersect_key($this->sent('daybook'), ['2026-10' => 1, '2026-11' => 1]));
        $this->assertTrue($this->run_('daybook')->ok);
    }

    public function test_a_system_set_up_again_does_not_take_the_consoles_figures_away(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['error' => 'sequence_conflict', 'current_sequence' => 3], 409)]);

        // Nothing is entered here yet, and the console holds a real September.
        $this->on('2026-10-20');
        $this->artisan('edutrustpay:daybook 2026-09 --send');

        $row = EdutrustPayOutbox::where('kind', 'daybook')->sole();
        $this->assertSame([1, 'failed'], [(int) $row->sequence, $row->status]);
    }

    public function test_a_job_that_failed_is_told_on_the_page_and_to_the_console_and_tried_again_the_same_day(): void
    {
        $this->playSeptember();
        $broken = \Mockery::mock(BudgetSheetExporter::class);
        $broken->shouldReceive('document')->andThrow(new QueryException('mysql', 'select secret from supplier_bill_lines', [], new \Exception('Table does not exist')));
        $this->app->instance(BudgetSheetExporter::class, $broken);

        $this->night('2026-11-05');
        $run = $this->run_('budget_sheet');
        $this->assertSame([false, 'database', 1], [$run->ok, $run->problem, $run->tries]);
        $this->assertTrue($this->run_('report')->ok, 'the others are not held back');

        $page = $this->get(route('admin.edutrustpay.index'))->assertOk();
        $page->assertSee('Not prepared since 5 November 2026')->assertSee('The database did not answer, or refused.')->assertSee('It is tried again every hour');
        $page->assertDontSee('select secret');

        $this->artisan('edutrustpay:heartbeat')->assertSuccessful();
        $note = json_decode(EdutrustPayOutbox::where('kind', 'heartbeat')->sole()->payload, true)['note'];
        $this->assertSame('Alive. Budget sheet not prepared since 5 November: the database did not answer, or refused.', $note);

        // Twenty minutes later is too soon; an hour later it is tried, and works.
        $this->travel(20)->minutes();
        $this->artisan('edutrustpay:flush');
        $this->assertSame(1, $this->run_('budget_sheet')->tries);

        $this->app->forgetInstance(BudgetSheetExporter::class);
        $this->app->bind(BudgetSheetExporter::class);
        $this->travel(40)->minutes();
        $this->artisan('edutrustpay:flush');
        $run = $this->run_('budget_sheet');
        $this->assertSame([true, null, null], [$run->ok, $run->problem, $run->failed_since]);

        $this->artisan('edutrustpay:heartbeat');
        $this->assertSame('Alive.', json_decode(EdutrustPayOutbox::where('kind', 'heartbeat')->sole()->payload, true)['note']);
    }

    public function test_the_check_in_says_whole_sentences_only(): void
    {
        $this->on('2026-11-05');
        $jobs = ['report' => 'data_gone', 'daybook' => 'no_branch', 'budget_sheet' => 'several_branches'];
        foreach ($jobs as $job => $reason) {
            RunLog::finish(RunLog::start($this->branch->id, $job), [['period' => '2026-09', 'reason' => $reason, 'detail' => '']]);
        }
        $this->on('2026-12-05');
        $first = 'Alive. Monthly report not prepared since 5 November: the records are no longer in the system, so what was sent before stands.';
        $this->assertSame($first.' Daybook not prepared since 5 November: something recorded there names no branch, so what was sent before stands. And more.', RunLog::note($this->branch->id, 0));

        // The longest it can get still fits, and still ends with a full stop.
        foreach (['several_branches', 'data_gone', 'no_branch', 'database', 'invalid', 'unfinished', 'unexpected'] as $reason) {
            foreach (array_keys($jobs) as $n => $job) {
                EdutrustPayRun::where('job', $job)->update(['problem' => $reason, 'failed_since' => "2026-09-1$n 03:00:00"]);
            }
            foreach ([0, 2] as $undelivered) {
                $note = RunLog::note($this->branch->id, $undelivered);
                $this->assertLessThanOrEqual(255, mb_strlen($note));
                $this->assertStringEndsWith('.', $note);
                $this->assertTrue(str_ends_with($note, 'And more.') || (str_contains($note, 'Budget sheet') && ($undelivered === 0 || str_ends_with($note, 'Reports are also failing to deliver.'))), $note);
            }
        }
    }

    public function test_a_job_cut_short_says_that_the_database_may_have_stopped_too(): void
    {
        // The database went away in the middle: not even that could be written down.
        $this->on('2026-11-05');
        RunLog::start($this->branch->id, 'report');
        $this->travel(2)->hours();

        $this->get(route('admin.edutrustpay.index'))->assertOk()
            ->assertSee('the computer was switched off or ran out of memory, or the database stopped answering.');
        app()->setLocale('fr');
        $this->assertStringContainsString('ou la base de données ne répondait plus', RunLog::inWords($this->run_('report')));
    }

    public function test_a_job_that_keeps_failing_is_not_tried_all_day(): void
    {
        $this->playSeptember();
        $broken = \Mockery::mock(DaybookExporter::class);
        $broken->shouldReceive('document')->andThrow(new \RuntimeException('Something odd.'));
        $this->app->instance(DaybookExporter::class, $broken);

        $this->on('2026-11-05');
        $this->artisan('edutrustpay:daybook --months=3 --to-date');
        for ($hour = 0; $hour < 10; $hour++) {
            $this->travel(60)->minutes();
            $this->artisan('edutrustpay:flush');
        }

        $this->assertSame(4, $this->run_('daybook')->tries);
        $this->get(route('admin.edutrustpay.index'))->assertSee('Something odd.')->assertSee('For the technician');
    }

    public function test_a_night_the_computer_was_off_is_made_up_for_in_the_morning(): void
    {
        $this->playSeptember();
        $this->travelTo('2026-10-20 03:00:00');
        $this->artisan('edutrustpay:report --months=3 --to-date');
        $this->artisan('edutrustpay:daybook --months=3 --to-date');
        $this->artisan('edutrustpay:budget-sheet --months=3 --to-date');
        $this->artisan('edutrustpay:flush');

        $this->travelTo('2026-10-20 15:00:00');
        $this->expense('Chalk', 3000, '2026-10-20');
        $this->artisan('edutrustpay:flush');
        $this->assertSame(1, $this->sent('daybook')['2026-10'], 'delivery does not prepare anything on an ordinary day');

        // Off from the evening of the 20th; switched on at eight.
        $this->travelTo('2026-10-21 08:00:00');
        $this->artisan('edutrustpay:flush');
        $this->assertSame(2, $this->sent('daybook')['2026-10']);
    }

    public function test_a_check_in_missed_because_the_computer_was_off_goes_with_the_hourly_delivery(): void
    {
        $this->playSeptember();
        $checkIns = fn () => Http::recorded(fn ($request) => str_ends_with($request->url(), '/heartbeat'))->map(fn ($pair) => json_decode($pair[0]->body(), true))->values();

        $this->travelTo('2026-10-20 08:00:00');
        $this->artisan('edutrustpay:flush');
        $this->assertCount(0, $checkIns(), 'a new school is only written down');
        $this->travelTo('2026-10-21 05:30:00');
        $this->artisan('edutrustpay:heartbeat');
        $this->travelTo('2026-10-21 06:00:00');
        $this->artisan('edutrustpay:flush');
        $this->assertCount(1, $checkIns());

        // On at half past five the next day too: nothing to make up for.
        $this->travelTo('2026-10-22 05:30:00');
        $this->artisan('edutrustpay:heartbeat');
        foreach (['06:00', '12:00', '18:00'] as $hour) {
            $this->travelTo("2026-10-22 $hour:00");
            $this->artisan('edutrustpay:flush');
        }
        $this->assertCount(2, $checkIns());

        // Then off until the 4th of November, and one job cannot be prepared.
        $broken = \Mockery::mock(BudgetSheetExporter::class);
        $broken->shouldReceive('document')->andThrow(new \RuntimeException('Something odd.'));
        $this->app->instance(BudgetSheetExporter::class, $broken);
        $this->travelTo('2026-11-04 08:00:00');
        $this->artisan('edutrustpay:flush');
        $this->assertCount(3, $checkIns());
        $this->assertSame(['Alive. Budget sheet not prepared since 4 November: an error in the school’s system.', 0], [$checkIns()[2]['note'], $checkIns()[2]['pending_reports']], 'after what was late: it tells how that went');

        $this->travelTo('2026-11-04 17:00:00');
        $this->artisan('edutrustpay:flush');
        $this->assertCount(3, $checkIns(), 'once a day');

        // Never on at half past five: one a day all the same.
        foreach (['05', '06'] as $day) {
            foreach (['08', '10', '16'] as $hour) {
                $this->travelTo("2026-11-$day $hour:00:00");
                $this->artisan('edutrustpay:flush');
            }
        }
        $this->assertCount(5, $checkIns());
    }

    public function test_a_computer_on_in_office_hours_only_checks_in_every_day(): void
    {
        $this->artisan('edutrustpay:flush');
        $checkIns = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function ($request) use (&$checkIns) {
            $isCheckIn = str_ends_with($request->url(), '/heartbeat');
            $checkIns = [...$checkIns, ...($isCheckIn ? [now()->format('d H:i')] : [])];

            return Http::response(['status' => $isCheckIn ? 'ok' : 'accepted'], $isCheckIn ? 200 : 202);
        });

        for ($day = 5; $day <= 19; $day++) {
            foreach (range(8, 17) as $hour) {
                // A delivery starts a few seconds sooner or later each time.
                $this->travelTo(sprintf('2026-10-%02d %02d:00:%02d', $day, $hour, ($day * 7 + $hour) % 5));
                $this->artisan('edutrustpay:flush');
            }
        }

        $this->assertSame(array_map(fn (int $day) => sprintf('%02d 08:00', $day), range(5, 19)), $checkIns);

        // On through the night: not before six, when the one of half past five is there.
        foreach (['20 00:00', '20 05:00'] as $at) {
            $this->travelTo("2026-10-$at:00");
            $this->artisan('edutrustpay:flush');
        }
        $this->travelTo('2026-10-20 05:30:00');
        $this->artisan('edutrustpay:heartbeat');
        foreach (['20 06:00', '20 23:00', '21 05:00', '21 06:00'] as $at) {
            $this->travelTo("2026-10-$at:00");
            $this->artisan('edutrustpay:flush');
        }
        $this->assertSame(['20 06:00', '21 06:00'], array_slice($checkIns, 15), 'the 21st had none at half past five');
    }

    public function test_only_the_branch_that_is_late_checks_in_again(): void
    {
        // As an earlier version left it: check-ins received, and no note of when they were made.
        $other = Branch::create(['code' => 'OTHER', 'name' => 'OTHER CAMPUS', 'is_active' => true]);
        EdutrustPaySetting::create(['branch_id' => $other->id, 'enabled' => true, 'endpoint' => 'https://console.example.test', 'institution_ref' => '22222222-2222-4222-8222-222222222222',
            'key_id' => 'etp_other', 'secret_ciphertext' => 'another-secret-of-sufficient-length']);
        $this->on('2026-10-20');
        foreach ([$this->branch->id => 26, $other->id => 4] as $branchId => $hours) {
            EdutrustPayOutbox::create(['branch_id' => $branchId, 'kind' => 'heartbeat', 'period' => null, 'sequence' => 1, 'payload' => '{}', 'payload_hash' => 'x', 'status' => 'delivered', 'delivered_at' => now()->subHours($hours)]);
        }

        $this->artisan('edutrustpay:flush');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('X-Edutrust-Key-Id', 'etp_test'));
    }

    /** From now on this is what answers at the console's address; without a body, the console as it should. */
    private function answer(array|string|null $body = null, int $status = 200): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake($body === null ? self::console() : ['*' => Http::response($body, $status)]);
    }

    public function test_the_page_of_a_hotspot_is_not_taken_for_the_consoles_yes(): void
    {
        $this->playSeptember();

        foreach (['<html><body>Welcome! Accept the terms to go online.</body></html>', ['status' => 'ok', 'service' => 'something else'], ''] as $page) {
            $this->answer($page, 200);
            $this->night('2026-10-20');

            $this->assertSame(0, EdutrustPayOutbox::where('status', '!=', 'pending')->count(), 'nothing was received, and nothing refused');
            Http::assertSentCount(1);
        }

        $this->get(route('admin.edutrustpay.index'))->assertOk()
            ->assertSee('Another page answered in place of the EdutrustPay console.');
        $waiting = EdutrustPayOutbox::count();
        $this->post(route('admin.edutrustpay.send-now'))->assertSessionHas('error', fn ($said) => str_starts_with($said, 'Not everything was received by the console: '.($waiting + 1).' item(s) are waiting here. Another page answered'));

        // Someone has signed in to the hotspot since.
        $this->answer();
        $this->travel(1)->hours();
        $this->artisan('edutrustpay:flush');
        $this->assertSame(['2026-07' => 1, '2026-08' => 1, '2026-09' => 1, '2026-10' => 1], $this->sent('daybook'));
        $this->assertSame(['2026-07' => 1, '2026-08' => 1, '2026-09' => 1, '2026-10' => 1], $this->sent('report'));
    }

    public function test_without_an_answer_from_the_console_everything_waits_however_long(): void
    {
        $this->playSeptember();
        $states = fn () => EdutrustPayOutbox::distinct()->pluck('status')->all();
        $outbox = app(OutboxService::class);
        $week = function () use ($outbox) {
            for ($half = 0; $half < 14; $half++) {
                $this->travel(12)->hours();
                $outbox->flush();
            }
        };

        $silent = fn () => throw new ConnectionException('Could not resolve host');
        $page = fn (string $body, int $status) => fn () => Http::response($body, $status);

        foreach (['no internet' => $silent, 'the sign-in page of a hotspot' => $page('<html>Welcome! Accept the terms.</html>', 200),
            'a server on the way' => $page('<html>502 Bad Gateway</html>', 502), 'a page that says no' => $page('<html>Not allowed on this network</html>', 403)] as $what => $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake($answer);
            $this->night('2026-10-20');
            $week();
            $this->assertSame(['pending'], $states(), $what);
            $this->assertCount(0, $outbox->problems(), $what);

            if ($what === 'no internet') {
                $this->get(route('admin.edutrustpay.index'))->assertOk()->assertSee('No answer from the console (no internet, or the console address is wrong). It stays here');
            }
        }

        // The console itself fails once on each: the weeks before are not held against them.
        $this->answer(['message' => 'Server Error'], 500);
        $this->travel(1)->hours();
        $outbox->flush();
        $this->assertSame([['pending'], 1], [$states(), (int) EdutrustPayOutbox::max('attempts')]);

        // It fails on them every time: that is shown.
        $week();
        $this->assertSame(['failed'], $states());

        // With the internet back, the next hourly delivery is enough.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake($silent);
        $outbox->retryProblems();
        $week();
        $this->answer();
        $this->travel(1)->hours();
        $outbox->flush();
        $this->assertSame(['delivered'], $states());
    }

    public function test_what_is_given_up_because_its_branch_has_no_key_says_so(): void
    {
        $this->playSeptember();
        $other = Branch::create(['code' => 'OTHER', 'name' => 'OTHER CAMPUS', 'is_active' => true]);
        $setting = EdutrustPaySetting::create(['branch_id' => $other->id, 'enabled' => true, 'endpoint' => 'https://console.example.test', 'institution_ref' => '22222222-2222-4222-8222-222222222222',
            'key_id' => 'etp_other', 'secret_ciphertext' => 'another-secret-of-sufficient-length']);
        $page = fn () => $this->get(route('admin.edutrustpay.index'))->assertOk();
        $why = 'Not sent: this branch’s connection was not complete. Fill it in below, tick “Send reports for this branch” and save. It then goes in the night, or at once with “Send reports now”.';

        // Something waits for the other campus, without an answer or after a failure of the console, and its key is taken out.
        foreach ([fn () => throw new ConnectionException('Could not resolve host'), fn () => Http::response(['message' => 'Server Error'], 500)] as $day => $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake($answer);
            $setting->update(['key_id' => 'etp_other']);
            $this->night('2026-10-2'.$day);
            $setting->update(['key_id' => null]);
            $this->answer();
            $this->travel(1)->days();
            $this->artisan('edutrustpay:flush')->assertSuccessful();
            $this->assertContains('failed', EdutrustPayOutbox::where('branch_id', $other->id)->pluck('status')->all());

            $page()->assertSee($why, false)->assertDontSee('No answer from the console')->assertDontSee('No EdutrustPay credentials')->assertDontSee('HTTP 500');
        }

        app()->setLocale('fr');
        $this->assertStringStartsWith('Non envoyé : la connexion de ce site', EdutrustPayController::explain(EdutrustPayOutbox::where('status', 'failed')->firstOrFail()));
        app()->setLocale('en');

        // As it says: with the key back, the next night sends it.
        $setting->update(['key_id' => 'etp_other']);
        $this->night('2026-10-25');
        $this->assertSame(['delivered'], EdutrustPayOutbox::where('branch_id', $other->id)->distinct()->pluck('status')->all());

        // Given up for want of an answer, as versions before this one did.
        EdutrustPayOutbox::where('branch_id', $other->id)->update(['status' => 'failed', 'last_status_code' => null, 'last_response' => 'cURL error 6: Could not resolve host']);
        $page()->assertSee('No answer from the console after many tries (no internet, or the console address is wrong). It goes again in the night, or at once with “Send reports now”.', false)->assertDontSee('tried again on the next delivery');
    }

    public function test_what_a_school_switched_off_on_the_console_has_to_send_goes_when_it_is_switched_on(): void
    {
        $this->playSeptember();
        $other = Branch::create(['code' => 'OTHER', 'name' => 'OTHER CAMPUS', 'is_active' => true]);
        EdutrustPaySetting::create(['branch_id' => $other->id, 'enabled' => true, 'endpoint' => 'https://console.example.test', 'institution_ref' => '22222222-2222-4222-8222-222222222222',
            'key_id' => 'etp_other', 'secret_ciphertext' => 'another-secret-of-sufficient-length']);
        $off = fn ($request) => $request->header('X-Edutrust-Key-Id') !== ['etp_other'];
        $tries = fn () => Http::recorded($off)->count();

        // The newest console, then an older one, which uses the number of a wrong key.
        foreach ([403, 401] as $status) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(fn ($request) => $off($request)
                ? Http::response(['error' => 'institution_inactive', 'message' => 'This school is switched off on the console.'], $status)
                : Http::response(['status' => 'accepted'], 202));

            $this->night('2026-10-20');
            $this->assertSame(1, $tries(), 'the rest would be answered the same');
            for ($hour = 0; $hour < 15; $hour++) {
                $this->travel(60)->minutes();
                $this->artisan('edutrustpay:flush');
            }

            $mine = EdutrustPayOutbox::where('branch_id', $this->branch->id)->get();
            $this->assertSame(['pending'], $mine->pluck('status')->unique()->values()->all());
            $this->assertSame(0, (int) $mine->max('attempts'), 'however long it lasts, it is not given up');
        }

        $this->assertSame(['delivered'], EdutrustPayOutbox::where('branch_id', $other->id)->distinct()->pluck('status')->all(), 'the other campus goes on');
        $this->get(route('admin.edutrustpay.index'))->assertOk()
            ->assertSee('This school is switched off on the console. What this school has to send stays here and goes by itself once it is switched on')
            ->assertDontSee('The key id or secret is wrong');

        // Switched on: the next hourly delivery is enough.
        $this->answer();
        $this->travel(60)->minutes();
        $this->artisan('edutrustpay:flush');
        $this->assertSame(['delivered'], EdutrustPayOutbox::distinct()->pluck('status')->all());
        $this->assertSame(1, (int) EdutrustPayOutbox::max('sequence'));
    }

    public function test_a_month_prepared_again_while_it_is_being_sent_is_not_taken_for_received(): void
    {
        $this->playSeptember();
        $holds = [];
        $during = null;

        // A console that keeps what it is sent, and during one request the month is prepared again here.
        $console = function ($request) use (&$holds, &$during) {
            $sent = json_decode($request->body(), true);
            $kind = basename($request->url());

            if ($kind === 'heartbeat') {
                return Http::response(['status' => 'ok'], 200);
            }

            if ($during && $kind === 'reports' && $sent['period'] === '2026-09') {
                [$now, $during] = [$during, null];

                if ($answer = $now()) {
                    return $answer;
                }
            }

            $held = &$holds[$kind.' '.$sent['period']];

            if ($held !== null && $held['sequence'] >= $sent['sequence']) {
                return $held['document'] == array_diff_key($sent, ['generated_at' => 1])
                    ? Http::response(['status' => 'duplicate'], 200)
                    : Http::response(['error' => 'sequence_conflict', 'current_sequence' => $held['sequence']], 409);
            }

            $held = ['sequence' => $sent['sequence'], 'document' => array_diff_key($sent, ['generated_at' => 1])];

            return Http::response(['status' => 'accepted'], 202);
        };
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake($console);

        // The console's version of September, and the spending in it.
        $held = function () use (&$holds) {
            return [$holds['reports 2026-09']['sequence'], $holds['reports 2026-09']['document']['financial']['expenditure_by_group']['60']];
        };
        $rows = fn () => EdutrustPayOutbox::where('kind', 'report')->where('period', '2026-09')->orderBy('sequence')->get();
        $again = function () {
            $this->expense('Chalk', 1000, '2026-09-20');
            $this->artisan('edutrustpay:report --months=3 --to-date');
        };

        $during = $again;
        $this->night('2026-10-20');
        $this->assertSame([1, '25000.00'], $held());
        $this->assertSame([[1, 'pending', 0]], $rows()->map(fn ($r) => [$r->sequence, $r->status, $r->attempts])->all(), 'what it holds now has not been received');
        $this->assertSame(['2026-07' => 1, '2026-08' => 1, '2026-10' => 1], $this->sent('report'), 'the rest is not held up');

        $this->travel(1)->hours();
        $this->artisan('edutrustpay:flush');
        $this->assertSame([2, '26000.00'], $held());
        $this->assertSame([[1, 'failed'], [2, 'delivered']], $rows()->map(fn ($r) => [$r->sequence, $r->status])->all());
        $this->assertCount(0, app(\App\Services\EdutrustPay\OutboxService::class)->problems(), 'nothing for anyone to do');

        // The same with an answer that is a no, or none at all: it was about the old figures.
        foreach ([fn () => Http::response(['error' => 'invalid_report', 'errors' => []], 422), fn () => Http::response('Bad gateway', 502)] as $i => $answer) {
            $this->expense('Chalk', 1000, '2026-09-21');
            $during = function () use ($again, $answer) {
                $again();

                return $answer();
            };
            // Checked in at half past five, or the delivery would do it, and deliver once more.
            $this->on('2026-10-2'.($i + 1));
            RunLog::checkedIn($this->branch->id);
            $this->night('2026-10-2'.($i + 1));
            $this->assertSame(['pending', 0, null], [$rows()->last()->status, $rows()->last()->attempts, $rows()->last()->next_attempt_at]);
            $this->travel(1)->hours();
            $this->artisan('edutrustpay:flush');
            $this->assertSame([$i + 3, (28 + 2 * $i).'000.00'], $held());
            $this->assertSame('delivered', $rows()->last()->status);
        }

        // Prepared again with the same figures: the console has them, and no new version is made of it.
        $this->expense('Chalk', 1000, '2026-09-22');
        $during = function () {
            $this->travel(1)->minutes();
            $this->artisan('edutrustpay:report --months=3 --to-date');
        };
        $this->night('2026-10-23');
        $this->travel(1)->hours();
        $this->artisan('edutrustpay:flush');
        $this->assertSame([5, 5, 'delivered'], [$held()[0], $rows()->last()->sequence, $rows()->last()->status]);
    }

    public function test_a_check_in_counts_as_received_only_in_the_consoles_words(): void
    {
        $this->answer(['status' => 'accepted'], 202);
        $this->artisan('edutrustpay:heartbeat --send');
        $this->assertSame('pending', EdutrustPayOutbox::where('kind', 'heartbeat')->sole()->status);

        $this->answer();
        $this->artisan('edutrustpay:heartbeat --send');
        $this->assertSame('delivered', EdutrustPayOutbox::where('kind', 'heartbeat')->sole()->status);
    }

    public function test_what_was_too_much_for_one_minute_waits_for_the_next_delivery(): void
    {
        $this->playSeptember();
        $this->answer(['message' => 'Too Many Attempts.'], 429);
        $this->night('2026-10-20');

        Http::assertSentCount(1);
        $this->assertSame(0, EdutrustPayOutbox::where('status', '!=', 'pending')->count());
        $this->get(route('admin.edutrustpay.index'))->assertSee('Too much was sent to the console in one minute.');

        $this->answer();
        $this->travel(1)->hours();
        $this->artisan('edutrustpay:flush');
        $this->assertSame(['2026-07' => 1, '2026-08' => 1, '2026-09' => 1, '2026-10' => 1], $this->sent('report'));
    }

    public function test_a_month_refused_and_since_replaced_is_no_longer_counted_as_failing(): void
    {
        foreach ([[1, 'failed'], [2, 'delivered']] as [$sequence, $status]) {
            EdutrustPayOutbox::create(['branch_id' => $this->branch->id, 'kind' => 'report', 'period' => '2026-08', 'sequence' => $sequence,
                'payload' => '{}', 'payload_hash' => 'x', 'status' => $status, 'delivered_at' => $status === 'delivered' ? now() : null]);
        }
        $said = function () {
            $this->artisan('edutrustpay:heartbeat')->assertSuccessful();

            return json_decode(EdutrustPayOutbox::where('kind', 'heartbeat')->sole()->payload, true);
        };

        $this->assertSame(['Alive.', 0], [$said()['note'], $said()['failed_reports']]);

        EdutrustPayOutbox::create(['branch_id' => $this->branch->id, 'kind' => 'report', 'period' => '2026-08', 'sequence' => 3, 'payload' => '{}', 'payload_hash' => 'x', 'status' => 'failed']);
        $this->assertSame(['Alive, but reports are failing to deliver from this end.', 1], [$said()['note'], $said()['failed_reports']]);
    }

    public function test_the_doctor_checks_everything_and_sends_no_report(): void
    {
        $this->playSeptember();
        $this->on('2026-10-20');
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*/api/v1/contract' => Http::response(['contract_version' => \EdutrustPay\Contract\ContractVersion::CURRENT]), '*/api/v1/heartbeat' => Http::response(['status' => 'ok', 'institution' => ['name' => 'Test School', 'ref' => '11111111-1111-4111-8111-111111111111']])]);

        \Illuminate\Support\Facades\Artisan::call('edutrustpay:doctor', ['period' => '2026-09']);
        $said = \Illuminate\Support\Facades\Artisan::output();

        foreach (['published examples sign the same here', 'Scheduler', 'Connected as Test School.', '2026-09 builds and follows', '+ Income, spending and cash, from the books',
            'Staff pay, and tax and social insurance still to pay over: not sent. No salary', '3 line(s), 1060000.00 in and 25000.00 out', 'no school budget covers 2026-09', '0 waiting, 0 refused'] as $words) {
            $this->assertStringContainsString($words, $said);
        }

        $this->assertSame(0, EdutrustPayOutbox::count(), 'nothing is queued');
        Http::assertSentCount(2);  // is the console there, and is the key good
        $this->artisan('edutrustpay:doctor September')->assertFailed();
    }

    public function test_the_doctor_says_that_an_older_contract_is_still_in_use_after_an_update(): void
    {
        // The package that came with the update, one version ahead of the one composer installed.
        $here = base_path();
        $files = app('files');
        $files->copyDirectory("$here/packages/reporting-contract/src", $updated = storage_path('framework/testing/updated').'/packages/reporting-contract/src');
        $files->copyDirectory("$here/packages/reporting-contract/fixtures", dirname($updated).'/fixtures');
        $current = \EdutrustPay\Contract\ContractVersion::CURRENT;
        file_put_contents("$updated/ContractVersion.php", str_replace("CURRENT = '$current'", "CURRENT = '99.9'", file_get_contents("$updated/ContractVersion.php")));

        $doctor = function () {
            \Illuminate\Support\Facades\Artisan::call('edutrustpay:doctor --offline');

            return \Illuminate\Support\Facades\Artisan::output();
        };

        try {
            $this->assertStringNotContainsString('vendor/edutrustpay', $doctor());
            app()->setBasePath(dirname($updated, 3));
            $this->assertStringContainsString("this update came with contract 99.9, and $current is still in use. Delete the folder vendor/edutrustpay and run composer install again.", $doctor());
        } finally {
            app()->setBasePath($here);
            $files->deleteDirectory(dirname($updated, 3));
        }
    }

    /** Without the marks this computer has left itself; they are put back afterwards. */
    private function withNoMarks(callable $check): void
    {
        $files = [SchedulerPulse::path(), SchedulerPulse::tasksPath()];
        $before = array_map(fn ($f) => is_file($f) ? file_get_contents($f) : null, $files);
        array_map(fn ($f) => @unlink($f), $files);

        try {
            $check();
        } finally {
            foreach ($files as $i => $file) {
                $before[$i] === null ? @unlink($file) : file_put_contents($file, $before[$i]);
            }
        }
    }

    /** What the page and the doctor say of it. */
    private function assertSending(string $state, string $by, string $onThePage, string $fromTheDoctor): void
    {
        $sending = SchedulerPulse::reporting();
        $this->assertSame([$state, $by], [$sending['state'], $sending['by']]);

        $page = $this->get(route('admin.edutrustpay.index'))->assertOk()->assertSee($onThePage);
        $state === 'running' ? $page->assertDontSee('How to start the scheduler') : $page->assertSee('How to start the scheduler');

        \Illuminate\Support\Facades\Artisan::call('edutrustpay:doctor --offline');
        $said = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString($fromTheDoctor, $said);
        $state === 'running' ? $this->assertStringContainsString('All checks passed.', $said) : $this->assertStringNotContainsString('All checks passed.', $said);
    }

    public function test_reports_started_by_tasks_of_their_own_count_as_automatic_sending(): void
    {
        $this->on('2026-10-20');
        $starts = fn (string $command, bool $fromAWebPage = false) => SchedulerPulse::commandStarting($command, $fromAWebPage);

        $this->withNoMarks(function () use ($starts) {
            $this->assertSending('never', 'scheduler', 'Not set up on this computer', 'has never run on this computer');

            // Pressing "Send reports now" is not automatic, however regularly it is done.
            $starts('edutrustpay:flush', true);
            $this->travel(60)->minutes();
            $starts('edutrustpay:flush', true);
            $this->assertSame('never', SchedulerPulse::reporting()['state']);

            // Nor are the jobs that a technician starts by hand, as the README says.
            foreach (['report', 'daybook', 'budget-sheet', 'heartbeat', 'flush'] as $job) {
                $starts("edutrustpay:$job");
                $this->travel(1)->minutes();
            }
            $this->assertSending('once', 'tasks', 'Not known yet', 'started 1 minute ago, perhaps by hand');
            $this->travel(20)->minutes();
            $starts('edutrustpay:flush');
            $this->assertSame('once', SchedulerPulse::reporting()['state'], 'twice, and not an hour apart');

            // The hourly delivery comes again an hour later: something starts it.
            $this->travel(60)->minutes();
            $starts('edutrustpay:flush');
            $this->assertSending('running', 'tasks', 'each reporting job from its own task on this computer', 'each reporting job is started by its own task');
            $this->assertSame('never', SchedulerPulse::state(), 'backups still wait for the scheduler');

            $this->travel(3)->hours();
            $this->assertSending('stopped', 'tasks', 'Stopped', '(3 hours ago). Reports wait');

            // The computer was off for the night. There is no hour to wait for each morning.
            $this->travel(12)->hours();
            $starts('edutrustpay:flush');
            $this->assertSame('running', SchedulerPulse::reporting()['state']);

            // The task was removed; weeks later somebody sends by hand.
            $this->travel(20)->days();
            $starts('edutrustpay:flush');
            $this->assertSame('once', SchedulerPulse::reporting()['state']);
        });
    }

    public function test_the_scheduler_counts_as_running_once_it_has_come_twice(): void
    {
        $this->on('2026-10-20');
        $starts = fn (string $command) => SchedulerPulse::commandStarting($command, fromAWebPage: false);

        $this->withNoMarks(function () use ($starts) {
            $starts('schedule:run');
            $starts('edutrustpay:flush');
            $this->assertSending('once', 'scheduler', 'Not known yet', 'perhaps by hand');
            $this->assertSame('running', SchedulerPulse::state(), 'the jobs of the day are looked at as before');

            $this->travel(1)->minutes();
            $starts('schedule:run');
            // The scheduler starts the same commands: they are its own, and stop with it.
            $starts('edutrustpay:flush');
            $this->assertSending('running', 'scheduler', 'Running', 'running, last seen');

            $this->travel(1)->hours();
            $this->assertSending('stopped', 'scheduler', 'Stopped', '(1 hour ago). Reports wait');

            // It stopped, and sending by hand does not make it run.
            $starts('edutrustpay:flush');
            $this->assertSending('stopped', 'scheduler', 'Stopped', '(1 hour ago). Reports wait');

            // Switched on in the morning.
            $this->travel(14)->hours();
            $starts('schedule:run');
            $this->assertSame('running', SchedulerPulse::reporting()['state']);
        });

        // As the version before this one left it: a time, and nothing else.
        $this->withNoMarks(function () use ($starts) {
            file_put_contents(SchedulerPulse::path(), (string) now()->subMinute()->timestamp);
            $this->assertSame('running', SchedulerPulse::state());
            $starts('schedule:run');
            $this->assertSame('running', SchedulerPulse::reporting()['state']);
        });
    }
}
