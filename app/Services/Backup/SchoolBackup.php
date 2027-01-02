<?php

namespace App\Services\Backup;

use App\Models\SchoolSetting;
use App\Models\Setting;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * The school's backups (round 4 review, P1).
 *
 * One zip holds the database and the uploaded files. It is kept in a private
 * folder of this computer and copied to a second folder the super admin
 * chooses: a USB disk, a second disk, a folder that goes to the internet.
 * What happened is kept in a small file beside the backups rather than in the
 * database, so that it can still be read when the database cannot.
 */
class SchoolBackup
{
    private const NAME = '/^edutrust_([a-z0-9-]+)_(\d{4}-\d{2}-\d{2}_\d{6})_[0-9a-f]{8}\.zip$/';

    /** Days without a backup before it is called a fault. */
    public const LATE_AFTER_DAYS = 3;

    /** The newest ones stay whatever their dates say: a clock can be wrong. */
    private const NEVER_FEWER_THAN = 7;

    /** The most that is removed in one run. */
    private const REMOVED_AT_ONCE = 2;

    /**
     * Written and emptied by EduTrust itself while people work: sign-ins,
     * remembered figures, work in the queue. Their rows are never the same twice.
     */
    private const PASSING = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches'];

    /** This run holds the lock already. */
    private bool $holding = false;

    public function __construct(private DatabaseDump $database) {}

    // ------------------------------------------------------------ choices

    public function folder(): string
    {
        return rtrim((string) config('backup.folder'), '/\\');
    }

    /** The second folder, or null when none was chosen. */
    public function copyFolder(): ?string
    {
        return $this->choice('backup.copy_to') ?: null;
    }

    /** From what hour of the day the day's (first) backup is made. */
    public function hour(): int
    {
        return $this->hours()[0];
    }

    /**
     * The hours of the day from which a backup is made: one or two
     * (2027-01-02: twice a day, midday and the end of the day by default).
     *
     * @return list<int>
     */
    public function hours(): array
    {
        $said = $this->choice('backup.hours');
        // Chosen before there were two: that hour, and the other default one.
        $one = $this->choice('backup.hour');
        $hours = match (true) {
            $said !== null => array_map('intval', array_filter(explode(',', $said), 'is_numeric')),
            $one === null => [13, 17],
            (int) $one < 15 => [(int) $one, 17],
            default => [13, (int) $one],
        };
        $hours = array_values(array_unique(array_filter($hours, fn ($h) => $h >= 0 && $h <= 23)));
        sort($hours);

        return $hours ?: [13];
    }

    /** @param  int|list<int>  $hours */
    public function choose(?string $copyTo, int|array $hours): void
    {
        $hours = array_values(array_unique(array_map('intval', (array) $hours)));
        sort($hours);
        // For the whole installation: the nightly run belongs to no branch.
        foreach (['backup.copy_to' => $copyTo, 'backup.hour' => (string) $hours[0], 'backup.hours' => implode(',', $hours)] as $key => $value) {
            Setting::query()->updateOrCreate(
                ['branch_id' => null, 'key' => $key],
                ['group' => 'backup', 'type' => 'string', 'value' => $value],
            );
        }
        Setting::forget();
    }

    private function choice(string $key): ?string
    {
        return Setting::query()->whereNull('branch_id')->where('key', $key)->value('value');
    }

    /** Why a folder cannot be the second one, or null when it can. */
    public function refuses(string $folder): ?string
    {
        if (! preg_match('#^([A-Za-z]:[\\\\/]|\\\\\\\\|/)#', $folder)) {
            return __('Write the whole address of the folder, for example :example.', ['example' => 'E:\EduTrust backups']);
        }
        if (! is_dir($folder)) {
            return match (true) {
                $this->asService() && self::isPersonal($folder) => self::outOfSight(),
                $this->asService() => __('EduTrust does not find this folder. Plug the disk in, or make the folder first. A drive letter of Google Drive or of another computer is only there for the person signed in to Windows: choose a folder on a disk of this computer.'),
                default => __('This folder was not found on the server computer. Plug the disk in, or make the folder first.'),
            };
        }
        foreach (array_filter([base_path(), request()->server('DOCUMENT_ROOT')]) as $served) {
            if ($this->isInside($folder, $served)) {
                return __('This folder can be reached over the network by the web server. Choose one outside it.');
            }
        }
        if (preg_match('#^[A-Za-z]:#', $folder) && self::isGoogleDrive(substr($folder, 0, 2).'/')) {
            return $this->asService() ? self::outOfSight() : __('This is the drive letter of Google Drive, which only the person signed in to Windows can see; the daily backup cannot. In the settings of Google Drive choose “Mirror files”, then give the address of that folder, for example :example.', ['example' => 'C:\Users\…\My Drive\EduTrust']);
        }

        return $this->canWrite($folder) ? null : __('EduTrust may not write in this folder.');
    }

    /** Inside somebody's own Windows folder: C:\Users\Ada\My Drive. */
    private static function isPersonal(string $folder): bool
    {
        return preg_match('#^[A-Za-z]:[\\\\/]Users[\\\\/]#i', $folder) === 1;
    }

    /**
     * A web server that Windows starts by itself has an account of its own,
     * and Windows shows it nothing of the folders of the people who sign in,
     * whatever rights it is given on the one folder inside.
     */
    private static function outOfSight(): string
    {
        return __('EduTrust does not see this folder: Windows closes the folder of each person (:people) to the server. Make one straight on the disk, for example :example, and in the settings of Google Drive choose “Add folder” to send it to the internet. Close it first to the other people who sign in to this computer: the guide of EduTrust says how, under Backups.', ['people' => 'C:\Users', 'example' => 'C:\EduTrust Google Drive']);
    }

    /** Whether a drive is the one Google Drive makes up for the person signed in. */
    public static function isGoogleDrive(string $drive): bool
    {
        if (is_dir(rtrim($drive, '/\\').DIRECTORY_SEPARATOR.'.shortcut-targets-by-id')) {
            return true;
        }

        return PHP_OS_FAMILY === 'Windows' && preg_match('#^[A-Za-z]:/?$#', $drive)
            && str_contains((string) @shell_exec('vol '.substr($drive, 0, 2).' 2>nul'), 'Google Drive');
    }

    private function onDiskOf(string $a, string $b): bool
    {
        $drive = fn (string $path) => preg_match('#^([A-Za-z]):#', $path, $m) ? strtoupper($m[1]) : null;

        return $drive($a) !== null && $drive($a) === $drive($b);
    }

    /** The second folder is on the disk the first one is on. */
    public function sameDisk(): bool
    {
        $copy = $this->copyFolder();

        return $copy !== null && $this->onDiskOf($copy, $this->folder())
            // A folder that OneDrive or Google Drive sends away is a second place.
            && ! preg_match('/onedrive|google ?drive|dropbox/i', $copy);
    }

    // ------------------------------------------------------------- making

    /** Whether a backup is still to be made: none since the last hour chosen went by. */
    public function due(): bool
    {
        $last = $this->last();
        if ($last === null || $last['at']->lt(now()->subDay())) {
            return true;
        }
        $passed = collect($this->hours())
            ->map(fn ($h) => now()->startOfDay()->addHours($h))
            ->filter(fn ($at) => now()->gte($at))
            ->last() ?? now()->subDay()->startOfDay()->addHours(max($this->hours()));

        return $last['at']->lt($passed);
    }

    /**
     * Make a backup, copy it, and remove the ones that are too old.
     *
     * @return array{name: string, path: string, at: Carbon, size: int}
     *
     * @throws BackupFailed
     */
    public function make(): array
    {
        @set_time_limit(0);
        $this->remember(['tried_at' => now()->toIso8601String()]);

        try {
            $made = $this->alone(fn () => $this->write());
        } catch (\Throwable $e) {
            $said = $e instanceof BackupFailed ? $e->getMessage() : __('The backup stopped: :reason', ['reason' => Str::limit(\App\Support\Refusal::says($e), 200)]);
            $this->remember(['error' => $said]);
            throw $e instanceof BackupFailed ? $e : new BackupFailed($said, 0, $e);
        }

        $this->remember(['error' => null]);
        $this->prune($this->folder());
        $this->copy();

        return $made;
    }

    private function write(): array
    {
        $folder = $this->folder();
        if (! is_dir($folder) && ! @mkdir($folder, 0750, true)) {
            throw new BackupFailed(__('The folder for backups could not be made: :folder', ['folder' => $folder]));
        }
        if ($this->remembered()['restore_unfinished'] ?? false) {
            throw new BackupFailed(__('A backup was being put back and that did not end, so the database is not whole. Put the backup back first.'));
        }
        // The database is written out in full before it is packed, and MySQL
        // itself stops when the disk is full.
        $last = $this->last();
        $about = $last ? $this->about($last['path']) : [];
        $needed = 1.2 * ((int) ($about['database_size'] ?? 0) + (int) ($last['size'] ?? 0)) + $this->keepFree();
        $free = @disk_free_space($folder);
        if ($free !== false && $free < $needed) {
            throw new BackupFailed(__('The disk of the server computer is almost full: :free MB left, and a backup needs :needed MB.', [
                'free' => number_format($free / 1048576, 0, '.', ' '), 'needed' => number_format($needed / 1048576, 0, '.', ' '),
            ]));
        }

        $school = (string) (SchoolSetting::current()?->school_name ?: config('app.name'));
        $at = now();
        $name = 'edutrust_'.$this->slug($school).'_'.$at->format('Y-m-d_His').'_'.bin2hex(random_bytes(4)).'.zip';
        $work = $folder.DIRECTORY_SEPARATOR.'work-'.bin2hex(random_bytes(4));
        mkdir($work, 0750, true);

        try {
            // Counted on both sides of the copy: people go on working while
            // it is made, and the trial compares with these.
            $before = $this->database->rows();
            $this->refuseHalf($about, $before);
            $this->database->write($sql = $work.DIRECTORY_SEPARATOR.'database.sql');
            $after = $this->database->rows();

            $zip = new ZipArchive;
            if ($zip->open($part = $work.DIRECTORY_SEPARATOR.'backup.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new BackupFailed(__('The backup file could not be written.'));
            }
            $zip->addFile($sql, 'database.sql');
            [$files, $unread] = $this->addUploads($zip);
            $zip->addFromString('about.json', json_encode([
                'school' => $school,
                'made_at' => $at->toIso8601String(),
                'address' => config('app.url'),
                'rows' => collect($before)->map(fn ($n, $table) => [$n, $after[$table] ?? $n])->all(),
                'database_size' => filesize($sql),
                'files' => $files,
                'files_not_read' => $unread,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $zip->addFromString('READ ME.txt', $this->readMe($school, $at));
            if (! $zip->close()) {
                throw new BackupFailed(__('The backup file could not be written.'));
            }

            $this->complete($part, filesize($sql), $files + 3);
            $path = $folder.DIRECTORY_SEPARATOR.$name;
            if (! rename($part, $path)) {
                throw new BackupFailed(__('The backup file could not be written.'));
            }
            $this->remember(['files_not_read' => $unread]);

            // For the cloud, the database alone: the files go up one by one.
            // A fault here leaves the backup made; the next one tries again.
            $cloud = app(CloudCopy::class);
            if ($cloud->configured()) {
                rescue(function () use ($work, $sql, $school, $at, $before, $after, $name, $cloud) {
                    $small = new ZipArchive;
                    $small->open($slim = $work.DIRECTORY_SEPARATOR.$name, ZipArchive::CREATE | ZipArchive::EXCL);
                    $small->addFile($sql, 'database.sql');
                    $small->addFromString('about.json', json_encode([
                        'school' => $school,
                        'made_at' => $at->toIso8601String(),
                        'address' => config('app.url'),
                        'rows' => collect($before)->map(fn ($n, $table) => [$n, $after[$table] ?? $n])->all(),
                        'database_size' => filesize($sql),
                        'files' => 0,
                        'files_in_cloud' => true,
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $small->addFromString('READ ME.txt', $this->readMe($school, $at)."\r\nThe uploaded files are not in this one: they are in the cloud, under files/. The restore command brings them back.\r\n");
                    $small->close();
                    $this->complete($slim, filesize($sql), 3);
                    $cloud->keep($slim);
                }, report: false);
            }
        } finally {
            File::deleteDirectory($work);
        }

        return $this->describe($path);
    }

    /** @return array{0: int, 1: int} files added, files that could not be read */
    private function addUploads(ZipArchive $zip): array
    {
        $files = $unread = 0;
        foreach (['public', 'local'] as $disk) {
            $root = Storage::disk($disk)->path('');
            foreach (is_dir($root) ? File::allFiles($root) : [] as $file) {
                if (! $file->isReadable()) {
                    $unread++;

                    continue;
                }
                $inside = 'files/'.($disk === 'local' ? 'private' : 'public').'/'.str_replace('\\', '/', $file->getRelativePathname());
                $zip->addFile($file->getPathname(), $inside);
                // Photos and PDFs are packed already; packing them again only costs time.
                if (preg_match('/^(jpe?g|png|webp|pdf|zip|docx|xlsx)$/i', $file->getExtension())) {
                    $zip->setCompressionName($inside, ZipArchive::CM_STORE);
                }
                $files++;
            }
        }

        return [$files, $unread];
    }

    /** Open the finished file again before it counts as a backup. */
    private function complete(string $path, int $sqlSize, int $entries): void
    {
        $zip = new ZipArchive;
        $whole = $zip->open($path, ZipArchive::CHECKCONS) === true
            && $zip->numFiles === $entries
            && ($zip->statName('database.sql')['size'] ?? -1) === $sqlSize
            && $this->damagedIn($zip) === [];
        @$zip->close();

        if (! $whole) {
            throw new BackupFailed(__('The backup file was written but could not be read back.'));
        }
    }

    /**
     * A database that lost a table since the last backup is not whole, and
     * saving it day after day would push the good ones out. An update of
     * EduTrust may take a table away; then the list of updates has grown. A
     * table somebody made by hand may come and go.
     */
    private function refuseHalf(array $about, array $rows): void
    {
        $gone = array_diff(array_keys($about['rows'] ?? []), array_keys($rows));
        $updated = ($rows['migrations'] ?? 0) > ($about['rows']['migrations'][1] ?? 0);

        if ($gone !== [] && ! $updated && ($gone = array_intersect($gone, self::ownTables())) !== []) {
            throw new BackupFailed(__('The table “:table” of EduTrust is gone from the database, so no backup was made: it would not be whole. Nobody should work in EduTrust until somebody who knows the database has looked at it. The last backup is of :date; putting it back loses everything recorded after that.', [
                'table' => implode('”, “', array_slice($gone, 0, 5)),
                'date' => Carbon::parse($about['made_at'])->format('d/m/Y H:i'),
            ]));
        }
    }

    /**
     * The tables EduTrust makes itself, read from its updates.
     *
     * @return list<string>
     */
    public static function ownTables(): array
    {
        $own = ['migrations'];
        foreach (glob(database_path('migrations/*.php')) ?: [] as $file) {
            preg_match_all("/Schema::(?:create\\(|rename\\([^,]+,)\\s*'(\\w+)'/", (string) file_get_contents($file), $made);
            array_push($own, ...$made[1]);
        }

        return array_values(array_unique($own));
    }

    /**
     * Keep what can still be read of a damaged database, table by table. It
     * is no backup: it does not stand in the list and nothing removes it.
     *
     * @return array{path: string, saved: list<string>, lost: list<string>}
     */
    public function rescue(): array
    {
        $folder = $this->folder();
        $work = $folder.DIRECTORY_SEPARATOR.'work-'.bin2hex(random_bytes(4));
        if (! @mkdir($work, 0750, true)) {
            throw new BackupFailed(__('The folder for backups could not be made: :folder', ['folder' => $folder]));
        }
        try {
            $kept = $this->database->rescue($work);
            $path = $folder.DIRECTORY_SEPARATOR.'damaged_'.now()->format('Y-m-d_His').'_'.bin2hex(random_bytes(4)).'.zip';
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL);
            foreach (File::files($work) as $file) {
                $zip->addFile($file->getPathname(), 'tables/'.$file->getFilename());
            }
            $zip->addFromString('READ ME.txt', implode("\r\n", [
                'What could still be read of the database of EduTrust on '.now()->format('d/m/Y H:i').', before a backup was put in its place.',
                'Each table is in a file of its own. A file with PART in its name breaks off before the end.',
                '',
                'Not read, or not to the end: '.(implode(', ', $kept['lost']) ?: 'none'),
                '',
            ]));
            if (! $zip->close()) {
                throw new BackupFailed(__('The backup file could not be written.'));
            }

            return ['path' => $path] + $kept;
        } finally {
            File::deleteDirectory($work);
        }
    }

    private function readMe(string $school, Carbon $at): string
    {
        return implode("\r\n", [
            'EduTrust backup of '.$school.', made on '.$at->format('d/m/Y H:i'),
            '',
            'It holds everything the school has recorded: pupils, marks, fees, accounts, staff and their documents.',
            'Whoever has this file can read all of it. Keep it locked away.',
            '',
            'To put it back on a computer where EduTrust is installed, open a command window in its folder and type:',
            '',
            '    php artisan edutrust:restore "the address of this file"',
            '',
            'On a Windows server made with the installer of EduTrust, open PowerShell as administrator and type instead:',
            '',
            '    C:\EduTrust\edutrust edutrust:restore "the address of this file"',
            '',
            'The .env file of the server is NOT in here. Keep a copy of it somewhere else: without its APP_KEY,',
            'the saved e-mail and EdutrustPay passwords cannot be read and have to be typed again.',
            '',
        ]);
    }

    // ------------------------------------------------------------ copying

    /**
     * Bring the second folder up to date: every backup it does not hold yet,
     * so a USB disk that was away for a week catches up when it is back. The
     * newest goes first, for a disk that has room for one more only.
     *
     * @return string|null why it did not work
     */
    public function copy(): ?string
    {
        $to = $this->copyFolder();
        if ($to === null) {
            return null;
        }

        $error = $room = null;
        if (! is_dir($to)) {
            $error = $this->asService() && self::isPersonal($to) ? self::outOfSight() : ($this->asService()
                ? __('The daily run did not find the second folder: :folder. Is the disk plugged in? A drive letter of Google Drive or of another computer is only there for the person signed in to Windows: choose a folder on a disk of this computer.', ['folder' => $to])
                : __('The second folder was not found: :folder. Is the disk plugged in?', ['folder' => $to]));
        } else {
            // First the room, then what is to go into it.
            $this->prune($to);
            $copied = (array) ($this->remembered()['copied'] ?? []);
            $all = $this->all();
            foreach ($all->whereIn('name', $this->kept($all)) as $backup) {
                $target = $to.DIRECTORY_SEPARATOR.$backup['name'];
                $there = is_file($target) && filesize($target) === $backup['size']
                    && (isset($copied[$backup['name']]) || $this->same($backup['path'], $target));
                if (! $there) {
                    unset($copied[$backup['name']]);
                    if ($error = $this->copyOne($backup, $target)) {
                        break;
                    }
                }
                $copied[$backup['name']] ??= now()->toIso8601String();
            }
            $this->remember(['copied' => array_intersect_key($copied, $all->keyBy('name')->all())]);
            $room = $this->roomIn($to);
        }
        $this->remember(['copy_error' => $error, 'copy_room' => $room ? ['folder' => $to] + $room : null]);

        return $error;
    }

    /** @return string|null why it did not work */
    private function copyOne(array $backup, string $target): ?string
    {
        $to = dirname($target);
        $free = @disk_free_space($to);
        $needed = $backup['size'] + ($this->onDiskOf($to, $this->folder()) ? $this->keepFree() : 0);
        if ($free !== false && $free < $needed) {
            return __('There is no room left for the backup in the second folder: :folder.', ['folder' => $to]);
        }
        $done = @copy($backup['path'], $target.'.part')
            // Read back: a stick that wears out takes a file and gives another.
            && $this->same($backup['path'], $target.'.part')
            && @rename($target.'.part', $target);
        if (! $done) {
            @unlink($target.'.part');
        }

        return $done ? null : __('The backup could not be written in the second folder: :folder. The disk is full or worn out.', ['folder' => $to]);
    }

    private function same(string $a, string $b): bool
    {
        return @filesize($a) === @filesize($b) && @hash_file('xxh3', $a) === @hash_file('xxh3', $b);
    }

    /**
     * The scheduler of Windows, and the web server where it is a service, run
     * as the computer itself and not as a person. The name of that account
     * changes with the language of Windows; the place of its folder does not.
     */
    private function asService(): bool
    {
        return PHP_OS_FAMILY === 'Windows' && (str_ends_with((string) getenv('USERNAME'), '$')
            || preg_match('#[\\\\/](ServiceProfiles|systemprofile)([\\\\/]|$)#i', (string) getenv('USERPROFILE')) === 1);
    }

    /** Whether the newest backup is still to be copied to the second folder. */
    public function copyDue(): bool
    {
        $last = $this->last();

        return $last !== null && $this->copyFolder() !== null && ! $last['copied'];
    }

    // ----------------------------------------------------------- removing

    /**
     * The ones to keep: every backup of the last days, the last one of each
     * month, and the newest few whatever their dates.
     *
     * @return Collection<int, string> names
     */
    private function kept(Collection $mine): Collection
    {
        $recent = now()->subDays((int) config('backup.keep_days', 7));
        $monthly = now()->startOfMonth()->subMonths((int) config('backup.keep_months', 6));

        // Twice a day: both of the last two days, then the last of each day.
        return $mine->take(self::NEVER_FEWER_THAN)
            ->concat($mine->filter(fn ($b) => $b['at']->gte(now()->subDays(2))))
            ->concat($mine->filter(fn ($b) => $b['at']->gte($recent))->unique(fn ($b) => $b['at']->format('Y-m-d')))
            ->concat($mine->filter(fn ($b) => $b['at']->gte($monthly))->unique(fn ($b) => $b['at']->format('Y-m')))
            ->pluck('name')->unique()->values();
    }

    /**
     * Remove what is too old, a little at a time. By the dates alone, one day
     * with the clock a year ahead would remove nearly all of them.
     */
    private function prune(string $folder): void
    {
        $mine = $this->in($folder);
        if ($mine->concat($this->all())->contains('future', true)) {
            return;
        }

        $mine->whereNotIn('name', $this->kept($mine)->concat($this->kept($this->all())))
            ->reverse()->take(self::REMOVED_AT_ONCE)
            ->each(fn ($b) => @unlink($b['path']));
    }

    /**
     * Take a backup out of the list whose date is still to come, once
     * somebody has looked at the clock. The file stays, under another name.
     */
    public function setAside(string $name): bool
    {
        $odd = $this->find($name);
        if (! ($odd['future'] ?? false)) {
            return false;
        }
        foreach (array_filter([$this->folder(), $this->copyFolder()]) as $folder) {
            $file = $folder.DIRECTORY_SEPARATOR.$name;
            is_file($file) && @rename($file, $folder.DIRECTORY_SEPARATOR.'misdated_'.$name);
        }

        return $this->find($name) === null;
    }

    // --------------------------------------------------------------- room

    /** What stays free on the disk for the database itself. */
    private function keepFree(): float
    {
        return 1048576.0 * (int) config('backup.keep_free_mb', 2048);
    }

    /**
     * What the backups take on each disk, and for how many more there is room.
     * Pages ask this. The second folder may be on a computer that is off, and
     * Windows looks for it for twenty seconds: what the last copy found there
     * is kept, and no page goes and looks.
     *
     * @return array<string, array{count: int, size: int, free: float, more: int}>
     */
    public function room(): array
    {
        $copy = $this->remembered()['copy_room'] ?? null;

        return array_filter([
            'here' => $this->roomIn($this->folder()),
            'copy' => $copy && $copy['folder'] === $this->copyFolder() ? array_diff_key($copy, ['folder' => 1]) : null,
        ]);
    }

    /** @return array{count: int, size: int, free: float, more: int}|null */
    private function roomIn(string $folder): ?array
    {
        $free = is_dir($folder) ? @disk_free_space($folder) : false;
        if ($free === false) {
            return null;
        }
        $one = max(1, (int) ($this->last()['size'] ?? 0));
        $spare = $this->onDiskOf($folder, $this->folder()) ? $free - $this->keepFree() : $free;
        $mine = $this->in($folder);

        return ['count' => $mine->count(), 'size' => (int) $mine->sum('size'), 'free' => (float) $free, 'more' => (int) max(0, floor($spare / $one))];
    }

    // ------------------------------------------------------------ reading

    /** @return Collection<int, array<string, mixed>> newest first */
    public function all(): Collection
    {
        return $this->in($this->folder());
    }

    /** The newest one. A date still to come is a clock's mistake, not a backup of today. */
    public function last(): ?array
    {
        return $this->all()->firstWhere('future', false);
    }

    public function find(string $name): ?array
    {
        return $this->all()->firstWhere('name', $name);
    }

    private function in(string $folder): Collection
    {
        // Another school may keep its backups in the same second folder.
        $slug = $folder === $this->folder() ? null : $this->all()->first()['slug'] ?? null;

        return collect(is_dir($folder) ? scandir($folder) : [])
            ->filter(fn ($name) => preg_match(self::NAME, $name))
            ->map(fn ($name) => $this->describe($folder.DIRECTORY_SEPARATOR.$name))
            ->when($slug, fn ($all) => $all->where('slug', $slug))
            ->sortByDesc(fn ($b) => $b['at']->getTimestamp())
            ->values();
    }

    private function describe(string $path): array
    {
        preg_match(self::NAME, $name = basename($path), $m);

        return [
            'name' => $name,
            'path' => $path,
            'slug' => $m[1],
            'at' => $at = Carbon::createFromFormat('Y-m-d_His', $m[2]),
            'future' => $at->gt(now()->addMinutes(10)),
            'size' => (int) @filesize($path),
            'copied' => isset($this->remembered()['copied'][$name]),
        ];
    }

    // ------------------------------------------------------------- trying

    /**
     * Read a backup back into a database made for the purpose and compare the
     * number of rows of each table.
     *
     * @return array{tables: int, rows: int, differs: list<string>}
     *
     * @throws BackupFailed
     */
    public function tryOut(array $backup): array
    {
        @set_time_limit(0);

        return $this->alone(fn () => $this->readBack($backup));
    }

    private function readBack(array $backup): array
    {
        $work = $this->folder().DIRECTORY_SEPARATOR.'work-'.bin2hex(random_bytes(4));
        mkdir($work, 0750, true);

        try {
            $about = $this->unpack($backup['path'], $work);
            if ($about['damaged']) {
                throw new BackupFailed(__('Part of this backup is damaged: :names', ['names' => implode(', ', array_slice($about['damaged'], 0, 5))]));
            }
            $back = $this->database->tryOut($work.DIRECTORY_SEPARATOR.'database.sql');
            $differs = $this->differences($about, $back);
            // The one on the second disk is the one that will be needed.
            $copy = $this->copyFolder().DIRECTORY_SEPARATOR.$backup['name'];
            if ($backup['copied'] && is_file($copy) && ! $this->same($backup['path'], $copy)) {
                $this->remember(['copied' => array_diff_key($this->remembered()['copied'], [$backup['name'] => 1])]);
                $this->copy();
            }
            $result = ['tables' => count($back), 'rows' => array_sum($back), 'differs' => $differs];
            $this->remember(['tested' => ['name' => $backup['name'], 'at' => now()->toIso8601String(), 'ok' => true, 'said' => null] + $result]);

            return $result;
        } catch (CannotTry $e) {
            $this->remember(['tested' => ['name' => $backup['name'], 'at' => now()->toIso8601String(), 'ok' => null, 'said' => $e->getMessage()]]);
            throw $e;
        } catch (\Throwable $e) {
            $this->remember(['tested' => ['name' => $backup['name'], 'at' => now()->toIso8601String(), 'ok' => false, 'said' => $e->getMessage()]]);
            throw $e instanceof BackupFailed ? $e : new BackupFailed($e->getMessage(), 0, $e);
        } finally {
            File::deleteDirectory($work);
        }
    }

    /** Once a month a backup is read back on its own. */
    public function tryDue(): bool
    {
        $tested = $this->remembered()['tested']['at'] ?? null;

        return $this->last() !== null && ($tested === null || ! Carbon::parse($tested)->between(now()->subMonth(), now()->addDay()));
    }

    /**
     * Where what came back is not what was counted before and after saving.
     * The file is whole all the same, or it would have been refused already:
     * a row that came and went between the two counts looks like this too.
     *
     * @return list<string>
     */
    public function differences(array $about, array $back): array
    {
        $said = [];
        foreach (array_diff_key($about['rows'] ?? [], array_flip(self::PASSING)) as $table => [$before, $after]) {
            $n = $back[$table] ?? 0;
            if ($n < min($before, $after) || $n > max($before, $after) || ! isset($back[$table])) {
                $said[] = __('Of :expected rows in “:table”, :back came back.', ['table' => $table, 'expected' => $after, 'back' => $n]);
            }
        }

        return $said;
    }

    /**
     * Whether the database now holds what the trial held a moment ago. Nobody
     * was at work in between.
     *
     * @throws BackupFailed
     */
    public function sameAsTrial(array $trial, array $now): void
    {
        foreach (array_diff_key($trial, array_flip(self::PASSING)) as $table => $n) {
            if (($now[$table] ?? null) !== $n) {
                throw new BackupFailed(__('Of :expected rows in “:table”, :back came back.', ['table' => $table, 'expected' => $n, 'back' => $now[$table] ?? 0]));
            }
        }
    }

    /** What a backup says about itself, or nothing when it cannot be read. */
    private function about(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }
        $about = json_decode((string) @$zip->getFromName('about.json'), true);
        $zip->close();

        return is_array($about) ? $about : [];
    }

    /**
     * Entries whose content is not what was written: each one is read through
     * and compared with the sum the zip keeps of it.
     *
     * @return list<string>
     */
    private function damagedIn(ZipArchive $zip): array
    {
        $damaged = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            $sum = hash_init('crc32b');
            $stream = @$zip->getStreamIndex($i);
            $read = $stream ? @hash_update_stream($sum, $stream) : -1;
            if ($read !== $entry['size'] || hash_final($sum) !== sprintf('%08x', $entry['crc'] & 0xFFFFFFFF)) {
                $damaged[] = $entry['name'];
            }
        }

        return $damaged;
    }

    /**
     * Take the database (and the files, when asked) out of a backup. A
     * damaged database stops here; a damaged upload is left out and named.
     *
     * @return array<string, mixed> what the backup says about itself, and `damaged`
     */
    public function unpack(string $path, string $to, bool $files = false): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            throw new BackupFailed(__('This file cannot be opened as a backup. It may be damaged.'));
        }
        try {
            if ($zip->locateName('about.json') === false || $zip->locateName('database.sql') === false) {
                throw new BackupFailed(__('This file is not an EduTrust backup.'));
            }
            $damaged = $this->damagedIn($zip);
            $about = json_decode((string) @$zip->getFromName('about.json'), true);
            if (! is_array($about) || in_array('database.sql', $damaged, true)) {
                throw new BackupFailed(__('This backup is damaged: the database in it cannot be read whole. Take the copy in the second folder, or an older backup.'));
            }
            $names = ['database.sql'];
            for ($i = 0; $files && $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (! in_array($name, $damaged, true) && preg_match('#^files/(public|private)/#', $name) && ! preg_match('#(^|/)\.\.(/|$)|[\\\\:]#', $name)) {
                    $names[] = $name;
                }
            }
            $sql = $to.DIRECTORY_SEPARATOR.'database.sql';
            if (! $zip->extractTo($to, $names) || filesize($sql) !== $zip->statName('database.sql')['size']) {
                throw new BackupFailed(__('The backup could not be unpacked. Is the disk full?'));
            }
            if (! $this->database->isWhole($sql)) {
                throw new BackupFailed(__('The copy of the database stopped before the end.'));
            }

            return ['damaged' => $damaged] + $about;
        } finally {
            $zip->close();
        }
    }

    // ---------------------------------------------------------- verdict

    /**
     * How the backups stand, in one line and one word.
     *
     * @return array{level: 'ok'|'warn'|'error', title: string, message: string}
     */
    public function verdict(): array
    {
        $say = fn (string $level, string $title, string $message) => compact('level', 'title', 'message');
        $last = $this->last();
        $known = $this->remembered();

        if ($known['restore_unfinished'] ?? false) {
            return $say('error', __('A backup was not put back to the end'), __('The database is not whole. Put the backup back again before anybody works in it.'));
        }
        if ($odd = $this->all()->firstWhere('future', true)) {
            return $say('error', __('The clock of this computer is wrong, or was'), __('This computer says it is :now, but one backup is dated :date. If :now is not right, set the clock. If it is, press “Set aside” beside that backup.', ['now' => now()->format('d/m/Y H:i'), 'date' => $odd['at']->format('d/m/Y H:i')]));
        }
        if ($last === null) {
            return $say(Student::withoutGlobalScopes()->exists() ? 'error' : 'warn', __('No backup has been made'),
                ($known['error'] ?? null) ?: __('If this computer breaks down or is stolen, everything the school has recorded is lost.'));
        }

        $days = (int) $last['at']->copy()->startOfDay()->diffInDays(now()->startOfDay());
        $when = match ($days) {
            0 => __('today at :time', ['time' => $last['at']->format('H:i')]),
            1 => __('yesterday at :time', ['time' => $last['at']->format('H:i')]),
            default => __(':count days ago', ['count' => $days]),
        };

        if ($days >= 2) {
            return $say($days >= self::LATE_AFTER_DAYS ? 'error' : 'warn', __('Last backup: :when', ['when' => $when]),
                ($known['error'] ?? null) ?: __('It should be made every day. If this computer was on, the scheduler is not running on it.'));
        }
        if ($known['error'] ?? null) {
            return $say('warn', __('The last backup did not work'), $known['error']);
        }
        if (($known['tested']['ok'] ?? null) === false) {
            return $say('error', __('A backup could not be read back'), (string) $known['tested']['said']);
        }
        if ($differs = $known['tested']['differs'] ?? []) {
            return $say('warn', __('A backup that was tried held other figures than were counted'), implode(' ', array_slice($differs, 0, 3)).' '.__('It can happen when people are at work while it is made. Try a newer one.'));
        }
        $cloud = app(CloudCopy::class);
        if ($cloud->configured()) {
            $up = $cloud->state();
            $sent = isset($up['backup_at']) ? Carbon::parse($up['backup_at']) : null;
            if ($sent === null || $sent->lt($last['at']->copy()->subHours(1))) {
                // Red after two days without the cloud; until then the internet may just be away.
                $since = $sent ?? $this->all()->last()['at'] ?? $last['at'];
                $old = $since->lt(now()->subDays(2));

                return $say($old ? 'error' : 'warn', __('The last backup has not reached the cloud yet'),
                    ($up['error'] ?? null) ?: __('It goes up by itself within a quarter of an hour when the internet is on.'));
            }
            if ($up['error'] ?? null) {
                return $say('warn', __('Sending to the cloud stopped'), $up['error']);
            }
        }
        if ($this->copyFolder() === null && $cloud->configured()) {
            return $say('ok', __('Last backup: :when', ['when' => $when]), __('With a copy in the cloud.'));
        }
        if ($this->copyFolder() === null) {
            return $say('warn', __('Backups are only on this computer'), __('If its disk breaks or it is stolen, they are lost with it. Choose a second folder: a USB disk, a second disk, or a folder that is sent to the internet.'));
        }
        if (! $last['copied']) {
            $copied = $this->all()->firstWhere('copied', true);
            $old = $copied === null || $copied['at']->lt(now()->subDays(7));

            return $say($old ? 'error' : 'warn', __('The last backup is only on this computer'),
                ($known['copy_error'] ?? null) ?: __('It has not been copied to :folder yet.', ['folder' => $this->copyFolder()]));
        }
        if ($this->sameDisk()) {
            return $say('warn', __('Both copies are on the same disk'), __('If that disk breaks, both are lost. Choose a folder on another disk.'));
        }
        if (($known['files_not_read'] ?? 0) > 0) {
            return $say('warn', __('Some files are not in the backup'), __(':count uploaded files could not be read.', ['count' => $known['files_not_read']]));
        }
        foreach ($this->room() as $where => $room) {
            if ($room['more'] < 3) {
                return $say('warn', __('The disk for the backups is filling up'), $where === 'here'
                    ? __('On the server computer there is room for :count more. Make room, or have a bigger disk put in.', ['count' => $room['more']])
                    : __('In the second folder there is room for :count more. Make room, or choose a bigger disk.', ['count' => $room['more']]));
            }
        }

        return $say('ok', __('Last backup: :when', ['when' => $when]), __('With a copy in :folder.', ['folder' => $this->copyFolder()]));
    }

    /** @return array<string, mixed> */
    public function remembered(): array
    {
        $file = $this->folder().DIRECTORY_SEPARATOR.'status.json';

        return (is_file($file) ? json_decode((string) @file_get_contents($file), true) : null) ?: [];
    }

    /** @param  array<string, mixed>  $facts */
    public function remember(array $facts): void
    {
        $folder = $this->folder();
        is_dir($folder) || @mkdir($folder, 0750, true);
        @file_put_contents($folder.DIRECTORY_SEPARATOR.'status.json', json_encode($facts + $this->remembered(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    // ------------------------------------------------------------ helpers

    /**
     * One run at a time, whether it makes, tries or puts back a backup: the
     * button, the scheduler and somebody at the keyboard may meet.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    public function alone(\Closure $work): mixed
    {
        if ($this->holding) {
            return $work();
        }
        $folder = $this->folder();
        is_dir($folder) || @mkdir($folder, 0750, true);
        $lock = @fopen($folder.DIRECTORY_SEPARATOR.'lock', 'c');
        if (! $lock) {
            throw new BackupFailed(__('EduTrust may not write in the folder for backups: :folder', ['folder' => $folder]));
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new BackupFailed(__('A backup is being made, tried or put back at this moment. Wait for it to end.'));
        }
        $this->holding = true;
        try {
            // Left behind when the computer went off in the middle of one.
            // Nobody else is at work here: this run holds the lock.
            foreach ([$folder.DIRECTORY_SEPARATOR.'work-*', storage_path('app/tmp/restore-*')] as $left) {
                array_map(File::deleteDirectory(...), glob($left, GLOB_ONLYDIR) ?: []);
            }
            rescue(fn () => $this->database->sweep(), report: false);

            return $work();
        } finally {
            $this->holding = false;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function slug(string $school): string
    {
        return trim(Str::limit(Str::slug($school), 40, ''), '-') ?: 'school';
    }

    private function isInside(string $folder, string $parent): bool
    {
        $plain = fn (string $p) => rtrim(strtolower(str_replace('\\', '/', realpath($p) ?: $p)), '/').'/';

        return str_starts_with($plain($folder), $plain($parent));
    }

    private function canWrite(string $folder): bool
    {
        $probe = $folder.DIRECTORY_SEPARATOR.'edutrust-'.bin2hex(random_bytes(4)).'.tmp';
        $can = @file_put_contents($probe, 'x') === 1;
        @unlink($probe);

        return $can;
    }
}
