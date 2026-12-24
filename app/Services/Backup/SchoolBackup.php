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

    /** From what hour of the day the day's backup is made. */
    public function hour(): int
    {
        return (int) ($this->choice('backup.hour') ?? 16);
    }

    public function choose(?string $copyTo, int $hour): void
    {
        // For the whole installation: the nightly run belongs to no branch.
        foreach (['backup.copy_to' => $copyTo, 'backup.hour' => (string) $hour] as $key => $value) {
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
            return __('This folder was not found on the server computer. Plug the disk in, or make the folder first.');
        }
        foreach (array_filter([base_path(), request()->server('DOCUMENT_ROOT')]) as $served) {
            if ($this->isInside($folder, $served)) {
                return __('This folder can be reached over the network by the web server. Choose one outside it.');
            }
        }

        return $this->canWrite($folder) ? null : __('EduTrust may not write in this folder.');
    }

    /** The second folder is on the disk the first one is on. */
    public function sameDisk(): bool
    {
        $copy = $this->copyFolder();
        $drive = fn (string $path) => preg_match('#^([A-Za-z]):#', $path, $m) ? strtoupper($m[1]) : null;

        return $copy !== null && $drive($copy) !== null && $drive($copy) === $drive($this->folder())
            // A folder that OneDrive or Google Drive sends away is a second place.
            && ! preg_match('/onedrive|google ?drive|dropbox/i', $copy);
    }

    // ------------------------------------------------------------- making

    /** Whether the day's backup is still to be made. */
    public function due(): bool
    {
        $last = $this->last();
        if ($last === null || $last['at']->lt(now()->subDay())) {
            return true;
        }
        $from = now()->startOfDay()->addHours($this->hour());

        return now()->gte($from) && $last['at']->lt($from);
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
            $said = $e instanceof BackupFailed ? $e->getMessage() : __('The backup stopped: :reason', ['reason' => Str::limit($e->getMessage(), 200)]);
            $this->remember(['error' => $said]);
            throw $e instanceof BackupFailed ? $e : new BackupFailed($said, 0, $e);
        }

        $this->remember(['error' => null]);
        $this->copy();
        $this->prune($this->folder());

        return $made;
    }

    private function write(): array
    {
        $folder = $this->folder();
        if (! is_dir($folder) && ! @mkdir($folder, 0750, true)) {
            throw new BackupFailed(__('The folder for backups could not be made: :folder', ['folder' => $folder]));
        }
        $needed = max(50 * 1024 * 1024, 2 * (int) ($this->last()['size'] ?? 0));
        $free = @disk_free_space($folder);
        if ($free !== false && $free < $needed) {
            throw new BackupFailed(__('The disk of the server computer is almost full: :free MB left.', ['free' => number_format($free / 1048576, 0, '.', ' ')]));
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
            && ($zip->statName('database.sql')['size'] ?? -1) === $sqlSize;
        @$zip->close();

        if (! $whole) {
            throw new BackupFailed(__('The backup file was written but could not be read back.'));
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
            'To put it back on a computer where EduTrust is installed, open a command window in the EduTrust folder and type:',
            '',
            '    php artisan edutrust:restore "the address of this file"',
            '',
            'The .env file of the server is NOT in here. Keep a copy of it somewhere else: without its APP_KEY,',
            'the saved e-mail and EdutrustPay passwords cannot be read and have to be typed again.',
            '',
        ]);
    }

    // ------------------------------------------------------------ copying

    /**
     * Bring the second folder up to date: every backup it does not hold yet,
     * so a USB disk that was away for a week catches up when it is back.
     *
     * @return string|null why it did not work
     */
    public function copy(): ?string
    {
        $to = $this->copyFolder();
        if ($to === null) {
            return null;
        }

        $error = null;
        if (! is_dir($to)) {
            $error = __('The second folder was not found: :folder. Is the disk plugged in?', ['folder' => $to]);
        } else {
            $copied = (array) ($this->remembered()['copied'] ?? []);
            foreach ($this->all()->reverse() as $backup) {
                $target = $to.DIRECTORY_SEPARATOR.$backup['name'];
                if (! (is_file($target) && filesize($target) === $backup['size'])) {
                    if (! @copy($backup['path'], $target.'.part') || filesize($target.'.part') !== $backup['size'] || ! @rename($target.'.part', $target)) {
                        @unlink($target.'.part');
                        $error = __('The backup could not be written in the second folder: :folder. Is the disk full?', ['folder' => $to]);
                        break;
                    }
                }
                $copied[$backup['name']] ??= now()->toIso8601String();
            }
            $this->remember(['copied' => array_intersect_key($copied, $this->all()->keyBy('name')->all())]);
            $error === null && $this->prune($to);
        }
        $this->remember(['copy_error' => $error]);

        return $error;
    }

    /** Whether the newest backup is still to be copied to the second folder. */
    public function copyDue(): bool
    {
        $last = $this->last();

        return $last !== null && $this->copyFolder() !== null && ! $last['copied'];
    }

    // ----------------------------------------------------------- removing

    /** Every backup of the last days, then the last one of each month. */
    private function prune(string $folder): void
    {
        $mine = $this->in($folder);
        $recent = now()->subDays((int) config('backup.keep_days', 14));
        $monthly = now()->startOfMonth()->subMonths((int) config('backup.keep_months', 12));

        $keep = $mine->filter(fn ($b) => $b['at']->gte($recent))
            ->concat($mine->filter(fn ($b) => $b['at']->gte($monthly))->unique(fn ($b) => $b['at']->format('Y-m')))
            ->pluck('name');

        $mine->whereNotIn('name', $keep)->each(fn ($b) => @unlink($b['path']));
    }

    // ------------------------------------------------------------ reading

    /** @return Collection<int, array<string, mixed>> newest first */
    public function all(): Collection
    {
        return $this->in($this->folder());
    }

    public function last(): ?array
    {
        return $this->all()->first();
    }

    public function find(string $name): ?array
    {
        return $this->all()->firstWhere('name', $name);
    }

    private function in(string $folder): Collection
    {
        // Another school may keep its backups in the same second folder.
        $slug = $folder === $this->folder() ? null : $this->last()['slug'] ?? null;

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
            'at' => Carbon::createFromFormat('Y-m-d_His', $m[2]),
            'size' => (int) @filesize($path),
            'copied' => isset($this->remembered()['copied'][$name]),
        ];
    }

    // ------------------------------------------------------------- trying

    /**
     * Read a backup back into a database made for the purpose and compare the
     * number of rows of each table.
     *
     * @return array{tables: int, rows: int}
     *
     * @throws BackupFailed
     */
    public function tryOut(array $backup): array
    {
        @set_time_limit(0);
        $work = $this->folder().DIRECTORY_SEPARATOR.'work-'.bin2hex(random_bytes(4));
        mkdir($work, 0750, true);

        try {
            $about = $this->unpack($backup['path'], $work);
            $back = $this->database->tryOut($work.DIRECTORY_SEPARATOR.'database.sql');
            foreach ($about['rows'] ?? [] as $table => [$before, $after]) {
                $n = $back[$table] ?? null;
                if ($n === null || $n < min($before, $after) || $n > max($before, $after)) {
                    throw new BackupFailed(__('Of :expected rows in “:table”, :back came back.', ['table' => $table, 'expected' => $after, 'back' => $n ?? 0]));
                }
            }
            $result = ['tables' => count($back), 'rows' => array_sum($back)];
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

        return $this->last() !== null && ($tested === null || Carbon::parse($tested)->lt(now()->subMonth()));
    }

    /**
     * Take the database (and the files, when asked) out of a backup.
     *
     * @return array<string, mixed> what the backup says about itself
     */
    public function unpack(string $path, string $to, bool $files = false): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            throw new BackupFailed(__('This file cannot be opened as a backup. It may be damaged.'));
        }
        try {
            $about = json_decode((string) $zip->getFromName('about.json'), true);
            if (! is_array($about) || $zip->locateName('database.sql') === false) {
                throw new BackupFailed(__('This file is not an EduTrust backup.'));
            }
            $names = ['database.sql'];
            for ($i = 0; $files && $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (preg_match('#^files/(public|private)/#', $name) && ! preg_match('#(^|/)\.\.(/|$)|[\\\\:]#', $name)) {
                    $names[] = $name;
                }
            }
            if (! $zip->extractTo($to, $names)) {
                throw new BackupFailed(__('The backup could not be unpacked. Is the disk full?'));
            }

            return $about;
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

        return $say('ok', __('Last backup: :when', ['when' => $when]), __('With a copy in :folder.', ['folder' => $this->copyFolder()]));
    }

    /** @return array<string, mixed> */
    public function remembered(): array
    {
        $file = $this->folder().DIRECTORY_SEPARATOR.'status.json';

        return (is_file($file) ? json_decode((string) @file_get_contents($file), true) : null) ?: [];
    }

    private function remember(array $facts): void
    {
        $folder = $this->folder();
        is_dir($folder) || @mkdir($folder, 0750, true);
        @file_put_contents($folder.DIRECTORY_SEPARATOR.'status.json', json_encode($facts + $this->remembered(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    // ------------------------------------------------------------ helpers

    /** One backup at a time: the button and the scheduler may meet. */
    private function alone(\Closure $work): array
    {
        $folder = $this->folder();
        is_dir($folder) || @mkdir($folder, 0750, true);
        $lock = @fopen($folder.DIRECTORY_SEPARATOR.'lock', 'c');
        if (! $lock) {
            throw new BackupFailed(__('EduTrust may not write in the folder for backups: :folder', ['folder' => $folder]));
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new BackupFailed(__('A backup is being made at this moment. Wait for it to end.'));
        }
        try {
            // Left behind when the computer went off in the middle of one.
            foreach (glob($folder.DIRECTORY_SEPARATOR.'work-*', GLOB_ONLYDIR) ?: [] as $left) {
                @filemtime($left) < time() - 7200 && File::deleteDirectory($left);
            }

            return $work();
        } finally {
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
