<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\EdutrustPaySetting;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\Backup\BackupFailed;
use App\Services\Backup\DatabaseDump;
use App\Services\Backup\SchoolBackup;
use App\Services\PaymentRecorder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeDump;
use Tests\TestCase;
use ZipArchive;

/**
 * What went wrong when the first version was tried for real: a damaged
 * database, a damaged file, a clock a year ahead, a school at work.
 */
class RestoreTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private string $root;
    private string $here;
    private string $usb;
    private FakeDump $dump;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'edutrust-restore-test-'.bin2hex(random_bytes(4));
        $this->here = $this->root.DIRECTORY_SEPARATOR.'here';
        $this->usb = $this->root.DIRECTORY_SEPARATOR.'usb';
        foreach (['usb', 'storage/framework', 'storage/app/tmp'] as $folder) {
            File::makeDirectory("{$this->root}/{$folder}", 0755, true);
        }
        // Closing the school for a test must not close the one on this computer.
        $this->app->useStoragePath($this->root.DIRECTORY_SEPARATOR.'storage');
        config(['backup.folder' => $this->here]);
        Storage::fake('public');
        Storage::fake('local');
        $this->travelTo('2026-10-05 08:00:00');

        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Collège Test', 'school_code' => 'TS']);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Head', 'email' => 'head@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($admin);

        $this->app->instance(DatabaseDump::class, $this->dump = new FakeDump);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function backups(): SchoolBackup
    {
        return app(SchoolBackup::class);
    }

    private function backUp(): array
    {
        $this->artisan('edutrust:backup')->assertSuccessful()->run();

        return $this->backups()->last();
    }

    /** Change one byte of what an entry holds, as a tired disk does. */
    private function damage(string $zip, string $entry): void
    {
        $bytes = file_get_contents($zip);
        $at = strpos($bytes, $entry) + strlen($entry) + 4;
        $bytes[$at] = chr(ord($bytes[$at]) ^ 0xFF);
        file_put_contents($zip, $bytes);
    }

    private function restore(string $file, array $options = ['--replace' => true, '--last-receipt' => ''])
    {
        return $this->artisan('edutrust:restore', ['file' => $file] + $options);
    }

    // ------------------------------------------------------ B1: a damaged database

    public function test_a_backup_goes_over_a_damaged_database_and_what_can_be_read_is_kept(): void
    {
        $good = $this->backUp();
        $this->travel(1)->hours();
        $this->dump->broken = ['payments'];

        // Nobody loses what is there without being told, --replace or not.
        $this->restore($good['path'])
            ->expectsOutputToContain('could not be backed up')
            ->expectsOutputToContain('payments')
            ->expectsQuestion('Type replace to go on without it', 'no')
            ->expectsOutputToContain('Nothing was changed.')
            ->assertFailed()->run();
        $this->assertSame([], $this->dump->replaced);
        $this->assertFalse($this->app->isDownForMaintenance());

        $this->restore($good['path'])
            ->expectsQuestion('Type replace to go on without it', 'replace')
            ->expectsOutputToContain('The backup is back in place.')
            ->assertSuccessful()->run();
        $this->assertSame([$this->dump->sql], $this->dump->replaced);

        $kept = glob($this->here.'/damaged_*.zip');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(end($kept)));
        $this->assertStringContainsString('INSERT INTO students', (string) $zip->getFromName('tables/students.sql'));
        $this->assertFalse($zip->getFromName('tables/payments.sql'));
        $this->assertStringContainsString('payments', (string) $zip->getFromName('READ ME.txt'));
        $zip->close();
        $this->assertCount(1, $this->backups()->all(), 'what is left of a database does not count as a backup');
    }

    public function test_what_was_saved_from_a_dead_computer_is_packed_and_put_back(): void
    {
        // What Save-OldSchool.ps1 leaves: the database and storage\app.
        $save = $this->usb.DIRECTORY_SEPARATOR.'save';
        $this->dump->sql = "INSERT INTO students;\n-- Dump completed on 2026-09-30 17:45:10\n";
        File::ensureDirectoryExists($save);
        file_put_contents("{$save}/database.sql", $this->dump->sql);
        foreach (['public/photos/ada.jpg', 'private/receipts/r1.pdf', 'documents/old-style.pdf', 'backups/old.zip'] as $file) {
            File::ensureDirectoryExists(dirname("{$save}/storage-app/{$file}"));
            file_put_contents("{$save}/storage-app/{$file}", 'x');
        }

        $this->artisan('edutrust:pack-old', ['sql' => "{$save}/database.sql", '--files' => "{$save}/storage-app", '--school' => 'Collège Test'])
            ->expectsOutputToContain('Backup made')->assertSuccessful()->run();
        $made = glob("{$save}/edutrust_college-test_2026-09-30_174510_moved.zip");
        $this->assertCount(1, $made);

        $zip = new ZipArchive;
        $zip->open($made[0]);
        foreach (['database.sql', 'about.json', 'files/public/photos/ada.jpg', 'files/private/receipts/r1.pdf', 'files/private/documents/old-style.pdf'] as $name) {
            $this->assertNotFalse($zip->locateName($name), $name);
        }
        $this->assertFalse($zip->locateName('files/private/backups/old.zip'), 'old backups are not school files');
        $zip->close();

        $this->restore($made[0])->expectsOutputToContain('made 30/09/2026 17:45')->assertSuccessful()->run();
        Storage::disk('public')->assertExists('photos/ada.jpg');
        Storage::disk('local')->assertExists('documents/old-style.pdf');
    }

    public function test_a_half_saved_database_is_not_packed(): void
    {
        file_put_contents($sql = $this->usb.DIRECTORY_SEPARATOR.'cut.sql', "INSERT INTO students;\n");
        $this->artisan('edutrust:pack-old', ['sql' => $sql])->expectsOutputToContain('stops before the end')->assertFailed()->run();
        $this->assertSame([], glob($this->usb.DIRECTORY_SEPARATOR.'*.zip'));
    }

    public function test_no_interaction_asks_nothing_and_still_restores(): void
    {
        $good = $this->backUp();
        $this->travel(1)->hours();

        // Started by a program that keeps standard input open: nothing waits.
        $this->restore($good['path'], ['--replace' => true, '--no-interaction' => true])
            ->expectsOutputToContain('not asked: --no-interaction')
            ->assertSuccessful()->run();
    }

    public function test_a_table_that_cannot_be_counted_does_not_stop_the_way_back(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The torn page is made with a function only SQLite can be given.');
        }
        $good = $this->backUp();
        // A column that ends in an error when it is read, as a damaged page does.
        $torn = false;
        DB::connection()->getPdo()->sqliteCreateFunction('torn', function () use (&$torn) {
            return $torn ? throw new \RuntimeException('torn page') : 1;
        }, 1, \PDO::SQLITE_DETERMINISTIC);
        DB::statement('DROP TABLE payments');
        DB::statement('CREATE TABLE payments (id INTEGER, created_at INTEGER GENERATED ALWAYS AS (torn(id)))');
        DB::statement('INSERT INTO payments (id) VALUES (1)');
        $torn = true;

        $this->restore($good['path'], ['--last-receipt' => ''])
            ->expectsOutputToContain('could not be read')
            ->expectsQuestion('Type replace to go on', 'replace')
            ->assertSuccessful()->run();
        $this->assertCount(1, $this->dump->replaced);
    }

    // ------------------------------------------------------------ B2: a wrong clock

    public function test_a_day_with_a_wrong_clock_does_not_remove_the_backups(): void
    {
        $this->backups()->choose($this->usb, 16);
        for ($day = 5; $day <= 16; $day++) {
            $this->travelTo("2026-10-{$day} 16:00:00");
            $this->backUp();
        }
        $before = count(glob($this->here.'/edutrust_*.zip'));

        foreach (range(8, 15) as $hour) {
            $this->travelTo("2028-03-02 {$hour}:00:00");
            $this->artisan('edutrust:backup', ['--if-due' => true])->assertSuccessful()->run();
        }
        $this->assertGreaterThanOrEqual($before - 1, count(glob($this->here.'/edutrust_*.zip')));
        $this->assertGreaterThanOrEqual($before - 1, count(glob($this->usb.'/edutrust_*.zip')));

        // The clock is right again: the one of 2028 is no backup of today.
        $this->travelTo('2026-10-17 16:00:00');
        $verdict = $this->backups()->verdict();
        $this->assertSame('error', $verdict['level']);
        $this->assertStringContainsString('clock', $verdict['title']);
        $this->assertStringContainsString('02/03/2028', $verdict['message']);
        $this->assertTrue($this->backups()->due());
        $files = glob($this->here.'/edutrust_*.zip');
        $this->backUp();
        $this->assertCount(count($files) + 1, glob($this->here.'/edutrust_*.zip'), 'nothing goes while the clock is in doubt');

        // Somebody looked at the clock and says so.
        $odd = $this->backups()->all()->firstWhere('future', true)['name'];
        $right = $this->backups()->last()['name'];
        $this->get(route('admin.backups.index'))->assertOk()->assertSee('Set aside');
        $this->post(route('admin.backups.set-aside', $right))->assertNotFound();
        $this->post(route('admin.backups.set-aside', $odd))->assertSessionHas('success');
        $this->assertFileExists($this->here.'/misdated_'.$odd);
        $this->assertFileExists($this->usb.'/misdated_'.$odd);
        $this->assertStringNotContainsString('clock', $this->backups()->verdict()['title']);
        $this->assertSame(['file' => $odd], AuditLog::where('action', 'backup_set_aside')->sole()->new_values);
    }

    public function test_a_clock_that_went_back_is_named_and_removes_nothing(): void
    {
        $this->travelTo('2026-10-05 16:00:00');
        $this->backUp();
        $this->travelTo('2020-01-01 09:00:00');

        $this->assertStringContainsString('clock', $this->backups()->verdict()['title']);
        $this->assertTrue($this->backups()->due());
        $this->backUp();
        $this->assertFalse($this->backups()->due(), 'one a day, not one an hour');
        $this->assertCount(2, $this->backups()->all());
    }

    // ----------------------------------------------------------- B3: a damaged file

    public function test_a_damaged_backup_is_stopped_before_the_database_is_emptied(): void
    {
        $made = $this->backUp();
        $this->damage($made['path'], 'database.sql');

        $this->restore($made['path'])->expectsOutputToContain('damaged')->assertFailed()->run();
        $this->assertSame([], $this->dump->replaced);
        $this->post(route('admin.backups.test', $made['name']))->assertSessionHas('error');
        $this->assertSame('error', $this->backups()->verdict()['level']);
    }

    public function test_one_damaged_photo_is_named_and_does_not_hold_back_the_rest(): void
    {
        Storage::disk('public')->put('photos/bih.jpg', str_repeat('bih', 50));
        Storage::disk('public')->put('photos/che.jpg', str_repeat('che', 50));
        $made = $this->backUp();
        $this->damage($made['path'], 'files/public/photos/bih.jpg');
        Storage::disk('public')->deleteDirectory('photos');

        $this->post(route('admin.backups.test', $made['name']))->assertSessionHas('error', fn ($said) => str_contains($said, 'bih.jpg'));

        $this->restore($made['path'])->expectsOutputToContain('bih.jpg')->assertSuccessful()->run();
        Storage::disk('public')->assertExists('photos/che.jpg');
        Storage::disk('public')->assertMissing('photos/bih.jpg');
    }

    public function test_it_is_read_into_a_second_database_first(): void
    {
        $made = $this->backUp();
        $was = $this->dump->rows;
        $this->dump->back = ['students' => 2] + $was;
        // The file is whole, so somebody may decide; not without being told.
        $this->restore($made['path'])->expectsOutputToContain('students')
            ->expectsQuestion('Type replace to go on all the same', 'no')
            ->expectsOutputToContain('Nothing was changed.')->assertFailed()->run();
        $this->assertSame([], $this->dump->replaced);
        $this->restore($made['path'])->expectsQuestion('Type replace to go on all the same', 'replace')->assertSuccessful()->run();
        $this->assertCount(1, $this->dump->replaced);
        $this->dump->replaced = [];
        [$this->dump->rows, $this->dump->back] = [$was, null];

        // Where a second database is not allowed, the file itself is what is checked.
        $this->dump->mayTry = false;
        $this->restore($made['path'])->expectsOutputToContain('may not make a second database')->assertSuccessful()->run();
        $this->assertCount(1, $this->dump->replaced);
    }

    public function test_a_copy_on_the_second_disk_is_read_back_and_replaced_when_it_differs(): void
    {
        $made = $this->backUp();
        $copy = $this->usb.DIRECTORY_SEPARATOR.$made['name'];
        file_put_contents($copy, str_repeat('x', $made['size']));

        $this->backups()->choose($this->usb, 16);
        $this->assertNull($this->backups()->copy());
        $this->assertFileEquals($made['path'], $copy);

        // Later the stick goes bad: the trial says so and copies it again.
        file_put_contents($copy, str_repeat('x', $made['size']));
        $this->post(route('admin.backups.test', $made['name']))->assertSessionHas('success');
        $this->assertFileEquals($made['path'], $copy);
    }

    // ------------------------------------------------------ B4: a school at work

    public function test_the_school_is_closed_while_a_backup_is_put_back(): void
    {
        $made = $this->backUp();
        $seen = [];
        $this->dump->whileReplacing = function () use (&$seen) {
            $seen['closed'] = $this->app->isDownForMaintenance();
            try {
                app()->make(SchoolBackup::class)->make();
            } catch (BackupFailed $e) {
                $seen['said'] = $e->getMessage();
            }
        };

        $this->restore($made['path'])->assertSuccessful()->run();

        $this->assertTrue($seen['closed']);
        $this->assertStringContainsString('at this moment', $seen['said']);
        $this->assertFalse($this->app->isDownForMaintenance());
        $this->assertTrue(AuditLog::where('action', 'backup_restored')->exists());
    }

    public function test_when_it_fails_half_way_what_was_there_is_put_back(): void
    {
        $made = $this->backUp();
        $this->travel(1)->hours();
        $this->dump->sql = "INSERT INTO today;\n-- Dump completed";
        $fail = fn (string $what) => fn ($sql) => str_contains($sql, $what) ? throw new BackupFailed('Disk full') : null;

        $this->dump->mayTry = false;
        $this->dump->whileReplacing = $fail('students');
        $this->restore($made['path'])
            ->expectsOutputToContain('Disk full')
            ->expectsOutputToContain('What was there is back')
            ->assertFailed()->run();
        $this->assertSame([$this->dump->sql], $this->dump->replaced);
        $this->assertFalse($this->app->isDownForMaintenance());

        // Neither goes in: nobody works in half a database, and it is not saved as if it were whole.
        $this->travel(1)->hours();
        $this->dump->whileReplacing = $fail('INSERT');
        $this->restore($made['path'])->expectsOutputToContain('stays closed')->assertFailed()->run();
        $this->assertTrue($this->app->isDownForMaintenance());
        $this->artisan('edutrust:backup')->assertFailed()->run();

        $this->dump->whileReplacing = null;
        $this->restore($made['path'])
            ->expectsQuestion('Type replace to go on without it', 'replace')
            ->assertSuccessful()->run();
        $this->assertFalse($this->app->isDownForMaintenance());
        $this->artisan('edutrust:backup')->assertSuccessful()->run();
    }

    public function test_half_a_database_is_not_opened_because_somebody_said_no(): void
    {
        $made = $this->backUp();
        $this->cutOff($made['path']);

        $this->restore($made['path'])
            ->expectsQuestion('Type replace to go on without it', 'no')
            ->expectsOutputToContain('Nothing was changed.')->assertFailed()->run();
        $this->assertTrue($this->app->isDownForMaintenance());
    }

    public function test_an_update_is_taken_back_with_nobody_to_answer_and_leaves_the_school_closed(): void
    {
        // Update-EduTrust.ps1 -Undo: it opens the school itself, when the
        // screens of the version before are there again.
        $undo = ['--replace' => true, '--half-update' => true, '--no-interaction' => true];
        $made = $this->backUp();
        $this->artisan('down')->run();

        // Half an update took a table away, or the disk is full: no copy of that.
        $this->dump->broken = ['payments'];
        $this->restore($made['path'], $undo)->expectsOutputToContain('could not be backed up')
            ->doesntExpectOutputToContain('has to be recorded again')->assertSuccessful()->run();
        $this->assertCount(1, $this->dump->replaced);
        $this->assertTrue($this->app->isDownForMaintenance());
        $this->assertSame($made['name'], AuditLog::where('action', 'backup_restored')->sole()->new_values['file']);

        // The power went in the middle of it: the second time it goes through.
        $this->dump->broken = $this->dump->replaced = [];
        $this->cutOff($made['path'], $undo);
        $this->restore($made['path'], $undo)->assertSuccessful()->run();
        $this->assertCount(1, $this->dump->replaced);
        $this->assertTrue($this->app->isDownForMaintenance());
        $this->assertFalse($this->backups()->remembered()['restore_unfinished']);
    }

    public function test_an_update_is_taken_back_although_its_change_to_the_database_never_works(): void
    {
        // Brought by hand, or a second try: the code of before is the code of
        // now, and bringing the backup up to date would fail like the update.
        $made = $this->backUp();
        $this->artisan('down')->run();
        File::makeDirectory($this->root.'/stops');
        File::put($this->root.'/stops/2099_01_01_000000_stops.php', '<?php return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void { throw new \RuntimeException("two pupils with one number"); } };');
        $this->app->make('migrator')->path($this->root.'/stops');

        $this->restore($made['path'], ['--replace' => true, '--half-update' => true, '--no-interaction' => true])->assertSuccessful()->run();
        $this->assertFalse($this->backups()->remembered()['restore_unfinished']);
        $this->assertTrue($this->app->isDownForMaintenance());
        // Put back by hand it has to follow the code, and says when it cannot.
        $this->restore($made['path'])->expectsOutputToContain('two pupils with one number')->assertFailed()->run();
    }

    /** As a power cut leaves it: the database emptied, and nothing to say so but the note. */
    private function cutOff(string $file, array $options = ['--replace' => true, '--last-receipt' => '']): void
    {
        $this->dump->whileReplacing = fn () => throw new BackupFailed('the power went');
        $this->restore($file, $options)->expectsOutputToContain('stays closed')->assertFailed()->run();
        $this->dump->whileReplacing = null;
        $this->assertTrue($this->backups()->remembered()['restore_unfinished']);
        $this->assertTrue($this->app->isDownForMaintenance());
    }

    public function test_a_database_that_lost_a_table_is_not_saved_as_the_backup_of_the_day(): void
    {
        $this->backUp();
        $all = $this->dump->rows;
        $this->travel(1)->days();

        unset($this->dump->rows['students']);
        // What to do about it is said with what it would cost.
        $this->artisan('edutrust:backup')->expectsOutputToContain('students')->assertFailed()->run();
        $said = $this->backups()->remembered()['error'];
        $this->assertStringContainsString('of 05/10/2026 08:00; putting it back loses everything recorded after that', $said);
        $this->assertCount(1, $this->backups()->all());

        // An update may take a table away.
        $this->dump->rows['migrations'] = $all['migrations'] + 1;
        $this->artisan('edutrust:backup')->assertSuccessful()->run();
    }

    public function test_a_table_somebody_made_by_hand_may_come_and_go(): void
    {
        $all = $this->dump->rows;
        $this->dump->rows['students_copy'] = 3;
        $this->backUp();
        $this->travel(1)->days();

        $this->dump->rows = $all;
        $this->artisan('edutrust:backup')->assertSuccessful()->run();
        $this->assertCount(2, $this->backups()->all());
    }

    public function test_the_tables_of_edutrust_are_known_from_its_updates(): void
    {
        $there = collect(\Illuminate\Support\Facades\Schema::getTables(\Illuminate\Support\Facades\Schema::getCurrentSchemaListing()))->pluck('name')->reject(fn ($t) => str_starts_with($t, 'sqlite_'));
        $this->assertSame([], $there->diff(SchoolBackup::ownTables())->values()->all());
    }

    public function test_a_file_a_crash_left_in_the_way_is_named_before_anything_is_removed(): void
    {
        $made = $this->backUp();
        $this->dump->left = ['C:\\xampp\\mysql\\data\\edutrust\\marks.ibd'];

        $this->restore($made['path'])->expectsOutputToContain('edutrust\\marks.ibd')->assertFailed()->run();
        $this->assertSame([], $this->dump->replaced);
        $this->assertFalse($this->app->isDownForMaintenance());

        $this->dump->left = [];
        $this->restore($made['path'])->assertSuccessful()->run();
    }

    // ------------------------------------------------------ B5, B6: afterwards

    public function test_receipts_go_on_after_the_last_one_in_the_receipt_book(): void
    {
        $made = $this->backUp();
        $this->assertSame('RCP-000001', app(PaymentRecorder::class)->nextReceiptNumber());

        $this->restore($made['path'], ['--replace' => true])
            ->expectsQuestion('Number of the last receipt given out (look in the receipt book, or press Enter to leave it)', 'RCP-000150')
            ->assertSuccessful()->run();
        $this->assertSame('RCP-000151', app(PaymentRecorder::class)->nextReceiptNumber());

        // Another prefix starts its own row of numbers.
        SchoolSetting::first()->update(['receipt_prefix' => 'R27']);
        $this->assertSame('R27-000001', app(PaymentRecorder::class)->nextReceiptNumber());
    }

    public function test_on_a_computer_with_another_key_the_edutrustpay_page_asks_for_the_secret(): void
    {
        DB::table('edutrustpay_settings')->insert([
            'branch_id' => $this->branch->id, 'enabled' => true, 'endpoint' => 'https://console.example.test', 'institution_ref' => 'INS-1', 'key_id' => 'key-1',
            'secret_ciphertext' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('a-secret-of-another-computer'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->get(route('admin.edutrustpay.index'))->assertOk()->assertSee('Paste it again');

        $setting = EdutrustPaySetting::sole();
        $this->assertFalse($setting->isConfigured());
        $setting->secret_ciphertext = 'a-new-secret-of-this-one';
        $setting->save();
        $this->assertSame('a-new-secret-of-this-one', $setting->fresh()->secret());
        $this->assertStringNotContainsString('a-new-secret', (string) DB::table('edutrustpay_settings')->value('secret_ciphertext'));
    }

    // -------------------------------------------------- B7 to B10: room and order

    public function test_the_newest_backup_reaches_the_second_disk_first(): void
    {
        $old = $this->backUp();
        $this->travel(1)->days();
        $new = $this->backUp();
        // The older one cannot be written there.
        File::makeDirectory($this->usb.DIRECTORY_SEPARATOR.$old['name'].'.part');

        $this->backups()->choose($this->usb, 16);
        $this->assertNotNull($this->backups()->copy());
        $this->assertFileExists($this->usb.DIRECTORY_SEPARATOR.$new['name']);
        $this->assertTrue($this->backups()->last()['copied']);
    }

    public function test_a_backup_leaves_room_for_the_database_itself(): void
    {
        $this->backUp();
        $this->get(route('admin.backups.index'))->assertOk()->assertSee('is free');

        config(['backup.keep_free_mb' => 1024 ** 3]);
        $this->travel(1)->days();
        $this->artisan('edutrust:backup')->expectsOutputToContain('almost full')->assertFailed()->run();
        $this->assertCount(1, $this->backups()->all());
    }

    public function test_the_size_of_the_last_database_counts_not_only_the_size_of_the_zip(): void
    {
        $made = $this->backUp();
        $zip = new ZipArchive;
        $zip->open($made['path']);
        $about = json_decode($zip->getFromName('about.json'), true);
        $this->assertSame(strlen($this->dump->sql), $about['database_size']);
        $zip->addFromString('about.json', json_encode(['database_size' => 10 ** 16] + $about));
        $zip->close();

        $this->travel(1)->days();
        $this->artisan('edutrust:backup')->expectsOutputToContain('almost full')->assertFailed()->run();
    }

    public function test_what_a_killed_run_left_behind_is_cleaned_away(): void
    {
        $tmp = $this->root.'/storage/app/tmp';
        file_put_contents($tmp.'/my1A2B.tmp', 'password="secret"');
        file_put_contents($tmp.'/my-0123456789abcdef.cnf', 'password="secret"');
        file_put_contents($tmp.'/report-cards.zip', 'x');
        File::makeDirectory($tmp.'/restore-0123abcd');
        file_put_contents($tmp.'/restore-0123abcd/database.sql', 'x');
        File::makeDirectory($this->here.'/work-0123abcd', 0755, true);

        $this->backUp();

        $this->assertSame(['report-cards.zip'], array_values(array_diff(scandir($tmp), ['.', '..'])));
        $this->assertDirectoryDoesNotExist($this->here.'/work-0123abcd');
    }

    public function test_a_drive_that_only_the_signed_in_person_sees_is_refused(): void
    {
        File::makeDirectory($this->root.'/drive/.shortcut-targets-by-id', 0755, true);
        $this->assertTrue(SchoolBackup::isGoogleDrive($this->root.'/drive'));
        $this->assertFalse(SchoolBackup::isGoogleDrive($this->usb));
    }
}
