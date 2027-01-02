<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\SchoolSetting;
use App\Models\Setting;
use App\Models\User;
use App\Services\Accounting\LedgerHealth;
use App\Services\Backup\DatabaseDump;
use App\Services\Backup\SchoolBackup;
use App\Services\ConfigurationHealthService;
use App\Services\EdutrustPay\SchedulerPulse;
use App\Support\DatabaseDown;
use App\Support\FileSize;
use App\Support\WindowsInstaller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeDump;
use Tests\TestCase;
use ZipArchive;

/** Round 4 review, P1: a daily copy, a second place, and a tested way back. */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $admin;
    private string $root;
    private FakeDump $dump;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'edutrust-backup-test-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->root.'/usb', 0755, true);
        config(['backup.folder' => $this->root.DIRECTORY_SEPARATOR.'here']);
        Storage::fake('public');
        Storage::fake('local');
        $this->travelTo('2026-10-05 08:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Collège Test', 'school_code' => 'TS']);
        $this->admin = $this->person('super_admin');
        $this->actingAs($this->admin);

        $this->dump = new FakeDump;
        $this->app->instance(DatabaseDump::class, $this->dump);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function person(string $role): User
    {
        $user = User::create(['first_name' => 'Ada', 'last_name' => ucfirst($role), 'email' => "{$role}@example.test", 'password' => 'password', 'role' => $role, 'is_active' => true]);
        $user->branches()->attach($this->branch->id, ['is_default' => true]);

        return $user;
    }

    private function backups(): SchoolBackup
    {
        return app(SchoolBackup::class);
    }

    public function test_a_backup_holds_the_database_and_the_uploads_and_not_the_secrets(): void
    {
        Storage::disk('public')->put('logos/school.png', 'logo');
        Storage::disk('local')->put('students/documents/birth.pdf', 'birth');

        $this->artisan('edutrust:backup')->assertSuccessful();

        $made = $this->backups()->last();
        $this->assertStringStartsWith('edutrust_college-test_2026-10-05_080000_', $made['name']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($made['path']));
        $this->assertSame($this->dump->sql, $zip->getFromName('database.sql'));
        $this->assertSame('logo', $zip->getFromName('files/public/logos/school.png'));
        $this->assertSame('birth', $zip->getFromName('files/private/students/documents/birth.pdf'));
        $about = json_decode($zip->getFromName('about.json'), true);
        $this->assertSame('Collège Test', $about['school']);
        $this->assertSame([7, 7], $about['rows']['payments']);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertStringNotContainsString('.env', $zip->getNameIndex($i));
        }
        $zip->close();
        $this->assertSame([], glob($this->root.'/here/work-*'), 'nothing is left lying about');
    }

    public function test_the_hourly_run_makes_two_backups_a_day_whenever_the_computer_is_on(): void
    {
        $run = fn (string $at) => [$this->travelTo($at), $this->artisan('edutrust:backup', ['--if-due' => true])->assertSuccessful()->run()];
        $this->assertSame([13, 17], $this->backups()->hours(), 'midday and the end of the day, unless chosen');

        $run('2026-10-05 08:00:00');
        $this->assertCount(1, $this->backups()->all(), 'the first one does not wait for midday');
        $run('2026-10-05 09:00:00');
        $this->assertCount(1, $this->backups()->all());
        $run('2026-10-05 13:00:00');
        $run('2026-10-05 14:00:00');
        $this->assertCount(2, $this->backups()->all(), 'the one of midday');
        $run('2026-10-05 17:00:00');
        $run('2026-10-05 18:00:00');
        $this->assertCount(3, $this->backups()->all(), 'the one of the end of the day');
        // Off since the evening, on again two days later in the morning.
        $run('2026-10-07 07:00:00');
        $this->assertCount(4, $this->backups()->all());
        $run('2026-10-07 08:00:00');
        $this->assertCount(4, $this->backups()->all());
    }

    public function test_one_hour_chosen_before_keeps_its_place_beside_the_other(): void
    {
        Setting::query()->updateOrCreate(['branch_id' => null, 'key' => 'backup.hour'], ['group' => 'backup', 'type' => 'string', 'value' => '16']);
        Setting::forget();
        $this->assertSame([13, 16], $this->backups()->hours());

        $this->put(route('admin.backups.update'), ['copy_to' => '', 'hour' => 12, 'hour2' => 12])->assertSessionHasErrors('hour2');
        $this->put(route('admin.backups.update'), ['copy_to' => '', 'hour' => 18, 'hour2' => 11])->assertSessionHasNoErrors();
        $this->assertSame([11, 18], $this->backups()->hours());
        $this->put(route('admin.backups.update'), ['copy_to' => '', 'hour' => 15])->assertSessionHasNoErrors();
        $this->assertSame([15], $this->backups()->hours(), 'once a day, when the school says so');
    }

    public function test_the_second_folder_catches_up_when_the_disk_is_back(): void
    {
        $usb = $this->root.DIRECTORY_SEPARATOR.'usb';
        $this->put(route('admin.backups.update'), ['copy_to' => $usb, 'hour' => 15])->assertSessionHasNoErrors();
        $this->assertSame(15, $this->backups()->hour());

        $this->post(route('admin.backups.store'))->assertSessionHas('success');
        $this->assertCount(1, glob($usb.'/edutrust_*.zip'));
        $this->assertTrue($this->backups()->last()['copied']);

        rename($usb, $usb.'-away');
        $this->travelTo('2026-10-06 15:00:00');
        $this->post(route('admin.backups.store'))->assertSessionHas('error');
        $this->assertCount(2, $this->backups()->all(), 'it is made all the same');
        $this->assertFalse($this->backups()->last()['copied']);
        $this->assertStringContainsString('not found', $this->backups()->verdict()['message']);

        rename($usb.'-away', $usb);
        $this->travelTo('2026-10-06 16:00:00');
        $this->artisan('edutrust:backup', ['--if-due' => true])->assertSuccessful();
        $this->assertCount(2, glob($usb.'/edutrust_*.zip'));
        $this->assertTrue($this->backups()->last()['copied']);
    }

    public function test_a_second_folder_that_would_not_help_is_refused(): void
    {
        foreach (['backups', $this->root.'/nowhere', base_path('storage'), public_path()] as $folder) {
            $this->put(route('admin.backups.update'), ['copy_to' => $folder, 'hour' => 16])->assertSessionHasErrors('copy_to');
        }
        $this->assertNull($this->backups()->copyFolder());
    }

    public function test_a_week_then_one_a_month_are_kept_and_another_school_is_left_alone(): void
    {
        $usb = $this->root.DIRECTORY_SEPARATOR.'usb';
        $here = $this->root.DIRECTORY_SEPARATOR.'here';
        File::makeDirectory($here);
        $names = ['2025-06-30', '2026-08-01', '2026-08-31', '2026-09-10', '2026-09-20', '2026-09-28', '2026-09-29', '2026-09-30', '2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04'];
        foreach ($names as $day) {
            file_put_contents("{$here}/edutrust_college-test_{$day}_160000_0123abcd.zip", 'x');
        }
        file_put_contents("{$usb}/edutrust_another-school_2024-01-01_160000_0123abcd.zip", 'x');
        file_put_contents("{$usb}/holiday photos.zip", 'x');
        $this->backups()->choose($usb, 16);
        $days = fn (string $in) => collect(glob($in.'/edutrust_college-test_*.zip'))->map(fn ($f) => substr(basename($f), 22, 10))->sort()->values()->all();
        $kept = ['2026-08-31', '2026-09-28', '2026-09-29', '2026-09-30', '2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04', '2026-10-05'];

        // Two at the most go in one run, the oldest first.
        $this->artisan('edutrust:backup')->assertSuccessful();
        $this->assertSame(array_slice($names, 2), array_slice($days($here), 0, -1));
        $this->assertSame($kept, $days($usb), 'what is about to go is not copied first');

        $this->travelTo('2026-10-05 16:00:00');
        $this->artisan('edutrust:backup')->assertSuccessful();
        $this->assertSame([...$kept, '2026-10-05'], $days($here));
        $this->assertSame([...$kept, '2026-10-05'], $days($usb));
        $this->assertFileExists("{$usb}/edutrust_another-school_2024-01-01_160000_0123abcd.zip");
        $this->assertFileExists("{$usb}/holiday photos.zip");
    }

    public function test_a_backup_that_fails_says_so_and_leaves_no_half_file(): void
    {
        $this->dump->fails = 'The database tool answered: Access denied';

        $this->artisan('edutrust:backup')->assertFailed();

        $this->assertCount(0, $this->backups()->all());
        $this->assertStringContainsString('Access denied', $this->backups()->verdict()['message']);
        $this->post(route('admin.backups.store'))->assertSessionHas('error', $this->dump->fails);

        $this->dump->fails = null;
        $this->post(route('admin.backups.store'))->assertSessionHas('success');
        $this->assertStringNotContainsString('Access denied', $this->backups()->verdict()['message']);
    }

    public function test_the_trial_counts_what_came_back(): void
    {
        $this->artisan('edutrust:backup', ['--test' => true])->assertSuccessful();
        $name = $this->backups()->last()['name'];
        $this->assertTrue($this->backups()->remembered()['tested']['ok']);

        // The file is whole: a row that came and went while it was made is
        // told, and does not make the backup a bad one (C3).
        $this->dump->back = ['payments' => 6] + $this->dump->rows;
        $this->post(route('admin.backups.test', $name))->assertSessionHas('success', fn ($said) => str_contains($said, 'payments'));
        $this->assertSame('warn', $this->backups()->verdict()['level']);
        $this->assertStringContainsString('payments', $this->backups()->verdict()['message']);
        $this->get(route('admin.backups.index'))->assertSee('with other figures');

        $this->dump->back = null;
        $this->post(route('admin.backups.test', $name))->assertSessionHas('success', fn ($said) => str_contains($said, 'as many as were saved'));
        $this->assertStringNotContainsString('payments', $this->backups()->verdict()['message']);
    }

    public function test_sign_ins_and_remembered_figures_are_not_compared(): void
    {
        $this->dump->rows += ['sessions' => 4, 'cache' => 30, 'cache_locks' => 1, 'jobs' => 2];
        $this->artisan('edutrust:backup')->assertSuccessful();

        $this->dump->back = ['sessions' => 9, 'cache' => 0, 'cache_locks' => 0, 'jobs' => 0] + $this->dump->rows;
        $this->post(route('admin.backups.test', $this->backups()->last()['name']))->assertSessionHas('success', fn ($said) => str_contains($said, 'as many as were saved'));
    }

    public function test_no_page_looks_for_the_second_folder(): void
    {
        $usb = $this->root.DIRECTORY_SEPARATOR.'usb';
        $this->backups()->choose($usb, 16);
        $this->artisan('edutrust:backup')->assertSuccessful();
        $this->assertSame(1, $this->backups()->room()['copy']['count']);

        // The computer it is on goes off: the page says what the last copy
        // found there, without the twenty seconds Windows takes to look.
        rename($usb, $usb.'-away');
        $this->assertSame(1, $this->backups()->room()['copy']['count']);
        $this->get(route('admin.backups.index'))->assertOk()->assertSee('Second folder:');
        // The daily run is what goes and looks.
        $this->assertNotNull($this->backups()->copy());
        $this->assertArrayNotHasKey('copy', $this->backups()->room());
        // Another folder starts without the figures of the first.
        rename($usb.'-away', $usb);
        $this->assertNull($this->backups()->copy());
        $this->backups()->choose($this->root.DIRECTORY_SEPARATOR.'other', 16);
        $this->assertArrayNotHasKey('copy', $this->backups()->room());
    }

    public function test_configuration_health_tells_how_old_the_last_backup_is(): void
    {
        $titles = fn (string $kind) => collect(app(ConfigurationHealthService::class)->report()[$kind])->pluck('title')->join(' | ');
        $this->assertStringContainsString('No backup has been made', $titles('warnings'));

        $this->backups()->choose($this->root.DIRECTORY_SEPARATOR.'usb', 16);
        $this->artisan('edutrust:backup')->assertSuccessful();
        // Both test folders are on one disk, which is a warning of its own.
        $this->assertStringNotContainsString('No backup', $titles('warnings'));

        $this->travelTo('2026-10-07 10:00:00');
        $this->assertStringContainsString('Last backup: 2 days ago', $titles('warnings'));
        $this->travelTo('2026-10-12 10:00:00');
        $this->assertStringContainsString('Last backup: 7 days ago', $titles('errors'));

        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Last backup: 7 days ago')->assertSee(route('admin.backups.index'));
    }

    public function test_only_the_super_admin_opens_the_backups_and_a_download_leaves_a_trace(): void
    {
        $this->artisan('edutrust:backup')->assertSuccessful();
        $name = $this->backups()->last()['name'];

        $this->get(route('admin.backups.index'))->assertOk()->assertSee('05/10/2026 08:00')->assertSee('Back up now');
        $this->get(route('admin.backups.download', $name))->assertOk()->assertDownload($name);
        $this->assertSame(['file' => $name], AuditLog::where('action', 'backup_downloaded')->sole()->new_values);
        $this->get(route('admin.backups.download', 'status.json'))->assertNotFound();
        $this->get(route('admin.backups.download', '..%5C..%5C.env'))->assertNotFound();

        $this->actingAs($this->person('admin'));
        $this->get(route('admin.backups.index'))->assertForbidden();
        $this->get(route('admin.backups.download', $name))->assertForbidden();
        $this->post(route('admin.backups.store'))->assertForbidden();
    }

    public function test_the_choice_of_folder_is_the_same_for_the_scheduler_and_leaves_a_trace(): void
    {
        $usb = $this->root.DIRECTORY_SEPARATOR.'usb';
        $this->put(route('admin.backups.update'), ['copy_to' => $usb.DIRECTORY_SEPARATOR, 'hour' => 17])->assertSessionHasNoErrors();

        $row = Setting::where('key', 'backup.copy_to')->sole();
        $this->assertNull($row->branch_id);
        $this->assertSame($usb, $row->value);
        $this->assertTrue(AuditLog::where('model_type', Setting::class)->where('model_id', $row->id)->exists());
    }

    public function test_putting_back_asks_first_and_refuses_a_file_that_is_no_backup(): void
    {
        $file = $this->root.'/holiday.zip';
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::CREATE);
        $zip->addFromString('beach.jpg', 'x');
        $zip->close();
        $this->artisan('edutrust:restore', ['file' => $file])->expectsOutputToContain('not an EduTrust backup')->assertFailed();

        $this->artisan('edutrust:backup')->assertSuccessful();
        $this->artisan('edutrust:restore', ['file' => $this->backups()->last()['path']])
            ->expectsOutputToContain('Backup of Collège Test')
            ->expectsQuestion('Type replace to go on', 'yes')
            ->expectsOutputToContain('Nothing was changed.')
            ->assertFailed();
        $this->assertSame(1, User::count());
    }

    public function test_a_folder_in_somebodys_own_windows_folder_is_explained(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Only Windows has these folders.');
        }
        $folder = 'C:\Users\Nobody at all\My Drive\EduTrust';
        $says = function () use (&$folder) {
            $this->put(route('admin.backups.update'), ['copy_to' => $folder, 'hour' => 16])->assertSessionHasErrors('copy_to');

            return session('errors')->first('copy_to');
        };

        // Started by the person who is signed in, as XAMPP is: a slip of the pen.
        $this->assertStringContainsString('Plug the disk in', $says());

        // A service: Windows shows it nothing in there. The account is called
        // SERVICE LOCAL on a French Windows, so its folder is what tells.
        $profile = getenv('USERPROFILE');
        try {
            putenv('USERPROFILE=C:\WINDOWS\ServiceProfiles\LocalService');
            $this->assertStringContainsString('C:\EduTrust Google Drive', $says());

            // Neither does it see a drive letter of the person signed in.
            $folder = 'Q:\My Drive\EduTrust';
            $this->assertStringContainsString('only there for the person signed in', $says());
        } finally {
            putenv('USERPROFILE='.$profile);
        }
    }

    public function test_a_computer_set_up_by_the_installer_is_told_to_run_it_again(): void
    {
        $this->assertStringContainsString('schtasks', SchedulerPulse::setup()['command']);
        $this->get(route('admin.backups.index'))->assertOk()->assertSee('php artisan edutrust:restore');
        $this->installerMadeThis();

        $command = SchedulerPulse::setup()['command'];
        $this->assertStringContainsString('install\windows\Install-EduTrust.ps1', $command);
        $this->assertStringContainsString('-Folder "'.$this->root.'"', $command);
        $this->assertFileExists(base_path('install/windows/Install-EduTrust.ps1'));

        // PHP is not on the path there: every command is typed another way.
        $this->assertSame($this->root.'\edutrust', WindowsInstaller::artisan());
        $this->get(route('admin.backups.index'))->assertOk()
            ->assertSee($this->root.'\edutrust edutrust:restore')->assertDontSee('php artisan')->assertSee($command);
        $this->get(route('admin.edutrustpay.index'))->assertOk()->assertSee($command);
        $this->artisan('edutrust:restore', ['file' => 'nowhere.zip'])->assertFailed();
        $advice = collect(app(LedgerHealth::class)->checks())->pluck('advice')->implode(' ');
        $this->assertStringContainsString($this->root.'\edutrust accounting:refile', $advice);
        $this->assertStringNotContainsString('php artisan', $advice);
    }

    public function test_a_trial_is_not_given_a_line_that_cannot_work(): void
    {
        $this->installerMadeThis(['trial' => true]);

        // It has no scheduler to start, and the line for one was refused.
        $this->assertTrue(SchedulerPulse::setup()['trial']);
        foreach (['admin.backups.index', 'admin.edutrustpay.index'] as $page) {
            $this->get(route($page))->assertOk()->assertSee('This is a trial of EduTrust')->assertDontSee('Install-EduTrust.ps1');
        }
        $this->assertStringEndsWith(' -Trial', WindowsInstaller::command());
    }

    public function test_the_database_page_names_the_program_that_is_there(): void
    {
        $page = fn () => DatabaseDown::respond(request())->getContent();
        $this->assertStringContainsString('XAMPP Control Panel', $page());

        // XAMPP started there would take the port of the school's own database.
        $this->installerMadeThis();
        $this->assertStringNotContainsString('XAMPP Control Panel', $page());
        $this->assertStringContainsString('Restart the school', $page());
        $this->assertStringContainsString('EduTrustDatabase', $page());
    }

    public function test_a_backup_cannot_order_the_database_program_about(): void
    {
        // It obeys lines of its own in the file: "\! format" ran as administrator.
        Process::fake();
        File::put($this->root.'/database.sql', 'SELECT 1;');
        $this->dumpInto()->load($this->root.'/database.sql', 'x');

        Process::assertRan(fn ($process) => in_array('--loose-sandbox', $process->command, true));
    }

    public function test_a_backup_of_a_newer_mariadb_can_be_read_by_an_older_program(): void
    {
        // MariaDB 11.4 writes a first line that the program of an older XAMPP stops at.
        $read = [];
        Process::fake(function ($process) use (&$read) {
            $read[] = stream_get_contents($process->input);

            return Process::result();
        });
        $dump = $this->dumpInto();
        File::put($this->root.'/database.sql', "/*M!999999\\- enable the sandbox mode */ \nCREATE TABLE a (b int);\n");
        $dump->load($this->root.'/database.sql', 'x');
        File::put($this->root.'/database.sql', "-- MariaDB dump 10.19\nCREATE TABLE a (b int);\n");
        $dump->load($this->root.'/database.sql', 'x');

        $this->assertSame(["CREATE TABLE a (b int);\n", "-- MariaDB dump 10.19\nCREATE TABLE a (b int);\n"], $read);
    }

    private function dumpInto(): DatabaseDump
    {
        return new class extends DatabaseDump
        {
            protected function connection(): array
            {
                return ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'u', 'password' => 'p'];
            }
        };
    }

    private function installerMadeThis(array $note = []): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('The installer is for Windows.');
        }
        File::ensureDirectoryExists($this->root.'/config');
        File::put($this->root.'/config/install.json', json_encode((object) $note));
        config(['backup.mysql_bin' => str_replace('\\', '/', $this->root).'/programs/mysql/bin']);
    }

    public function test_sizes_are_written_without_the_intl_extension(): void
    {
        // XAMPP leaves intl off: a backup was made, then reported as failed.
        $this->assertSame('0 B', FileSize::of(0));
        $this->assertSame('1,023 B', FileSize::of(1023));
        $this->assertSame('1.0 KB', FileSize::of(1024));
        $this->assertSame('1.0 MB', FileSize::of(1024 * 1024 - 1));
        $this->assertSame('27.4 MB', FileSize::of(28_731_000));
        $this->app->setLocale('fr');
        $this->assertSame('1,4 Go', FileSize::of(1.4 * 1024 ** 3));

        // Laravel's own class refuses to work without it, so nothing uses it.
        $users = collect([...File::allFiles(app_path()), ...File::allFiles(resource_path('views'))])
            ->reject(fn ($file) => $file->getFilename() === 'FileSize.php')
            ->filter(fn ($file) => preg_match('/Illuminate\\\\Support\\\\Number\b|NumberFormatter|IntlDateFormatter|\bCollator\b/', $file->getContents()))
            ->map(fn ($file) => $file->getRelativePathname())->values()->all();
        $this->assertSame([], $users);
    }
}
