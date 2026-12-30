<?php

namespace Tests\Feature;

use App\Mail\FeeReminder;
use App\Models\ChartOfAccount;
use App\Models\Designation;
use App\Models\Form;
use App\Models\Guardian;
use App\Models\SchoolSetting;
use App\Models\Setting;
use App\Models\Subject;
use App\Services\BudgetLineTemplate;
use App\Services\OutOfScopeService;
use App\Services\SchoolStandard;
use App\Support\HouseWords;
use App\Support\LevelContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a school is given, called and printed, by the levels it runs. The
 * whole year in each kind of school is SchoolModesTest.
 */
class LevelOfPageTest extends TestCase
{
    use RefreshDatabase;

    private function school(string $mode, ?string $page = null): void
    {
        SchoolSetting::query()->delete();
        SchoolSetting::create(['school_name' => 'Trial School', 'school_code' => 'TS', 'school_level_mode' => $mode]);
        LevelContext::followRecord($page);
        HouseWords::tune();
    }

    protected function tearDown(): void
    {
        LevelContext::followRecord(null);
        HouseWords::tune();
        parent::tearDown();
    }

    public function test_in_a_school_that_runs_both_the_words_follow_the_page(): void
    {
        foreach (['en' => [['Pupil', 'The Head Teacher', 'Deputy Head Teacher'], ['Student', 'The Principal', 'Vice Principal']],
            'fr' => [['Élève', 'Le Directeur', 'Le Directeur adjoint'], ['Élève', 'Le Principal', 'Le Censeur des études']]] as $locale => [$primary, $secondary]) {
            app()->setLocale($locale);
            foreach ([1, 2] as $again) {
                $this->school('both', 'nursery_primary');
                $this->assertSame($primary, [__('Student'), __('The Principal'), __('Vice Principal')]);
                $this->school('both', 'secondary');
                $this->assertSame($secondary, [__('Student'), __('The Principal'), __('Vice Principal')]);
            }
        }
        app()->setLocale('en');
        $this->school('secondary', 'nursery_primary'); // a page cannot be of a level the school does not run
        $this->assertSame('Ask the principal', __('Ask the head teacher'));
        $this->school('nursery_primary');
        $this->assertSame('Ask the head teacher or deputy', __('Ask the principal or deputy'));
    }

    /** A parent with a child in each school reads "student"; with pupils only, "pupil". */
    public function test_a_reminder_speaks_of_the_children_it_is_about(): void
    {
        $guardian = new Guardian(['guardian_name' => 'Mami', 'guardian_email' => 'mami@trial.test']);
        $lines = collect([(object) ['student' => 'Bih', 'category' => 'Tuition Fee', 'due_date' => null, 'balance' => 5000]]);
        $this->school('both', 'nursery_primary');
        $this->assertStringContainsString('Pupil', FeeReminder::for($guardian, $lines)->render());
        $this->school('both', 'secondary');
        $this->assertStringContainsString('Student', FeeReminder::for($guardian, $lines)->render());
    }

    public function test_a_paper_about_a_primary_pupil_carries_its_own_ministry(): void
    {
        foreach (['state_block' => '1', 'ministry_en' => 'Ministry of Secondary Education', 'primary_ministry_en' => 'Ministry of Basic Education', 'delegation_en' => 'Mezam'] as $key => $value) {
            Setting::put('letterhead.'.$key, $value, 'letterhead', $key === 'state_block' ? 'bool' : 'string');
        }
        $this->school('both', 'nursery_primary');
        $paper = view('admin.documents._letterhead')->render();
        $this->assertStringContainsString('Ministry of Basic Education', $paper);
        $this->assertStringNotContainsString('Secondary', $paper);
        $this->assertStringContainsString('Mezam', $paper); // left empty for the primary school
        $this->school('both');
        $this->assertStringContainsString('Ministry of Secondary Education', view('admin.documents._letterhead')->render());
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: list<string>}> what the school has, and has not */
    public static function schools(): array
    {
        $primary = ['Science and Technology', 'Social Studies', 'Head Teacher', 'Deputy Head Teacher', 'Tuition Fees — Primary'];
        $secondary = ['Further Mathematics', 'Logic', 'Principal', 'Vice Principal', 'Tuition Fees — High School'];

        return [
            'nursery and primary' => ['nursery_primary', [...$primary, 'English Language', "Pupils' welfare", 'Pupil Fees Receivable'], $secondary],
            'secondary' => ['secondary', [...$secondary, 'English Language', "Students' welfare", 'Student Fees Receivable'], $primary],
            'both' => ['both', [...$primary, ...$secondary, 'English Language'], []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('schools')]
    public function test_a_new_school_is_given_what_its_levels_use(string $mode, array $has, array $hasNot): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->school($mode);
        app(SchoolStandard::class)->add();
        app(BudgetLineTemplate::class)->load();

        $subjects = Subject::where(fn ($q) => $q->whereNull('school_level')->orWhereIn('school_level', LevelContext::options()))->pluck('name');
        $given = $subjects->concat(Designation::pluck('title'))->concat(\App\Models\BudgetLine::pluck('name'))->concat(ChartOfAccount::get()->pluck('account_name'))->all();
        $this->assertSame([], array_values(array_diff($has, $given)));
        $this->assertSame([], array_values(array_intersect($hasNot, $given)));

        // Classes it was given and never used are nothing to warn about; used ones are.
        $scope = app()->make(OutOfScopeService::class);
        $this->assertFalse($scope->hasAny());
        if ($mode !== 'both') {
            $other = Form::where('school_level', $mode === 'secondary' ? 'nursery_primary' : 'secondary')->firstOrFail();
            $other->classSections()->create(['name' => $other->name.' A', 'section' => 'A', 'is_active' => true]);
            $scope->forget();
            $this->assertSame(1, $scope->summary()['classes']);
        }
    }
}
