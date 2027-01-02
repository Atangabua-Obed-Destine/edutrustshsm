<?php

namespace App\Services\Backup;

use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The school's area in the cloud (2027-01-02).
 *
 * Every school has its own area (an R2 bucket) in the account of EduTrust,
 * and a key that opens that area only. Two things go up:
 *
 *   database/   a backup of the database alone, after every backup. The
 *               uploaded files are not in it: they go up one by one.
 *   files/      every uploaded file, once, soon after it is saved. The
 *               school computer keeps working from its own copy; the cloud
 *               is where it comes back from when that copy is lost.
 *
 * The area refuses to remove or overwrite anything younger than its lock, so
 * a file that changes after it went up gets a copy of its own, and a file
 * removed in EduTrust stays in the cloud. What went up, and where, is kept in
 * the table cloud_file_copies, which is itself in every database backup.
 *
 * Nothing here stops the school's work: no internet means the next run tries
 * again, and what happened is kept beside the backups.
 */
class CloudCopy
{
    private const DISKS = ['public' => 'public', 'local' => 'private'];

    /** Failures in a row before a run gives up: the internet is away. */
    private const GIVE_UP_AFTER = 3;

    public function __construct(private SchoolBackup $backup) {}

    public function configured(): bool
    {
        return filled(config('filesystems.disks.cloud.bucket'))
            && filled(config('filesystems.disks.cloud.key'))
            && filled(config('filesystems.disks.cloud.secret'))
            && filled(config('filesystems.disks.cloud.endpoint'));
    }

    public function disk(): Filesystem
    {
        return Storage::disk('cloud');
    }

    /** The area's name, to show. */
    public function area(): ?string
    {
        return config('filesystems.disks.cloud.bucket') ?: null;
    }

    // ------------------------------------------------------------ waiting

    /** Where database backups wait for the internet. */
    public function waitingFolder(): string
    {
        return $this->backup->folder().DIRECTORY_SEPARATOR.'for-the-cloud';
    }

    /** @return Collection<int, string> paths, oldest first */
    public function waiting(): Collection
    {
        $folder = $this->waitingFolder();

        return collect(is_dir($folder) ? glob($folder.DIRECTORY_SEPARATOR.'edutrust_*.zip') : [])
            ->sort()->values();
    }

    /**
     * Keep a database backup for the cloud. Made beside the full one, from the
     * same copy of the database.
     */
    public function keep(string $zip): void
    {
        $folder = $this->waitingFolder();
        is_dir($folder) || @mkdir($folder, 0750, true);
        @rename($zip, $folder.DIRECTORY_SEPARATOR.basename($zip));

        // A computer without internet for weeks keeps the newest few only.
        $all = $this->waiting();
        $all->take(max(0, $all->count() - (int) config('backup.cloud.waiting', 6)))->each(fn ($p) => @unlink($p));
    }

    // ------------------------------------------------------------ sending

    /**
     * Send what waits: the database backups, then the files. Stops at the
     * first sign that the internet is away.
     *
     * @return array{backups: int, files: int, left: int, error: ?string}
     */
    public function send(?int $seconds = null): array
    {
        $done = ['backups' => 0, 'files' => 0, 'left' => 0, 'error' => null];
        if (! $this->configured()) {
            return $done;
        }
        @set_time_limit(0);
        $this->note(['tried_at' => now()->toIso8601String()]);

        try {
            $done['backups'] = $this->sendBackups();
            [$done['files'], $done['left']] = $this->sendFiles($seconds ?? (int) config('backup.cloud.seconds', 600));
            $this->prune();
        } catch (\Throwable $e) {
            $done['error'] = $this->why($e);
        }

        $this->note(['error' => $done['error']] + ($done['error'] === null
            ? ['files_left' => $done['left'], 'checked_at' => now()->toIso8601String()]
            : []));

        return $done;
    }

    private function sendBackups(): int
    {
        $sent = 0;
        foreach ($this->waiting() as $path) {
            $name = basename($path);
            $stream = fopen($path, 'rb');
            try {
                $this->disk()->writeStream('database/'.$name, $stream);
            } finally {
                is_resource($stream) && fclose($stream);
            }
            // Read back what the cloud holds before the one here goes.
            if ((int) $this->disk()->size('database/'.$name) !== filesize($path)) {
                throw new \RuntimeException(__('The cloud holds another size of :name than was sent.', ['name' => $name]));
            }
            @unlink($path);
            $sent++;
            $this->note(['backup_at' => now()->toIso8601String(), 'backup_name' => $name]);
        }

        return $sent;
    }

    /**
     * Every uploaded file the cloud does not hold yet, or holds in an older
     * form.
     *
     * @return array{0: int, 1: int} sent, still to send
     */
    private function sendFiles(int $seconds): array
    {
        $until = microtime(true) + $seconds;
        $known = DB::table('cloud_file_copies')->get(['path_hash', 'size', 'modified'])->keyBy('path_hash');
        $sent = $failed = 0;
        $todo = $this->toSend($known);

        foreach ($todo as $i => [$disk, $relative, $full, $size, $modified, $hash]) {
            if (microtime(true) > $until) {
                return [$sent, $todo->count() - $i];
            }
            $cloudPath = 'files/'.self::DISKS[$disk].'/'.$relative;
            // Changed since it went up: the first copy stays, locked.
            if ($known->has($hash)) {
                $cloudPath = 'files/changed/'.$modified.'/'.self::DISKS[$disk].'/'.$relative;
            }
            try {
                $stream = fopen($full, 'rb');
                if ($stream === false) {
                    continue;   // being written, or not ours to read; next run
                }
                try {
                    $this->disk()->writeStream($cloudPath, $stream);
                } finally {
                    fclose($stream);
                }
                $failed = 0;
            } catch (\Throwable $e) {
                if (++$failed >= self::GIVE_UP_AFTER) {
                    throw $e;
                }

                continue;
            }
            DB::table('cloud_file_copies')->updateOrInsert(['path_hash' => $hash], [
                'disk' => $disk, 'path' => $relative, 'cloud_path' => $cloudPath,
                'size' => $size, 'modified' => $modified, 'sent_at' => now(),
            ]);
            $sent++;
        }

        return [$sent, 0];
    }

    /** @return Collection<int, array{0: string, 1: string, 2: string, 3: int, 4: int, 5: string}> */
    private function toSend(Collection $known): Collection
    {
        $todo = collect();
        foreach (self::DISKS as $disk => $word) {
            $root = Storage::disk($disk)->path('');
            foreach (is_dir($root) ? File::allFiles($root) : [] as $file) {
                if ($file->getFilename() === '.gitignore' || ! $file->isReadable()) {
                    continue;
                }
                $relative = str_replace('\\', '/', $file->getRelativePathname());
                $hash = sha1($disk.':'.$relative);
                $size = (int) $file->getSize();
                $modified = (int) $file->getMTime();
                $was = $known->get($hash);
                if ($was && (int) $was->size === $size && (int) $was->modified === $modified) {
                    continue;
                }
                $todo->push([$disk, $relative, $file->getPathname(), $size, $modified, $hash]);
            }
        }

        return $todo;
    }

    /** How many files are still to go up. Walks the folders: for the command and tests, not for pages. */
    public function filesLeft(): int
    {
        return $this->toSend(DB::table('cloud_file_copies')->get(['path_hash', 'size', 'modified'])->keyBy('path_hash'))->count();
    }

    /**
     * Database backups in the cloud: all of the last days and the last one of
     * each month. A few at a time, like the ones here.
     */
    private function prune(): void
    {
        $all = $this->backups();
        $recent = now()->subDays((int) config('backup.cloud.keep_days', 35));
        $monthly = now()->startOfMonth()->subMonths((int) config('backup.cloud.keep_months', 12));
        if ($all->contains(fn ($b) => $b['at']->gt(now()->addDay()))) {
            return;   // a clock that is wrong removes nothing
        }
        $keep = $all->take(10)
            ->concat($all->filter(fn ($b) => $b['at']->gte($recent)))
            ->concat($all->filter(fn ($b) => $b['at']->gte($monthly))->unique(fn ($b) => $b['at']->format('Y-m')))
            ->pluck('name')->unique();

        $all->whereNotIn('name', $keep)->reverse()->take(2)
            ->each(fn ($b) => rescue(fn () => $this->disk()->delete('database/'.$b['name']), report: false));
    }

    // ------------------------------------------------------------ reading

    /** @return Collection<int, array{name: string, at: Carbon, size: int}> newest first */
    public function backups(): Collection
    {
        return collect($this->disk()->files('database'))
            ->map(fn ($path) => basename($path))
            ->filter(fn ($name) => preg_match('/^edutrust_[a-z0-9-]+_(\d{4}-\d{2}-\d{2}_\d{6})_[0-9a-f]{8}\.zip$/', $name, $m))
            ->map(function ($name) {
                preg_match('/_(\d{4}-\d{2}-\d{2}_\d{6})_/', $name, $m);

                return ['name' => $name, 'at' => Carbon::createFromFormat('Y-m-d_His', $m[1]), 'size' => (int) $this->disk()->size('database/'.$name)];
            })
            ->sortByDesc(fn ($b) => $b['at']->getTimestamp())->values();
    }

    /** Bring a database backup down into the folder of backups, where the restore command finds it. */
    public function download(string $name): string
    {
        if ($name === 'latest') {
            $name = $this->backups()->first()['name'] ?? throw new BackupFailed(__('The cloud holds no backup of this school yet.'));
        }
        if (! preg_match('/^edutrust_[a-z0-9_-]+\.zip$/', $name) || ! $this->disk()->exists('database/'.$name)) {
            throw new BackupFailed(__('The cloud holds no backup called :name.', ['name' => $name]));
        }
        $target = $this->backup->folder().DIRECTORY_SEPARATOR.$name;
        is_dir(dirname($target)) || @mkdir(dirname($target), 0750, true);
        $this->fetchTo('database/'.$name, $target);

        return $target;
    }

    /**
     * Put back every uploaded file this computer does not have: those the
     * database knows, then any the cloud has that were sent after it.
     *
     * @return array{back: int, failed: int}
     */
    public function bringBack(?\Closure $progress = null): array
    {
        $back = $failed = 0;
        $wanted = collect();
        if (Schema::hasTable('cloud_file_copies')) {
            // The newest copy of each file, as the database knows them.
            foreach (DB::table('cloud_file_copies')->orderBy('id')->cursor() as $row) {
                $wanted->put($row->disk.':'.$row->path, [$row->disk, $row->path, $row->cloud_path]);
            }
        }
        foreach (self::DISKS as $disk => $word) {
            foreach ($this->disk()->allFiles('files/'.$word) as $cloudPath) {
                $relative = substr($cloudPath, strlen('files/'.$word.'/'));
                $wanted->has($disk.':'.$relative) || $wanted->put($disk.':'.$relative, [$disk, $relative, $cloudPath]);
            }
        }

        foreach ($wanted as [$disk, $relative, $cloudPath]) {
            $local = Storage::disk($disk);
            if ($local->exists($relative)) {
                continue;
            }
            try {
                $this->fetchTo($cloudPath, $local->path($relative));
                $back++;
            } catch (\Throwable) {
                $failed++;
            }
            $progress && $progress($back, $failed);
        }

        return ['back' => $back, 'failed' => $failed];
    }

    /**
     * One file a page asked for that this computer has lost: fetched from the
     * cloud and kept here again. Null when the cloud does not have it either.
     */
    public function fetch(string $disk, string $relative): ?string
    {
        if (! $this->configured() || ! isset(self::DISKS[$disk]) || str_contains($relative, '..')) {
            return null;
        }
        $row = Schema::hasTable('cloud_file_copies')
            ? DB::table('cloud_file_copies')->where('path_hash', sha1($disk.':'.$relative))->first()
            : null;

        try {
            $this->fetchTo($row->cloud_path ?? 'files/'.self::DISKS[$disk].'/'.$relative, Storage::disk($disk)->path($relative));

            return $relative;
        } catch (\Throwable) {
            return null;
        }
    }

    private function fetchTo(string $cloudPath, string $target): void
    {
        $stream = $this->disk()->readStream($cloudPath);
        is_dir(dirname($target)) || @mkdir(dirname($target), 0750, true);
        $out = fopen($target.'.part', 'wb');
        try {
            stream_copy_to_stream($stream, $out);
        } finally {
            fclose($out);
            is_resource($stream) && fclose($stream);
        }
        if (! @rename($target.'.part', $target)) {
            @unlink($target.'.part');
            throw new \RuntimeException(__('The file could not be written: :file', ['file' => $target]));
        }
    }

    // ------------------------------------------------------------ checking

    /**
     * Put a small file in the area, read it back and take it away: the key,
     * the area and the internet, all at once.
     *
     * @return string|null why it did not work
     */
    public function check(): ?string
    {
        if (! $this->configured()) {
            return __('The cloud is not set up on this computer: its key is not in the settings file (.env).');
        }
        $probe = 'check/'.Str::random(12).'.txt';
        try {
            $this->disk()->put($probe, $said = 'EduTrust '.now()->toIso8601String());
            $back = $this->disk()->get($probe);
            rescue(fn () => $this->disk()->delete($probe), report: false);

            return $back === $said ? null : __('The cloud gave back another file than was put in.');
        } catch (\Throwable $e) {
            return $this->why($e);
        }
    }

    /**
     * For EduTrustPay's list of schools: when the last backup was made, when
     * the database last reached the cloud, and what went wrong.
     *
     * @return array<string, mixed>
     */
    public function report(): array
    {
        $last = $this->backup->last();
        $known = $this->backup->remembered();
        $up = $this->state();

        return array_filter([
            'made_at' => $last ? $last['at']->toIso8601String() : null,
            'cloud' => $this->configured(),
            'cloud_at' => $up['backup_at'] ?? null,
            'files_left' => $up['files_left'] ?? null,
            'waiting' => $this->configured() ? $this->waiting()->count() : null,
            'level' => $this->backup->verdict()['level'],
            'error' => ($known['error'] ?? null) ?: ($up['error'] ?? null),
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> what the last runs found */
    public function state(): array
    {
        return (array) ($this->backup->remembered()['cloud'] ?? []);
    }

    private function note(array $facts): void
    {
        $this->backup->remember(['cloud' => $facts + $this->state()]);
    }

    /** In words the office can act on. */
    private function why(\Throwable $e): string
    {
        $raw = $e->getMessage().' '.($e->getPrevious()?->getMessage() ?? '');

        return match (true) {
            (bool) preg_match('/Could not resolve host|cURL error (6|7|28)|timed out|Connection refused/i', $raw) => __('The cloud could not be reached. Is the internet on? It is tried again by itself.'),
            (bool) preg_match('/InvalidAccessKeyId|SignatureDoesNotMatch|AccessDenied|403/i', $raw) => __('The cloud refused the key of this school. The key in the settings file (.env) is wrong or was withdrawn.'),
            (bool) preg_match('/NoSuchBucket|404/i', $raw) => __('The area of this school was not found in the cloud. The name in the settings file (.env) is wrong.'),
            default => __('Sending to the cloud stopped: :reason', ['reason' => Str::limit(trim($raw), 200)]),
        };
    }
}
