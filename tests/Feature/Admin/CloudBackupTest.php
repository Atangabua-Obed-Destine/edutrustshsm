<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\Backup\CloudCopy;
use App\Services\Backup\DatabaseDump;
use App\Services\Backup\SchoolBackup;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Support\FakeDump;
use Tests\TestCase;
use ZipArchive;

/**
 * The school's area in the cloud (2027-01-02): the database after every
 * backup, every uploaded file once, and all of it back on a new computer.
 * The cloud is a folder here; the real one (Cloudflare R2) is tried by hand.
 */
class CloudBackupTest extends TestCase
{
    use RefreshDatabase;

    private string $root;
    private string $here;
    private FakeDump $dump;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'edutrust-cloud-test-'.bin2hex(random_bytes(4));
        $this->here = $this->root.DIRECTORY_SEPARATOR.'here';
        foreach (['storage/framework', 'storage/app/tmp'] as $folder) {
            File::makeDirectory("{$this->root}/{$folder}", 0755, true);
        }
        $this->app->useStoragePath($this->root.DIRECTORY_SEPARATOR.'storage');
        config(['backup.folder' => $this->here]);
        config(['filesystems.disks.cloud' => [
            'driver' => 's3', 'bucket' => 'edutrust-test', 'key' => 'k', 'secret' => 's', 'endpoint' => 'https://example.invalid', 'region' => 'auto',
        ]]);
        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('cloud');
        $this->travelTo('2026-10-05 08:00:00');

        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $branch->id, 'school_name' => 'Collège Test', 'school_code' => 'TS']);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Head', 'email' => 'head@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $this->app->instance(DatabaseDump::class, $this->dump = new FakeDump);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function cloud(): CloudCopy
    {
        return app(CloudCopy::class);
    }

    private function backups(): SchoolBackup
    {
        return app(SchoolBackup::class);
    }

    public function test_after_a_backup_the_database_alone_goes_up(): void
    {
        Storage::disk('public')->put('photos/ann.jpg', 'a photo');
        $this->artisan('edutrust:backup')->assertSuccessful()->run();
        $made = $this->backups()->last();
        $this->assertCount(1, $this->cloud()->waiting(), 'waits here until it is sent');

        $this->artisan('edutrust:cloud')->expectsOutputToContain('Sent: 1 backups, 1 files')->assertSuccessful()->run();
        $this->assertCount(0, $this->cloud()->waiting());
        Storage::disk('cloud')->assertExists('database/'.$made['name']);

        // The database only: the photo went up on its own.
        $zip = new ZipArchive;
        $zip->open($copy = $this->root.'/copy.zip', ZipArchive::CREATE);
        file_put_contents($copy, Storage::disk('cloud')->get('database/'.$made['name']));
        $zip->open($copy);
        $this->assertSame(3, $zip->numFiles);
        $this->assertSame($this->dump->sql, $zip->getFromName('database.sql'));
        $this->assertTrue(json_decode($zip->getFromName('about.json'), true)['files_in_cloud']);
        $zip->close();

        $this->assertSame('ok', $this->backups()->verdict()['level']);
        $this->assertStringContainsString('cloud', $this->backups()->verdict()['message']);
        $report = $this->cloud()->report();
        $this->assertTrue($report['cloud']);
        $this->assertSame(now()->toIso8601String(), $report['cloud_at']);
    }

    public function test_each_file_goes_up_once_and_a_changed_one_gets_a_copy_of_its_own(): void
    {
        Storage::disk('public')->put('photos/ann.jpg', 'a photo');
        Storage::disk('local')->put('receipts/r1.pdf', 'a receipt');
        Storage::disk('local')->put('.gitignore', '*');

        $this->assertSame(2, $this->cloud()->send()['files']);
        Storage::disk('cloud')->assertExists('files/public/photos/ann.jpg');
        Storage::disk('cloud')->assertExists('files/private/receipts/r1.pdf');
        Storage::disk('cloud')->assertMissing('files/private/.gitignore');
        $this->assertSame(0, $this->cloud()->send()['files'], 'nothing twice');
        $this->assertSame(0, $this->cloud()->filesLeft());

        // A new photo over the old one: the first copy stays as it was.
        Storage::disk('public')->put('photos/ann.jpg', 'a new photo');
        touch(Storage::disk('public')->path('photos/ann.jpg'), time() + 60);
        $this->assertSame(1, $this->cloud()->send()['files']);
        $this->assertSame('a photo', Storage::disk('cloud')->get('files/public/photos/ann.jpg'));
        $row = DB::table('cloud_file_copies')->where('path', 'photos/ann.jpg')->first();
        $this->assertStringStartsWith('files/changed/', $row->cloud_path);
        $this->assertSame('a new photo', Storage::disk('cloud')->get($row->cloud_path));
    }

    public function test_without_internet_nothing_is_lost_and_it_goes_up_later(): void
    {
        Storage::disk('public')->put('photos/ann.jpg', 'a photo');
        $away = Mockery::mock(Filesystem::class);
        $away->shouldReceive('writeStream')->andThrow(new \RuntimeException('cURL error 6: Could not resolve host: example.r2.cloudflarestorage.com'));
        $away->shouldReceive('files')->andReturn([]);
        Storage::set('cloud', $away);

        $this->artisan('edutrust:backup')->assertSuccessful()->run();
        $this->artisan('edutrust:cloud')->expectsOutputToContain('Is the internet on?')->assertSuccessful()->run();
        $this->assertCount(1, $this->cloud()->waiting(), 'kept for later');
        $this->travel(2)->hours();
        $this->assertSame('warn', $this->backups()->verdict()['level']);
        $this->assertStringContainsString('Is the internet on?', $this->backups()->verdict()['message']);
        $this->get(route('admin.backups.index'))->assertOk()->assertSee('Is the internet on?');

        // The internet is back.
        Storage::fake('cloud');
        $done = $this->cloud()->send();
        $this->assertSame([1, 1, null], [$done['backups'], $done['files'], $done['error']]);
        $this->assertSame('ok', $this->backups()->verdict()['level']);
    }

    public function test_a_new_computer_gets_the_school_back_from_the_cloud(): void
    {
        Storage::disk('public')->put('photos/ann.jpg', 'a photo');
        Storage::disk('local')->put('receipts/r1.pdf', 'a receipt');
        $this->artisan('edutrust:backup')->assertSuccessful()->run();
        $this->artisan('edutrust:cloud')->assertSuccessful()->run();
        // Sent after the backup: not in its database, still in the cloud.
        Storage::disk('local')->put('receipts/r2.pdf', 'a later receipt');
        $this->travel(20)->minutes();
        $this->artisan('edutrust:cloud')->assertSuccessful()->run();
        $name = $this->backups()->last()['name'];

        // The computer is lost: no backups, no files.
        File::deleteDirectory($this->here);
        Storage::fake('public');
        Storage::fake('local');
        $this->artisan('edutrust:cloud', ['--list' => true])->expectsOutputToContain($name)->assertSuccessful()->run();
        $this->artisan('edutrust:cloud', ['--download' => 'latest'])->expectsOutputToContain('Brought down')->assertSuccessful()->run();
        $this->assertFileExists($this->here.DIRECTORY_SEPARATOR.$name);

        $this->artisan('edutrust:restore', ['file' => $this->here.DIRECTORY_SEPARATOR.$name, '--replace' => true, '--last-receipt' => ''])
            ->expectsOutputToContain('Bringing the uploaded files back from the cloud')
            ->assertSuccessful()->run();
        $this->assertSame([$this->dump->sql], $this->dump->replaced);
        $this->assertSame('a photo', Storage::disk('public')->get('photos/ann.jpg'));
        $this->assertSame('a receipt', Storage::disk('local')->get('receipts/r1.pdf'));
        $this->assertSame('a later receipt', Storage::disk('local')->get('receipts/r2.pdf'));
    }

    public function test_a_private_file_lost_here_comes_back_from_the_cloud_when_opened(): void
    {
        $student = \App\Models\Student::create([
            'branch_id' => Branch::first()->id, 'student_id' => 'TS0001', 'first_name' => 'Ann', 'last_name' => 'Test',
            'date_of_birth' => '2010-01-01', 'gender' => 'female', 'status' => 'active', 'admission_date' => '2026-09-01',
        ]);
        [$source, $field] = ['student', 'birth_certificate'];
        Storage::disk('local')->put('students/ann.jpg', 'a photo');
        $student->forceFill([$field => 'students/ann.jpg'])->save();
        $this->cloud()->send();

        Storage::fake('local');
        $this->get(private_file_url($source, $student, $field))->assertOk();
        $this->assertSame('a photo', Storage::disk('local')->get('students/ann.jpg'), 'kept here again');
    }

    public function test_the_screen_checks_and_sends(): void
    {
        $this->get(route('admin.backups.index'))->assertOk()->assertSee('edutrust-test');
        $this->post(route('admin.backups.cloud-check'))->assertSessionHas('success');
        Storage::disk('public')->put('photos/ann.jpg', 'a photo');
        $this->post(route('admin.backups.cloud-send'))->assertSessionHas('success');
        Storage::disk('cloud')->assertExists('files/public/photos/ann.jpg');
    }

    public function test_nothing_leaves_a_computer_where_the_cloud_is_not_set_up(): void
    {
        config(['filesystems.disks.cloud.bucket' => null]);
        Storage::disk('public')->put('photos/ann.jpg', 'a photo');
        $this->artisan('edutrust:backup')->assertSuccessful()->run();
        $this->artisan('edutrust:cloud')->expectsOutputToContain('not set up')->assertSuccessful()->run();
        $this->assertCount(0, $this->cloud()->waiting());
        Storage::disk('cloud')->assertMissing('files/public/photos/ann.jpg');
        $this->get(route('admin.backups.index'))->assertOk()->assertSee('Not set up on this computer');
    }

    public function test_old_backups_leave_the_cloud_but_the_last_of_each_month_stays(): void
    {
        foreach (['2026-06-10 13:00:00', '2026-06-20 13:00:00', '2026-08-02 13:00:00', '2026-08-03 13:00:00'] as $at) {
            Storage::disk('cloud')->put('database/edutrust_college-test_'.\Carbon\Carbon::parse($at)->format('Y-m-d_His').'_0000abcd.zip', 'x');
        }
        foreach (range(1, 10) as $day) {
            Storage::disk('cloud')->put('database/edutrust_college-test_2026-10-'.sprintf('%02d', $day > 4 ? 4 : $day).'_'.sprintf('%06d', $day).'_0000abcd.zip', 'x');
        }
        $this->cloud()->send();
        $this->cloud()->send();
        $left = $this->cloud()->backups()->pluck('name');
        $this->assertFalse($left->contains(fn ($n) => str_contains($n, '2026-06-10')), 'an older one of June goes');
        $this->assertTrue($left->contains(fn ($n) => str_contains($n, '2026-06-20')), 'the last of June stays');
        $this->assertFalse($left->contains(fn ($n) => str_contains($n, '2026-08-02')));
        $this->assertTrue($left->contains(fn ($n) => str_contains($n, '2026-08-03')));
    }
}
