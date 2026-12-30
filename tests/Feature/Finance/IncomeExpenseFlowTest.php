<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\BudgetLine;
use App\Models\DefaultAccountMapping;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\Accounting\BudgetLineChoices;
use App\Services\BudgetActualsService;
use App\Services\BudgetLineTemplate;
use App\Services\SchoolStandard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Income and expenses are recorded as on paxhitestbed: the heading, then a
 * category that reaches a line of the Income & Expenditure sheet, a check for
 * the same money entered twice and a date in the wrong year, and a list that
 * opens on the fiscal year being kept.
 */
class IncomeExpenseFlowTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-05 09:00:00');
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'secondary', 'pass_mark' => 10, 'max_mark' => 20]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function kind(string $type, string $title, ?string $code = null): IncomeCategory|ExpenseCategory
    {
        $model = $type === 'income' ? IncomeCategory::class : ExpenseCategory::class;
        $category = $model::create(['branch_id' => $this->branch->id, 'title' => $title, 'slug' => Str::slug($title), 'status' => true]);
        if ($code) {
            DefaultAccountMapping::create(['branch_id' => $this->branch->id, 'mapping_type' => $type, 'category_id' => $category->id, 'budget_line_id' => $this->line($code)->id, 'status' => 'active']);
        }

        return $category;
    }

    private function line(string $code): BudgetLine
    {
        return BudgetLine::where('code', $code)->sole();
    }

    private function entry(array $more): array
    {
        return $more + ['title' => 'Entry', 'amount' => 5000, 'date' => '2026-10-05', 'payment_method' => 'Cash'];
    }

    public function test_the_form_asks_for_the_heading_and_offers_only_what_reaches_a_line(): void
    {
        app(BudgetLineTemplate::class)->load();
        $diesel = $this->kind('expense', 'Diesel', '461');
        $guard = $this->kind('expense', 'Night guard', '591');
        $desks = $this->kind('expense', 'New desks', '542');
        $this->kind('expense', 'Chapel roof');

        $choices = $this->get(route('admin.account.expense.create'))->assertOk()
            ->assertSeeInOrder(['What it is', 'Budget Heading', 'Category', 'Title', 'How it was paid', 'Payment Account', 'Evidence'])
            ->assertSee('Diesel — 461 — Fuel')->assertSee('460 — TRANSPORT')
            ->assertSee('1 active category is not filed under any budget line and cannot be chosen here:')->assertSee('Chapel roof')
            ->assertSee(route('admin.budget-line.index'), false)
            ->assertDontSee('name="budget_line_id"', false)->assertDontSee('name="budget_id"', false)
            ->viewData('choices');
        $this->assertSame([$guard->id, $diesel->id, $desks->id], $choices['categories']->pluck('id')->all());
        // An expense filed among the capital lines is offered under that heading; a line under none comes last.
        $this->assertSame(['460 — TRANSPORT', '540 — CAPITAL EXPENSES / PURCHASES', 'Not filed under a heading'], $choices['headings']->pluck('label')->all());

        $this->get(route('admin.account.income.create'))->assertOk()->assertSee('How it was received')->assertSee('no kinds of income yet');
    }

    public function test_a_category_on_no_line_is_refused_whatever_the_form_offered(): void
    {
        app(BudgetLineTemplate::class)->load();
        foreach (['income' => [Income::class, '624'], 'expense' => [Expense::class, '461']] as $type => [$model, $code]) {
            $filed = $this->kind($type, 'Filed '.$type, $code);
            $loose = $this->kind($type, 'Loose '.$type);
            $heading = $this->kind($type, 'On a heading '.$type, $type === 'income' ? '620' : '460');

            foreach ([$loose, $heading] as $category) {
                $why = app(BudgetLineChoices::class)->unlinked($type)->firstWhere('id', $category->id)['reason'];
                $this->post(route("admin.account.$type.store"), $this->entry(['category_id' => $category->id]))->assertSessionHasErrors(['category_id' => 'That category is not filed under a budget line, so money recorded against it would appear on no line of the Income & Expenditure sheet. '.$why.' File it under a line first.']);
            }
            $this->assertSame(0, $model::count());

            $this->post(route("admin.account.$type.store"), $this->entry(['category_id' => $filed->id]))->assertSessionHasNoErrors()->assertRedirect(route("admin.account.$type.index"));
            $this->assertSame(1, $model::count());

            // Its line taken off the sheet: refused, and the reason says so.
            $this->line($code)->update(['status' => false]);
            $this->post(route("admin.account.$type.store"), $this->entry(['category_id' => $filed->id]))->assertSessionHasErrors('category_id');
            $this->line($code)->update(['status' => true]);
        }
        $lines = app(BudgetActualsService::class)->forPeriod()['lines'];
        $this->assertEquals([5000, 5000], [$lines[$this->line('461')->id], $lines[$this->line('624')->id]]);
    }

    public function test_an_older_record_on_no_line_can_still_be_corrected(): void
    {
        app(BudgetLineTemplate::class)->load();
        $loose = $this->kind('expense', 'Loose');
        $other = $this->kind('expense', 'Other loose');
        $filed = $this->kind('expense', 'Diesel', '461');
        $expense = Expense::create(['branch_id' => $this->branch->id, 'category_id' => $loose->id, 'budget_line_id' => $this->line('463')->id, 'title' => 'Old', 'amount' => 700, 'date' => '2026-02-01', 'payment_method' => 'Cash', 'status' => true, 'created_by' => auth()->id()]);

        $this->get(route('admin.account.expense.edit', $expense))->assertOk()->assertSee('Correct this entry')->assertSee('Ada Admin')
            ->assertSee('— Not filed under a budget line —')->assertSee('This entry was put on 463 — School bus by hand')->assertSee('No receipt attached.')->assertSee('name="budget_id"', false);

        $same = $this->entry(['title' => 'Old, corrected', 'amount' => 700, 'date' => '2026-02-01']);
        $this->put(route('admin.account.expense.update', $expense), $same + ['category_id' => $loose->id])->assertSessionHasNoErrors();
        $this->assertSame(['Old, corrected', $this->line('463')->id], [$expense->fresh()->title, $expense->fresh()->budget_line_id]);

        $this->put(route('admin.account.expense.update', $expense), $same + ['category_id' => $other->id])->assertSessionHasErrors('category_id');
        $this->put(route('admin.account.expense.update', $expense), $same + ['category_id' => $filed->id])->assertSessionHasNoErrors();
        $this->assertSame([$filed->id, null], [$expense->fresh()->category_id, $expense->fresh()->budget_line_id], 'the new category decides the line');
    }

    public function test_a_school_without_a_sheet_is_not_stopped(): void
    {
        $chalk = $this->kind('expense', 'Chalk');
        $this->get(route('admin.account.expense.create'))->assertOk()->assertDontSee('data-budget-heading=', false)->assertSee('has no Income & Expenditure sheet yet')->assertSee('Chalk');
        $this->post(route('admin.account.expense.store'), $this->entry(['category_id' => $chalk->id]))->assertSessionHasNoErrors();

        // Lines on one side of the sheet ask nothing of the other.
        BudgetLine::create(['branch_id' => $this->branch->id, 'code' => '600', 'name' => 'Fees', 'section' => 'income', 'status' => true]);
        $this->post(route('admin.account.expense.store'), $this->entry(['category_id' => $chalk->id, 'title' => 'More chalk']))->assertSessionHasNoErrors();
        $this->post(route('admin.account.income.store'), $this->entry(['category_id' => $this->kind('income', 'Hall')->id]))->assertSessionHasErrors('category_id');
    }

    public function test_a_new_school_can_record_from_its_first_day(): void
    {
        app(SchoolStandard::class)->add();
        $own = $this->kind('expense', 'Chapel roof');

        foreach (['income' => SchoolStandard::INCOME, 'expense' => SchoolStandard::EXPENSE] as $type => $usual) {
            $offered = app(BudgetLineChoices::class)->categories($type);
            $this->assertEqualsCanonicalizing(array_keys($usual), $offered->pluck('title')->all(), $type);
        }
        $this->assertSame(['Chapel roof'], app(BudgetLineChoices::class)->unlinked('expense')->pluck('title')->all());

        // One a school unfiled is offered again, and what it set itself is left alone.
        $rent = DefaultAccountMapping::where('mapping_type', 'expense')->where('category_id', ExpenseCategory::where('title', 'Rent')->value('id'))->sole();
        $rent->update(['budget_line_id' => null]);
        $fuel = DefaultAccountMapping::where('mapping_type', 'expense')->where('category_id', ExpenseCategory::where('title', 'Transport and fuel')->value('id'))->sole();
        $fuel->update(['budget_line_id' => $this->line('463')->id]);
        $this->assertStringContainsString('Rent', app(SchoolStandard::class)->missing()['sheet']['adds']);
        $this->post(route('admin.budget-line.template'))->assertSessionHas('success', fn ($m) => str_contains($m, '1 usual category filed under its line.'));
        $this->assertSame([$this->line('592')->id, $this->line('463')->id], [$rent->fresh()->budget_line_id, $fuel->fresh()->budget_line_id]);
        $this->assertNotNull($rent->fresh()->debit_account_id, 'its accounts are kept');
        $this->assertFalse(DefaultAccountMapping::where('mapping_type', 'expense')->where('category_id', $own->id)->exists());
    }

    public function test_the_same_money_and_a_wrong_year_are_pointed_out_before_it_is_saved(): void
    {
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => '2025', 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'is_active' => false]);
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $fuel = $this->kind('expense', 'Fuel');
        $repairs = $this->kind('expense', 'Repairs');
        $first = Expense::create(['branch_id' => $this->branch->id, 'category_id' => $fuel->id, 'title' => 'Transportation of desks', 'amount' => 45000, 'date' => '2026-09-01', 'status' => true]);
        $ask = fn (array $of) => $this->getJson(route('admin.account.entry-check', $of + ['kind' => 'expense', 'date' => '2026-10-05', 'amount' => 45000, 'title' => 'Water', 'category' => $repairs->id]))->assertOk()->json();

        $this->assertSame(['date' => null, 'similar' => []], $ask([]), 'the same amount for something else is not questioned');
        $seen = [['date' => '01/09/2026', 'title' => 'Transportation of desks', 'amount' => format_amount(45000)]];
        $this->assertSame($seen, $ask(['title' => 'Transport desks again'])['similar']);
        $this->assertSame($seen, $ask(['category' => $fuel->id])['similar']);
        $this->assertSame($seen, $ask(['date' => '2026-09-01'])['similar']);
        $this->assertSame([], $ask(['category' => $fuel->id, 'amount' => 45001])['similar']);
        $this->assertSame([], $ask(['category' => $fuel->id, 'ignore' => $first->id])['similar'], 'an entry is not its own look-alike');
        $this->assertSame([], $ask(['kind' => 'income', 'category' => $fuel->id])['similar']);

        $this->assertStringContainsString('the books start on 01/01/2025', $ask(['date' => '2005-10-05'])['date']);
        $this->assertStringContainsString('in the fiscal year 2025, not the current one (2026)', $ask(['date' => '2025-10-05'])['date']);
        $this->assertStringContainsString('No fiscal year', $ask(['date' => '2027-10-05'])['date']);

        // Only for whoever records that side: here an accountant whose role allows income only.
        $bursar = User::create(['first_name' => 'Pat', 'last_name' => 'Clerk', 'email' => 'pat@example.test', 'password' => 'password', 'role' => 'accountant', 'is_active' => true]);
        $bursar->branches()->attach($this->branch->id, ['is_default' => true]);
        $role = Role::create(['name' => 'accountant', 'display_name' => 'Accountant']);
        $role->permissions()->sync(\App\Models\Permission::firstOrCreate(['name' => 'income.create'], ['display_name' => 'x', 'group_name' => 'income'])->id);
        $bursar->roles()->sync([$role->id]);
        $this->actingAs($bursar->fresh())->getJson(route('admin.account.entry-check', ['kind' => 'income']))->assertOk();
        $this->getJson(route('admin.account.entry-check', ['kind' => 'expense']))->assertForbidden();
        $this->get(route('admin.account.expense.report'))->assertForbidden();
    }

    public function test_the_list_opens_on_the_fiscal_year_and_says_how_the_money_moved(): void
    {
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'Books 2025', 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'is_active' => false]);
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'Books 2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        [$hall, $canteen, $gifts] = [$this->kind('income', 'Hall'), $this->kind('income', 'Canteen'), $this->kind('income', 'Gifts')];
        foreach ([[$hall, 'A', 1000, '2026-10-02', 'Cash'], [$canteen, 'B', 3000, '2026-03-01', 'Bank'], [$gifts, 'C', 500, '2026-04-01', null], [$hall, 'Last year', 9000, '2025-11-01', 'Cash'], [$hall, 'Long ago', 100, '2020-01-01', 'Cash']] as [$cat, $title, $amount, $date, $method]) {
            Income::create(['branch_id' => $this->branch->id, 'category_id' => $cat->id, 'title' => $title, 'amount' => $amount, 'date' => $date, 'payment_method' => $method, 'status' => true]);
        }
        $list = fn (array $q = []) => $this->get(route('admin.account.income.index', $q))->assertOk();
        $titles = fn ($page) => $page->viewData('incomes')->pluck('title')->all();

        $page = $list();
        $this->assertSame(['A', 'C', 'B'], $titles($page), 'the newest date first');
        $page->assertSee('Books 2026')->assertSee('This month')->assertSee('Books 2025')->assertSee('All time')->assertSee('3 records');
        $this->assertSame([['Bank', 3000.0], ['Cash', 1000.0], ['Not recorded', 500.0]], array_map(fn ($m) => [$m['label'], $m['total']], $page->viewData('summary')['methods']));

        $this->assertSame(['A'], $titles($list(['from_date' => '2026-10-01', 'to_date' => '2026-10-31'])));
        $this->assertSame(['A', 'C', 'B', 'Last year', 'Long ago'], $titles($list(['all' => 1])));
        $this->assertSame(['C', 'B'], $titles($list(['category_id' => [$canteen->id, $gifts->id]])));
        $this->assertSame(['A'], $titles($list(['category_id' => $hall->id])), 'an older link with one category');
        $this->assertSame(['A', 'C', 'B'], $titles($list(['from_date' => 'rubbish'])));
        // The band covers every page, not the one on screen.
        $this->assertEquals([4500, 3], [$list(['per_page' => 10])->viewData('total'), $list(['page' => 2])->viewData('summary')['count']]);
    }

    public function test_the_report_covers_what_the_screen_showed(): void
    {
        $this->kind('income', 'Hall');
        foreach (['2026-01-10', '2026-04-02'] as $date) {
            Income::create(['branch_id' => $this->branch->id, 'category_id' => IncomeCategory::sole()->id, 'title' => 'Hire '.$date, 'amount' => 2000, 'date' => $date, 'payment_method' => 'Cash', 'status' => true]);
        }
        foreach ([[], ['title' => 'nothing like it']] as $filter) {
            $response = $this->get(route('admin.account.income.report', $filter))->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'exported', 'model_type' => 'list:incomes']);

        $seen = null;
        view()->composer('admin.account.partials.report-pdf', function ($view) use (&$seen) {
            $seen = $view->getData();
        });
        $this->get(route('admin.account.income.report', ['title' => 'Hire']))->assertOk();
        $this->assertTrue($seen['filtered']);
        $this->assertSame([4000.0, 2000.0], [$seen['total'], $seen['average']]);
        // January to April, the two months with nothing in them included.
        $this->assertSame([1, 0, 0, 1], array_column($seen['byMonth'], 'count'));
        $this->assertSame([['label' => 'Hall', 'count' => 2, 'total' => 4000.0, 'share' => 100.0]], $seen['byCategory']);
    }
}
