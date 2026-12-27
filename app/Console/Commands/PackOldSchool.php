<?php

namespace App\Console\Commands;

use App\Services\Backup\CannotTry;
use App\Services\Backup\DatabaseDump;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Makes an EduTrust backup out of what was saved from an old computer that no
 * longer works: the database as an .sql file (from Save-OldSchool.ps1, or the
 * only thing somebody kept) and, when there is one, its storage\app folder.
 * edutrust:restore then takes it like any other backup, with its checks.
 *
 * Only reads what it is given; writes one new zip.
 */
class PackOldSchool extends Command
{
    protected $signature = 'edutrust:pack-old
        {sql : The database saved from the old computer, an .sql file}
        {--files= : The old storage\app folder (pictures, documents), when it was saved}
        {--school= : The school\'s name, for the backup\'s name}
        {--to= : The folder for the backup (default: beside the .sql file)}';

    protected $description = 'Make a backup that edutrust:restore takes, from an old computer\'s .sql file and files';

    /** Folders of storage\app that are not the school's files. */
    private const NOT_FILES = ['public', 'private', 'backups', 'tmp', 'livewire-tmp', 'framework'];

    public function handle(DatabaseDump $database): int
    {
        $sql = (string) $this->argument('sql');
        if (! is_file($sql)) {
            $this->error("No file at {$sql}.");

            return self::FAILURE;
        }
        if (! $database->isWhole($sql)) {
            $this->error('This .sql file stops before the end (it has no "Dump completed" line), so part of the school would be missing. Save the database again from the old drive. Do not throw the old drive away.');

            return self::FAILURE;
        }
        $files = $this->option('files');
        if ($files !== null && ! is_dir($files)) {
            $this->error("No folder at {$files}.");

            return self::FAILURE;
        }

        // Loaded into a second database first, so a file MySQL refuses is
        // known now and not half way through putting it back.
        $this->line('Reading the database through...');
        try {
            $rows = $database->tryOut($sql);
        } catch (CannotTry $e) {
            $this->warn($e->getMessage().' edutrust:restore will try it.');
            $rows = [];
        } catch (\Throwable $e) {
            $this->error('MySQL refuses this .sql file: '.Str::limit($e->getMessage(), 400));

            return self::FAILURE;
        }
        if ($rows !== [] && ! isset($rows['migrations'])) {
            $this->error('This .sql file is not an EduTrust database: it has no table "migrations".');

            return self::FAILURE;
        }

        $school = trim((string) $this->option('school')) ?: 'School from the old computer';
        $madeAt = $this->madeAt($sql);
        $to = rtrim((string) ($this->option('to') ?: dirname(realpath($sql))), '\\/');
        File::ensureDirectoryExists($to);
        $path = $to.DIRECTORY_SEPARATOR.'edutrust_'.(Str::slug($school) ?: 'school').'_'.$madeAt->format('Y-m-d_His').'_moved.zip';
        if (file_exists($path)) {
            $this->error("There is already a backup at {$path}. Move it away first.");

            return self::FAILURE;
        }

        $zip = new ZipArchive;
        if ($zip->open($part = $path.'.part', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->error("Nothing can be written in {$to}.");

            return self::FAILURE;
        }
        $zip->addFile($sql, 'database.sql');
        [$count, $unread] = $files !== null ? $this->addFiles($zip, $files) : [0, 0];
        $zip->addFromString('about.json', json_encode([
            'school' => $school,
            'made_at' => $madeAt->toIso8601String(),
            'address' => null,
            'rows' => collect($rows)->map(fn ($n) => [$n, $n])->all(),
            'database_size' => filesize($sql),
            'files' => $count,
            'files_not_read' => $unread,
            'moved_from' => 'an old computer (edutrust:pack-old)',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $entries = $count + 2;
        if (! $zip->close()) {
            @unlink($part);
            $this->error("The backup could not be written in {$to}. Is the disk full?");

            return self::FAILURE;
        }

        // Opened again before it counts.
        $check = new ZipArchive;
        $whole = $check->open($part, ZipArchive::CHECKCONS) === true && $check->numFiles === $entries
            && ($check->statName('database.sql')['size'] ?? -1) === filesize($sql);
        @$check->close();
        if (! $whole || ! rename($part, $path)) {
            @unlink($part);
            $this->error('The backup was written but could not be read back.');

            return self::FAILURE;
        }

        $this->info("Backup made: {$path}");
        $this->line(($rows ? array_sum($rows).' rows in '.count($rows).' tables' : 'The database').", {$count} files, saved ".$madeAt->format('d/m/Y H:i').'.');
        if ($unread) {
            $this->warn("{$unread} files could not be read and are not in it.");
        }
        if ($files === null) {
            $this->warn('No --files folder: pictures, logos and documents are not in it. Without them the pupils\' photos and uploaded receipts are missing.');
        }
        $this->line('Next: edutrust:restore "'.$path.'" --last-receipt=<the last number in the receipt book>');

        return self::SUCCESS;
    }

    /**
     * The school's files, laid out as a backup holds them: files/public and
     * files/private. An older EduTrust kept private files at the top of
     * storage\app; those go to files/private as well.
     *
     * @return array{0: int, 1: int} files added, files that could not be read
     */
    private function addFiles(ZipArchive $zip, string $root): array
    {
        $root = rtrim($root, '\\/');
        $count = $unread = 0;
        $add = function (string $from, string $inside) use ($zip, &$count, &$unread) {
            foreach (is_dir($from) ? File::allFiles($from) : [] as $file) {
                if (! $file->isReadable()) {
                    $unread++;

                    continue;
                }
                $name = $inside.'/'.str_replace('\\', '/', $file->getRelativePathname());
                $zip->addFile($file->getPathname(), $name);
                if (preg_match('/^(jpe?g|png|webp|pdf|zip|docx|xlsx)$/i', $file->getExtension())) {
                    $zip->setCompressionName($name, ZipArchive::CM_STORE);
                }
                $count++;
            }
        };

        $add($root.DIRECTORY_SEPARATOR.'public', 'files/public');
        $add($root.DIRECTORY_SEPARATOR.'private', 'files/private');
        foreach (File::directories($root) as $folder) {
            if (! in_array(strtolower(basename($folder)), self::NOT_FILES, true)) {
                $add($folder, 'files/private/'.basename($folder));
            }
        }

        return [$count, $unread];
    }

    /** When the database was saved: mysqldump says so on its last line. */
    private function madeAt(string $sql): Carbon
    {
        $handle = fopen($sql, 'rb');
        fseek($handle, max(0, filesize($sql) - 4096));
        $tail = (string) fread($handle, 4096);
        fclose($handle);
        if (preg_match('/Dump completed on (\d{4}-\d{2}-\d{2} +\d{1,2}:\d{2}:\d{2})/', $tail, $m)) {
            return Carbon::parse(preg_replace('/ +/', ' ', $m[1]));
        }

        return Carbon::createFromTimestamp(filemtime($sql));
    }
}
