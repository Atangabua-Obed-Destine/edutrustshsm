<?php

namespace Tests\Support;

use App\Services\Backup\BackupFailed;
use App\Services\Backup\CannotTry;
use App\Services\Backup\DatabaseDump;

/**
 * The tools of MySQL are not there in a test; what surrounds them is. What
 * they do for real is run by hand on a throwaway MariaDB.
 */
class FakeDump extends DatabaseDump
{
    public string $sql = "INSERT INTO students;\n-- Dump completed";

    public array $rows = ['migrations' => 9, 'payments' => 7, 'students' => 3];

    /** What the trial finds, when it is not what was saved. */
    public ?array $back = null;

    /** Why the whole database cannot be written, or null. */
    public ?string $fails = null;

    /** Tables that cannot be read any more. */
    public array $broken = [];

    public bool $mayTry = true;

    /** Files of tables MySQL no longer knows. */
    public array $left = [];

    public function leftovers(array $tables): array
    {
        return $this->left;
    }

    /** What the school's own database was replaced with, in order. */
    public array $replaced = [];

    /** Called at the moment of replacing. */
    public ?\Closure $whileReplacing = null;

    public function write(string $file, ?string $table = null): void
    {
        if ($table === null ? ($this->fails || $this->broken) : in_array($table, $this->broken, true)) {
            throw new BackupFailed($this->fails ?? 'The table “'.($table ?? $this->broken[0]).'” cannot be read');
        }
        file_put_contents($file, $table === null ? $this->sql : "INSERT INTO {$table};\n-- Dump completed");
    }

    public function tables(?string $database = null): array
    {
        return array_keys($this->rows);
    }

    public function rows(?string $database = null): array
    {
        return $this->rows;
    }

    public function tryOut(string $file): array
    {
        if (! $this->mayTry) {
            throw new CannotTry('The database user of EduTrust may not make a second database');
        }

        return file_get_contents($file) === $this->sql ? ($this->back ?? $this->rows) : [];
    }

    public function replaceWith(string $file): void
    {
        $sql = file_get_contents($file);
        $this->whileReplacing && ($this->whileReplacing)($sql);
        $this->replaced[] = $sql;
        $this->rows = $this->back ?? $this->rows;
    }
}
