<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\Backup\CloudCopy;
use App\Services\Backup\DatabaseDump;
use App\Services\Backup\SchoolBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeDump;
use Tests\TestCase;

/**
 * The same journey as CloudBackupTest, against a real area in Cloudflare R2.
 * Skipped unless CLOUD_LIVE_BUCKET, CLOUD_LIVE_ENDPOINT, CLOUD_LIVE_KEY and
 * CLOUD_LIVE_SECRET are in the environment: run by hand on a practice area.
 * Each run works under a folder of its own, so runs do not meet.
 */
class CloudBackupLiveTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $here;

    private string $run;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CLOUD_LIVE_BUCKET', 'CLOUD_LIVE_ENDPOINT', 'CLOUD_LIVE_KEY', 'CLOUD_LIVE_SECRET'] as $needed) {
            if (! getenv($needed)) {
                $this->markTestSkipped('No practice area in the cloud: set the CLOUD_LIVE_* variables.');
            }
        }

        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'edutrust-cloud-live-'.bin2hex(random_bytes(4));
        $this->here = $this->root.DIRECTORY_SEPARATOR.'here';
        foreach (['storage/framework', 'storage/app/tmp'] as $folder) {
            File::makeDirectory("{$this->root}/{$folder}", 0755, true);
        }
        $this->app->useStoragePath($this->root.DIRECTORY_SEPARATOR.'storage');
        config(['backup.folder' => $this->here]);
        $this->run = 'live-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3));
        config(['filesystems.disks.cloud' => array_merge(config('filesystems.disks.cloud'), [
            'bucket' => getenv('CLOUD_LIVE_BUCKET'),
            'endpoint' => getenv('CLOUD_LIVE_ENDPOINT'),
            'key' => getenv('CLOUD_LIVE_KEY'),
            'secret' => getenv('CLOUD_LIVE_SECRET'),
            // Each run in a folder of its own inside the practice area.
            'root' => $this->run,
        ])]);
        Storage::forgetDisk('cloud');
        Storage::fake('public');
        Storage::fake('local');

        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $branch->id, 'school_name' => 'Collège Live', 'school_code' => 'LV']);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Head', 'email' => 'head@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin);
        $this->app->instance(DatabaseDump::class, new FakeDump);
    }

    protected function tearDown(): void
    {
        isset($this->root) && File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_whole_journey_against_the_real_cloud(): void
    {
        $cloud = app(CloudCopy::class);
        $this->assertNull($cloud->check(), 'the key, the area and the internet');

        // A photo, a receipt, and a file big enough to be sent in parts.
        Storage::disk('public')->put('photos/ann.jpg', 'a photo');
        Storage::disk('local')->put('receipts/r1.pdf', 'a receipt');
        Storage::disk('local')->put('big/scan.pdf', $big = random_bytes(12 * 1024 * 1024));

        $this->artisan('edutrust:backup')->assertSuccessful()->run();
        $name = app(SchoolBackup::class)->last()['name'];
        $done = $cloud->send();
        $this->assertNull($done['error'], (string) $done['error']);
        $this->assertSame([1, 3], [$done['backups'], $done['files']]);
        $this->assertSame($name, $cloud->backups()->first()['name']);
        $this->assertSame('ok', app(SchoolBackup::class)->verdict()['level']);

        // A changed file gets a copy of its own; the first stays.
        Storage::disk('public')->put('photos/ann.jpg', 'a new photo');
        touch(Storage::disk('public')->path('photos/ann.jpg'), time() + 60);
        $this->assertSame(1, $cloud->send()['files']);
        $this->assertSame('a photo', $cloud->disk()->get('files/public/photos/ann.jpg'));

        // The lock: nothing younger than 30 days can be removed, whatever the key.
        $removed = rescue(fn () => $cloud->disk()->delete('database/'.$name), false, false);
        $this->assertTrue($cloud->disk()->exists('database/'.$name), 'the lock keeps the backup');

        // A new computer.
        File::deleteDirectory($this->here);
        Storage::fake('public');
        Storage::fake('local');
        DB::table('cloud_file_copies')->delete();   // as on a computer whose database is not back yet
        $path = $cloud->download('latest');
        $this->assertFileExists($path);
        $back = $cloud->bringBack();
        $this->assertSame(0, $back['failed']);
        $this->assertSame('a receipt', Storage::disk('local')->get('receipts/r1.pdf'));
        $this->assertSame($big, Storage::disk('local')->get('big/scan.pdf'));
        $this->assertNotNull(Storage::disk('public')->get('photos/ann.jpg'));
        fwrite(STDERR, "\nLive run folder: {$this->run} (left in the practice area; the lock keeps it 30 days). Delete refused: ".($removed ? 'no' : 'yes')."\n");
    }
}
