<?php

namespace App\Services\Maintenance;

use App\Models\Setting;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reads a DatabaseBackup file back into an empty database.
 *
 * The database gets exactly the migrations the backup was made with, then the rows, in one transaction. Newer
 * migrations (when the backup is older than this install) run afterwards as usual: `php artisan migrate`, which the
 * Docker image does on start. A backup made by a newer Newsstand is refused: upgrade first.
 */
class DatabaseRestore
{
    private const CHUNK_VALUES = 900; // values per insert; SQLite and others limit bound parameters

    /**
     * The backup's header, or an exception when the file isn't a Newsstand backup.
     *
     * @return array{newsstand_backup: int, version: string, created_at: string, driver: string, key_check: string, migrations: list<string>, order: list<string>, deferred: array<string, list<string>>}
     */
    public function header(string $path): array
    {
        $gz = $this->open($path);
        $first = gzgets($gz);
        gzclose($gz);

        $header = is_string($first) ? json_decode($first, true) : null;

        if (! is_array($header) || ($header['newsstand_backup'] ?? null) === null) {
            throw new RuntimeException("{$path} is not a Newsstand backup.");
        }

        if ((int) $header['newsstand_backup'] > DatabaseBackup::FORMAT) {
            throw new RuntimeException("This backup was made by a newer Newsstand ({$header['version']}). Upgrade this install first.");
        }

        $strings = fn (mixed $list): array => array_values(array_filter((array) $list, 'is_string'));

        return [
            'newsstand_backup' => (int) $header['newsstand_backup'],
            'version' => (string) ($header['version'] ?? '?'),
            'created_at' => (string) ($header['created_at'] ?? ''),
            'driver' => (string) ($header['driver'] ?? '?'),
            'key_check' => (string) ($header['key_check'] ?? ''),
            'migrations' => $strings($header['migrations'] ?? []),
            'order' => $strings($header['order'] ?? []),
            'deferred' => collect((array) ($header['deferred'] ?? []))->map($strings)->all(),
        ];
    }

    /**
     * Why the backup can't be restored into this database as it is (empty when it can).
     *
     * @param  array{migrations: list<string>, version: string}  $header
     * @return list<string>
     */
    public function problems(array $header, ?string $connection = null): array
    {
        $db = DB::connection($connection);
        $problems = [];

        $known = collect(glob(database_path('migrations/*.php')) ?: [])->map(fn (string $file) => basename($file, '.php'));
        $unknown = collect($header['migrations'])->diff($known);
        if ($unknown->isNotEmpty()) {
            $problems[] = "The backup was made by a newer Newsstand ({$header['version']}): it has migrations this install doesn’t know ({$unknown->first()}…). Upgrade first.";
        }

        if ($db->getSchemaBuilder()->hasTable('migrations')) {
            if ($db->table('migrations')->whereNotIn('migration', $header['migrations'])->exists()) {
                $problems[] = 'This database is on a newer schema than the backup. Restore into an empty database (--wipe).';
            }

            $filled = collect((new BackupSchema($db))->tables())->first(fn (string $table) => $db->table($table)->exists());
            if ($filled !== null) {
                $problems[] = "This database isn’t empty (table {$filled} has rows). Restore into an empty database (--wipe).";
            }
        }

        return $problems;
    }

    /**
     * Restore the backup. Call problems() first: this refuses the same things.
     *
     * @param  (callable(string, int): void)|null  $progress  called after each table with its name and row count
     * @return array<string, int> rows per table
     */
    public function restore(string $path, ?string $connection = null, ?callable $progress = null): array
    {
        $header = $this->header($path);

        if ($problems = $this->problems($header, $connection)) {
            throw new RuntimeException($problems[0]);
        }

        $db = DB::connection($connection);
        $this->migrate($header['migrations'], $db);

        $counts = $db->transaction(function () use ($db, $path, $header, $progress) {
            $counts = $this->rows($db, $path, $header['deferred'], $progress);
            $this->resetSequences($db, array_keys($counts));

            return $counts;
        });

        if ($connection === null) {
            Setting::flushCache();
        }

        return $counts;
    }

    /** @param list<string> $migrations */
    private function migrate(array $migrations, Connection $db): void
    {
        $ran = $db->getSchemaBuilder()->hasTable('migrations') ? $db->table('migrations')->pluck('migration')->all() : [];
        $missing = array_values(array_diff($migrations, $ran));

        if ($missing === []) {
            return;
        }

        Artisan::call('migrate', [
            '--database' => $db->getName(),
            '--path' => array_map(fn (string $name) => database_path("migrations/{$name}.php"), $missing),
            '--realpath' => true,
            '--force' => true,
        ]);
    }

    /**
     * @param  array<string, list<string>>  $deferred
     * @return array<string, int>
     */
    private function rows(Connection $db, string $path, array $deferred, ?callable $progress): array
    {
        $schema = new BackupSchema($db);
        $gz = $this->open($path);
        gzgets($gz); // header

        $counts = [];
        $later = []; // table → [id → [column → value]] for deferred columns
        $table = null;
        $columns = [];
        $keep = [];
        $batch = [];
        $expected = null;

        while (($line = gzgets($gz)) !== false) {
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if (isset($data['end'])) {
                $expected = (array) $data['counts'];

                break;
            }

            if (isset($data['table'])) {
                $this->insert($db, $table, $batch);
                $batch = [];
                if ($table !== null && $progress) {
                    $progress($table, $counts[$table]);
                }

                $table = $data['table'];
                $columns = $data['columns'];
                $keep = array_values(array_intersect($columns, $schema->writableColumns($table)));
                $counts[$table] = 0;

                continue;
            }

            $row = array_combine($columns, $data);

            foreach ($deferred[$table] ?? [] as $column) {
                if (($row[$column] ?? null) !== null) {
                    $later[$table][$row['id']][$column] = $row[$column];
                    $row[$column] = null;
                }
            }

            $batch[] = array_intersect_key($row, array_flip($keep));
            $counts[$table]++;

            if (count($batch) * max(1, count($keep)) >= self::CHUNK_VALUES) {
                $this->insert($db, $table, $batch);
                $batch = [];
            }
        }

        $this->insert($db, $table, $batch);
        if ($table !== null && $progress) {
            $progress($table, $counts[$table]);
        }
        gzclose($gz);

        if ($expected === null) {
            throw new RuntimeException('The backup file is incomplete (no end marker). Nothing was restored.');
        }

        foreach ($later as $name => $rows) {
            foreach ($rows as $id => $values) {
                $db->table($name)->where('id', $id)->update($values);
            }
        }

        foreach ($expected as $name => $count) {
            if (($counts[$name] ?? 0) !== (int) $count) {
                throw new RuntimeException("Table {$name}: expected {$count} rows, read ".($counts[$name] ?? 0).'. Nothing was restored.');
            }
        }

        return $counts;
    }

    /** @param list<array<string, mixed>> $rows */
    private function insert(Connection $db, ?string $table, array $rows): void
    {
        if ($table !== null && $rows !== []) {
            $db->table($table)->insert($rows);
        }
    }

    /**
     * Rows came back with their ids; PostgreSQL's id sequences don't notice and would hand out taken ids.
     *
     * @param  list<string>  $tables
     */
    private function resetSequences(Connection $db, array $tables): void
    {
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($tables as $table) {
            if (! $db->getSchemaBuilder()->hasColumn($table, 'id')) {
                continue;
            }

            $quoted = $db->getQueryGrammar()->wrapTable($table);
            $db->statement("select setval(pg_get_serial_sequence(?, 'id'), coalesce(max(id), 1), max(id) is not null) from {$quoted} where pg_get_serial_sequence(?, 'id') is not null", [$table, $table]);
        }
    }

    /** @return resource */
    private function open(string $path)
    {
        $gz = is_file($path) ? gzopen($path, 'rb') : false;

        if ($gz === false) {
            throw new RuntimeException("Can't read {$path}.");
        }

        return $gz;
    }
}
