<?php

namespace Tests\Feature\Install;

use App\Models\Branch;
use App\Models\Form;
use App\Models\User;
use App\Services\SchoolInstaller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A new school installs, seeds, and logs in: what the installer made must be
 * there to use. It was saved with no branch, so every screen hid it.
 */
class FreshInstallTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeded_classes_and_subjects_belong_to_the_school(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $branch = Branch::sole();

        foreach (['forms', 'streams', 'subjects', 'departments', 'grade_scales', 'fee_categories'] as $table) {
            $this->assertSame(0, DB::table($table)->whereNull('branch_id')->count(), "$table rows without a branch");
        }

        $admin = $this->firstAccount();
        $this->assertTrue($admin->branches()->whereKey($branch->id)->exists());

        $form1 = Form::withoutGlobalScopes()->where('short_name', 'F1')->firstOrFail();
        $this->actingAs($admin)->get(route('admin.forms.edit', $form1))->assertOk();
        $this->get(route('admin.subjects.index'))->assertOk()->assertSee('Further Mathematics');
    }

    public function test_an_install_already_made_that_way_is_repaired(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->firstAccount();
        DB::table('forms')->update(['branch_id' => null]);
        DB::table('subjects')->update(['branch_id' => null]);
        DB::table('branch_user')->delete();

        $migration = require database_path('migrations/2026_11_06_090000_stamp_unbranched_rows_on_single_branch_installs.php');
        $migration->up();

        $this->assertSame(0, DB::table('forms')->whereNull('branch_id')->count());
        $this->assertSame(0, DB::table('subjects')->whereNull('branch_id')->count());
        $this->assertSame(1, DB::table('branch_user')->count());
    }

    public function test_an_installation_cut_off_while_its_tables_were_made_starts_over(): void
    {
        $installer = app(SchoolInstaller::class);
        $this->assertFalse($installer->brokeOff(), 'nothing is missing');

        // The current went: the last table is there, but not written down.
        $last = DB::table('migrations')->orderByDesc('id')->first();
        DB::table('migrations')->where('id', $last->id)->delete();
        $this->assertTrue($installer->brokeOff());

        // Another program's database is never emptied.
        DB::table('migrations')->insert(['migration' => '2020_01_01_000000_make_a_shop', 'batch' => 1]);
        $this->assertFalse($installer->brokeOff());
        DB::table('migrations')->where('migration', '2020_01_01_000000_make_a_shop')->delete();

        // Cut before the first line was written: only that one's tables may be there.
        DB::table('migrations')->delete();
        $this->assertFalse($installer->brokeOff());

        // A school that works is not a new one, whatever its list says.
        DB::table('migrations')->insert(['migration' => '0001_01_01_000000_create_users_table', 'batch' => 1]);
        $this->assertTrue($installer->brokeOff());
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->firstAccount();
        $this->assertFalse($installer->brokeOff());
    }

    public function test_a_school_that_lost_its_accounts_keeps_its_pupils(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->firstAccount();
        $branch = Branch::sole();
        $batch = \App\Models\Batch::create(['branch_id' => $branch->id, 'name' => '2099', 'shortcode' => '99', 'is_active' => true]);
        \App\Models\Student::create(['branch_id' => $branch->id, 'student_id' => 'TC0001', 'batch_id' => $batch->id, 'first_name' => 'Bih', 'last_name' => 'Ngwa', 'date_of_birth' => '2017-04-11', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-05']);
        \Illuminate\Support\Facades\Schema::withoutForeignKeyConstraints(fn () => DB::table('users')->delete());
        DB::table('migrations')->where('id', DB::table('migrations')->max('id'))->delete();

        $this->assertFalse(app(SchoolInstaller::class)->brokeOff());
    }

    private function firstAccount(): User
    {
        $school = ['school_name' => 'Trial College', 'school_code' => 'TC', 'school_level_mode' => 'both'];
        $admin = ['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada@example.test', 'password' => 'a-long-password'];

        return app(SchoolInstaller::class)->finish($school, $admin);
    }
}
