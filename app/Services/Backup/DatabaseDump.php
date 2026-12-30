<?php

namespace App\Services\Backup;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The database written to one SQL file and read back from it, with the tools
 * that come with MySQL and MariaDB. The password goes to them in a file that
 * is removed straight after, never on the command line.
 */
class DatabaseDump
{
    /** Write the whole database, or one table of it, to $file. */
    public function write(string $file, ?string $table = null): void
    {
        $db = $this->connection();

        $this->run($db, $this->tool('mysqldump', 'mariadb-dump'), [
            // One moment of the database, without locking anybody out.
            '--single-transaction', '--quick', '--skip-lock-tables',
            '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4',
            '--result-file='.$file, $db['database'], ...($table === null ? [] : [$table]),
        ]);

        if (! $this->isWhole($file)) {
            throw new BackupFailed(__('The copy of the database stopped before the end.'));
        }
    }

    /**
     * Whether a dump goes to its end. mysqldump signs off when it reached it;
     * a disk that filled up or a lost connection leaves a file without.
     */
    public function isWhole(string $file): bool
    {
        return is_file($file) && str_contains($this->tail($file), 'Dump completed');
    }

    /**
     * What can still be read of a damaged database, each table in a file of
     * its own. A table that breaks off half way is kept as far as it goes.
     *
     * @return array{saved: list<string>, lost: list<string>}
     */
    public function rescue(string $folder): array
    {
        $saved = $lost = [];
        foreach ($this->tables() as $table) {
            $file = $folder.DIRECTORY_SEPARATOR.preg_replace('/[^\w-]/', '_', $table).'.sql';
            try {
                $this->write($file, $table);
                $saved[] = $table;
            } catch (\Throwable) {
                $lost[] = $table;
                if (is_file($file)) {
                    str_contains((string) file_get_contents($file, length: 5_000_000), 'INSERT INTO')
                        ? rename($file, substr($file, 0, -4).'.PART.sql')
                        : unlink($file);
                }
            }
        }

        return compact('saved', 'lost');
    }

    /** Put $file in the place of everything the school's own database holds. */
    public function replaceWith(string $file): void
    {
        // Tables made since the backup would stand in the way of the next update.
        Schema::dropAllTables();
        $this->load($file, $this->connection()['database']);
    }

    /**
     * Files of tables that MySQL no longer knows, as a crash leaves them. It
     * will not make a table while such a file is there.
     *
     * @param  list<string>  $tables  the tables about to be made
     * @return list<string> their addresses, where MySQL runs on this computer
     */
    public function leftovers(array $tables): array
    {
        return array_values(array_filter(array_map($this->fileOf(...), array_diff($tables, $this->tables())), 'is_file'));
    }

    /** What to do about them. */
    public static function moveAway(array $files): string
    {
        return __('MySQL still has a file of a table it no longer knows, and cannot make that table again while the file is there: :files. Stop MySQL, move the file to another folder (do not delete it), start MySQL, and put the backup back again.', ['files' => implode(', ', $files)]);
    }

    /** Where MySQL keeps a table: names with other characters are written in code. */
    private function fileOf(string $table): string
    {
        $written = fn (string $name) => preg_replace_callback('/[^\w$]/u', fn ($c) => sprintf('@%04x', mb_ord($c[0])), $name);

        return rtrim((string) DB::selectOne('SELECT @@datadir AS folder')->folder, '/\\').DIRECTORY_SEPARATOR
            .$written((string) $this->connection()['database']).DIRECTORY_SEPARATOR.$written($table).'.ibd';
    }

    /** Read $file into $database. */
    public function load(string $file, string $database): void
    {
        $db = $this->connection();
        $sql = fopen($file, 'rb');
        // MariaDB writes this line first since 2024. A program from before, such as
        // that of an older XAMPP, stops at it. The order below says the same.
        str_contains((string) fgets($sql), '/*M!999999') || rewind($sql);
        try {
            // The program obeys orders of its own in the file, such as "\! format",
            // and somebody may have changed the backup. "loose": one too old to
            // know the word (MariaDB before 2024) goes on without it.
            $this->run($db, $this->tool('mysql', 'mariadb'), ['--loose-sandbox', '--default-character-set=utf8mb4', $database], $sql);
        } catch (BackupFailed $e) {
            // "Tablespace for table '`edutrust`.`marks`' exists."
            throw preg_match('/ERROR 1813\b.*?`([^`]+)`\W*exists/s', $e->getMessage(), $m)
                ? new BackupFailed(self::moveAway([$this->fileOf($m[1])]), 0, $e) : $e;
        } finally {
            is_resource($sql) && fclose($sql);
        }
    }

    /**
     * The tables of a database, also the ones that cannot be read any more.
     *
     * @return list<string>
     */
    public function tables(?string $database = null): array
    {
        return array_column(DB::select(
            "SELECT table_name AS name FROM information_schema.tables WHERE table_schema = ? AND COALESCE(table_type, '') NOT LIKE '%VIEW' ORDER BY table_name",
            [$database ?? $this->connection()['database']],
        ), 'name');
    }

    /**
     * Rows in each table of a database.
     *
     * @return array<string, int>
     */
    public function rows(?string $database = null): array
    {
        $database ??= $this->connection()['database'];
        $rows = [];
        foreach ($this->tables($database) as $table) {
            try {
                $rows[$table] = (int) DB::selectOne('SELECT COUNT(*) AS n FROM '.$this->quoted($database).'.'.$this->quoted($table))->n;
            } catch (QueryException $e) {
                throw new BackupFailed(__('The table “:table” of the database cannot be read: :reason', ['table' => $table, 'reason' => Str::limit($e->getPrevious()?->getMessage() ?? '', 150)]), 0, $e);
            }
        }

        return $rows;
    }

    /**
     * Read $file into a database made for the purpose, count what came back,
     * and remove that database again. The school's own is not touched.
     *
     * @return array<string, int>
     *
     * @throws CannotTry when this computer does not allow a second database
     */
    public function tryOut(string $file): array
    {
        $trial = $this->trialName().Str::lower(Str::random(8));
        try {
            DB::statement('CREATE DATABASE '.$this->quoted($trial).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable) {
            throw new CannotTry(__('The database user of EduTrust may not make a second database, so this backup cannot be tried out here.'));
        }

        try {
            $this->load($file, $trial);

            return $this->rows($trial);
        } finally {
            DB::statement('DROP DATABASE IF EXISTS '.$this->quoted($trial));
        }
    }

    /**
     * Clean away what a run left that was killed half way: files holding the
     * password of the database, and databases made for a trial. Only while
     * no other run is going on.
     */
    public function sweep(): void
    {
        foreach ([...glob($this->scratch().'/my-*.cnf') ?: [], ...glob($this->scratch().'/my*.tmp') ?: []] as $left) {
            @unlink($left);
        }
        // Another school on the same MySQL may be trying one of its own.
        foreach (DB::select('SELECT schema_name AS name FROM information_schema.schemata') as $schema) {
            if (preg_match('/^'.preg_quote($this->trialName(), '/').'[a-z0-9]{8}$/i', $schema->name)) {
                DB::statement('DROP DATABASE IF EXISTS '.$this->quoted($schema->name));
            }
        }
    }

    /** 64 characters are what MySQL allows. */
    private function trialName(): string
    {
        return 'edutrust_restore_test_'.Str::limit((string) $this->connection()['database'], 32, '').'_';
    }

    /** @return array<string, mixed> */
    protected function connection(): array
    {
        $db = DB::connection()->getConfig();
        if (! in_array($db['driver'] ?? '', ['mysql', 'mariadb'], true)) {
            throw new BackupFailed(__('Backups are made for MySQL and MariaDB only.'));
        }

        return $db;
    }

    /** @param  resource|null  $input */
    private function run(array $db, string $tool, array $arguments, $input = null): void
    {
        $login = $this->scratch().DIRECTORY_SEPARATOR.'my-'.bin2hex(random_bytes(8)).'.cnf';
        touch($login);
        @chmod($login, 0600);
        $value = fn ($v) => '"'.str_replace('\\', '\\\\', (string) $v).'"';
        $lines = ['[client]', 'user='.$value($db['username'] ?? ''), 'password='.$value($db['password'] ?? '')];
        if (! empty($db['unix_socket'])) {
            $lines[] = 'socket='.$value($db['unix_socket']);
        } else {
            $lines[] = 'host='.$value($db['host'] ?? '127.0.0.1');
            $lines[] = 'port='.(int) ($db['port'] ?? 3306);
        }

        try {
            file_put_contents($login, implode("\n", $lines)."\n");
            $process = Process::timeout(60 * (int) config('backup.timeout_minutes', 60));
            if ($input) {
                $process = $process->input($input);
            }
            $result = $process->run([$tool, '--defaults-extra-file='.$login, ...$arguments]);
        } finally {
            @unlink($login);
        }

        if (! $result->successful()) {
            throw new BackupFailed(__('The database tool answered: :answer', ['answer' => Str::limit(trim($result->errorOutput()) ?: 'exit '.$result->exitCode(), 300)]));
        }
    }

    /** The program that comes with the database, wherever this computer has it. */
    protected function tool(string ...$names): string
    {
        $folders = array_filter([
            config('backup.mysql_bin'),
            // XAMPP: php\php.exe or apache\bin\httpd.exe beside mysql\bin.
            dirname(PHP_BINARY, 2).'/mysql/bin',
            dirname(PHP_BINARY, 3).'/mysql/bin',
            PHP_OS_FAMILY === 'Windows' ? 'C:/xampp/mysql/bin' : null,
        ]);
        $end = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';

        foreach ($folders as $folder) {
            foreach ($names as $name) {
                if (@is_file($path = rtrim($folder, '/\\').DIRECTORY_SEPARATOR.$name.$end)) {
                    return $path;
                }
            }
        }
        foreach ($names as $name) {
            if ($path = (new ExecutableFinder)->find($name)) {
                return $path;
            }
        }

        throw new BackupFailed(__('The program :name, which comes with MySQL, was not found on this computer. Put the folder it is in as MYSQL_BIN in the .env file.', ['name' => $names[0]]));
    }

    private function scratch(): string
    {
        $folder = storage_path('app/tmp');
        is_dir($folder) || @mkdir($folder, 0775, true);

        return $folder;
    }

    private function tail(string $file): string
    {
        $handle = fopen($file, 'rb');
        fseek($handle, -min(400, filesize($file)), SEEK_END);
        $tail = (string) fread($handle, 400);
        fclose($handle);

        return $tail;
    }

    private function quoted(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
