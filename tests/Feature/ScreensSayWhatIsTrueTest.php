<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Branch;
use App\Models\Form;
use App\Models\Role;
use App\Models\SchoolSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Round 4 review, section 5 (1, 11, 12, 13, 15): small things a user meets every day. */
class ScreensSayWhatIsTrueTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        SchoolSetting::create(['school_name' => 'Trial College', 'school_code' => 'TC', 'school_level_mode' => 'secondary']);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada@true.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);
        $this->admin->roles()->sync(Role::where('name', 'admin')->pluck('id'));
        $this->admin->branches()->attach(Branch::value('id'), ['is_default' => true]);
    }

    public function test_quick_assign_has_no_script_when_there_is_no_form_to_run_it_on(): void
    {
        $this->actingAs($this->admin)->get(route('admin.quick-assign.create'))->assertOk()->assertDontSee('searchInput.addEventListener', false);

        AcademicSession::create(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active', 'is_current' => true]);
        $this->get(route('admin.quick-assign.create'))->assertOk()->assertSee('searchInput.addEventListener', false);
    }

    public function test_the_parents_sign_in_page_does_not_count_the_school(): void
    {
        $this->get(route('parent.login'))->assertOk()->assertDontSee('Active Parents')->assertDontSee('24/7');
    }

    public function test_no_screen_needs_the_internet_to_draw_itself(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php') && preg_match('#(src|href)="https?://(?!www\.w3\.org)[^"]*\.(js|css)#', file_get_contents($file->getPathname()))) {
                $found[] = $file->getFilename();
            }
        }
        $this->assertSame([], $found, 'Serve scripts and styles from public/: many schools have no internet.');
    }

    public function test_no_blade_directive_is_glued_to_a_word(): void
    {
        // Blade reads "Fee@include(...)" as text, like an e-mail address: the parents' fees page printed
        // "@include('partials.fee-days', ...)" after every fee. A space or a new line before the @ is enough.
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')
                && preg_match('/\w@(include|if|elseif|else|endif|foreach|endforeach|forelse|empty|endforelse|for|endfor|can|endcan|unless|endunless|isset|endisset|php|endphp|error|enderror|auth|endauth)(?=[\s(]|$)/m', file_get_contents($file->getPathname()))) {
                $found[] = $file->getFilename();
            }
        }
        $this->assertSame([], $found, 'Put a space or a new line before the @: Blade leaves a directive glued to a word as text.');
    }

    public function test_success_is_said_once(): void
    {
        $said = 'Saved, and said once.';
        foreach (['admin.fee-categories.index', 'admin.users.index', 'admin.sequences.index', 'admin.marks.index', 'admin.pta.index'] as $page) {
            $html = $this->actingAs($this->admin)->withSession(['success' => $said])->get(route($page))->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, $said), $page);
        }
    }

    public function test_the_filters_of_a_french_school_open_on_its_classes(): void
    {
        foreach (['admin.marks.index', 'admin.exam-publishing.index', 'admin.exam-schedules.index'] as $page) {
            $this->assertSame('english', $this->actingAs($this->admin)->get(route($page))->assertOk()->viewData('educationSystem'), $page);
        }
        Form::query()->update(['education_system' => 'french']);
        foreach (['admin.marks.index', 'admin.exam-publishing.index', 'admin.exam-schedules.index'] as $page) {
            $this->assertSame('french', $this->actingAs($this->admin)->get(route($page))->assertOk()->viewData('educationSystem'), $page);
        }
    }
}
