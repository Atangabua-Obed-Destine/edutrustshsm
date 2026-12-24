<?php

namespace Tests\Feature\Install;

use App\Models\Branch;
use App\Models\Department;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\IncomeCategory;
use App\Models\Role;
use App\Models\Sequence;
use App\Models\Term;
use App\Models\User;
use App\Services\SchoolStandard;
use App\Support\StockName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Round 4 review, section 5 (7): "Second Term", "Tuition Fee" and department
 * names stayed English on a French screen, and a good evening was "Bon soir".
 */
class StockNamesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-05 09:00:00');
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        \App\Models\SchoolSetting::create(['school_name' => 'Trial College', 'school_code' => 'TC', 'school_level_mode' => 'secondary']);
        app(SchoolStandard::class)->add();
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada@stock.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);
        $this->admin->roles()->sync(Role::where('name', 'admin')->pluck('id'));
        $this->admin->branches()->attach(Branch::value('id'), ['is_default' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function inFrench(): static
    {
        return $this->actingAs($this->admin)->withSession(['locale' => 'fr']);
    }

    public function test_what_edutrust_named_is_read_in_french_and_the_schools_own_names_as_typed(): void
    {
        FeeCategory::create(['name' => 'Computer Club', 'code' => 'CLB', 'is_active' => true]);

        $this->inFrench()->get(route('admin.terms.index'))->assertOk()->assertSee('Deuxième trimestre')->assertDontSee('Second Term');
        $this->inFrench()->get(route('admin.fee-categories.index'))->assertOk()
            ->assertSee('Frais de scolarité')->assertDontSee('Tuition Fee')->assertSee('Computer Club');
        $this->inFrench()->get(route('admin.sequences.index'))->assertOk()->assertSee('Séquence 3')->assertDontSee('Sequence 3');
        $this->inFrench()->get(route('admin.account.expense-category.index'))->assertOk()->assertSee('Eau et électricité');

        $this->actingAs($this->admin)->withSession(['locale' => 'en'])->get(route('admin.terms.index'))->assertSee('Second Term')->assertDontSee('trimestre');
    }

    public function test_saving_a_screen_in_french_does_not_turn_the_name_french_for_everybody(): void
    {
        $term = Term::where('term_number', 2)->sole();
        $this->inFrench()->put(route('admin.terms.update', $term), [
            'term_number' => 2, 'name' => 'Deuxième trimestre', 'start_date' => '2027-01-06', 'end_date' => '2027-03-31',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['Second Term', '2027-01-06'], [DB::table('terms')->where('id', $term->id)->value('name'), $term->fresh()->start_date->toDateString()]);

        // What the school changes it to is kept.
        $this->inFrench()->put(route('admin.terms.update', $term), [
            'term_number' => 2, 'name' => 'Trimestre de Pâques', 'start_date' => '2027-01-06', 'end_date' => '2027-03-31',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Trimestre de Pâques', DB::table('terms')->where('id', $term->id)->value('name'));
    }

    public function test_the_same_kind_is_not_added_twice_in_two_languages(): void
    {
        $this->assertTrue(IncomeCategory::where('title', 'Canteen')->exists());
        $this->inFrench()->post(route('admin.account.income-category.store'), ['title' => 'Cantine'])->assertSessionHasErrors('title');
        $this->inFrench()->post(route('admin.sequences.store'), ['name' => 'séquence 3', 'weight' => 50])->assertSessionHasErrors('name');
        $this->inFrench()->post(route('admin.account.income-category.store'), ['title' => ['x']])->assertSessionHasErrors('title');
        $this->assertSame([1, 6], [IncomeCategory::where('title', 'Canteen')->count(), Sequence::count()]);
    }

    public function test_every_name_edutrust_gives_has_one_french_name_of_its_own(): void
    {
        $french = require lang_path('fr/stock.php');
        $this->assertSame([], array_keys(array_filter(array_count_values(array_map('mb_strtolower', $french)), fn ($n) => $n > 1)));

        $given = Term::pluck('name')->merge(Sequence::pluck('name'))->merge(FeeCategory::pluck('name'))->merge(Department::pluck('name'))
            ->merge(\App\Models\Stream::pluck('name'))->merge(\App\Models\Batch::pluck('name'))->merge(\App\Models\GradeScale::pluck('description'))
            ->merge(IncomeCategory::pluck('title'))->merge(ExpenseCategory::pluck('title'))->merge(\App\Models\Designation::pluck('title'));
        foreach ($given as $name) {
            $known = $french[$name] ?? $french[preg_replace('/\d+$/', ':n', $name)] ?? null;
            $this->assertNotNull($known, "$name has no French name in lang/fr/stock.php");
        }
        app()->setLocale('fr');
        foreach ($given as $name) {
            $this->assertSame($name, StockName::keep(StockName::show($name)));
        }
    }

    public function test_the_greeting_is_french(): void
    {
        foreach (['morning' => 'Bonjour, Ada', 'afternoon' => 'Bonjour, Ada', 'evening' => 'Bonsoir, Ada'] as $part => $said) {
            $this->assertSame($said, __('Good :part, :name', ['part' => __($part, [], 'fr'), 'name' => 'Ada'], 'fr'));
        }
    }
}
