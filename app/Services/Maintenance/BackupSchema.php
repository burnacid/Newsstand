<?php

namespace App\Services\Maintenance;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What a backup holds and in which order: the tables, parent tables before the tables that point at them, so a
 * restore can insert row by row with foreign keys switched on (PostgreSQL only lets superusers switch them off).
 *
 * Where tables point at each other (users.default_dashboard_id ↔ dashboards.user_id), a nullable column on one side
 * is "deferred": restored as null first and filled in once every table is back.
 */
class BackupSchema
{
    /** Short-lived or rebuilt data that a backup leaves out. "migrations" travels in the header instead. */
    public const SKIP = [
        'migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
    ];

    private Builder $schema;

    public function __construct(private Connection $connection)
    {
        $this->schema = $connection->getSchemaBuilder();
    }

    public static function for(?string $connection = null): self
    {
        return new self(DB::connection($connection));
    }

    /** @return list<string> */
    public function tables(): array
    {
        $current = $this->schema->getCurrentSchemaName();

        return array_values(collect($this->schema->getTables($current ?: null))
            ->map(fn (array $table): string => $table['name'])
            ->unique()
            ->reject(fn (string $name) => in_array($name, self::SKIP, true))
            ->sort()
            ->all());
    }

    /**
     * Tables in an order that keeps foreign keys satisfied, and the columns to fill in afterwards.
     *
     * @return array{order: list<string>, deferred: array<string, list<string>>}
     */
    public function plan(): array
    {
        $tables = $this->tables();

        // table → [column => referenced table], only between tables in the backup.
        $edges = [];
        foreach ($tables as $table) {
            $edges[$table] = [];
            foreach ($this->schema->getForeignKeys($table) as $key) {
                if (in_array($key['foreign_table'], $tables, true) && count($key['columns']) === 1) {
                    $edges[$table][$key['columns'][0]] = $key['foreign_table'];
                }
            }
        }

        $order = [];
        $deferred = [];

        while (count($order) < count($tables)) {
            $ready = array_values(array_filter($tables, fn (string $table) => ! in_array($table, $order, true)
                && collect($edges[$table])->every(fn (string $parent) => in_array($parent, $order, true))));

            if ($ready !== []) {
                array_push($order, ...$ready);

                continue;
            }

            // A cycle: defer one nullable column of a waiting table and try again.
            $broken = false;
            foreach (array_diff($tables, $order) as $table) {
                $nullable = collect($this->schema->getColumns($table))->where('nullable', true)->pluck('name');

                foreach ($edges[$table] as $column => $parent) {
                    if (! in_array($parent, $order, true) && $nullable->contains($column)) {
                        $deferred[$table][] = $column;
                        unset($edges[$table][$column]);
                        $broken = true;

                        break 2;
                    }
                }
            }

            if (! $broken) {
                throw new RuntimeException('Tables refer to each other through columns that must be filled: '.implode(', ', array_diff($tables, $order)));
            }
        }

        return ['order' => $order, 'deferred' => $deferred];
    }

    /**
     * Columns rows can be written to (generated columns, like PostgreSQL's search index, are left to the database).
     *
     * @return list<string>
     */
    public function writableColumns(string $table): array
    {
        return array_values(collect($this->schema->getColumns($table))
            ->reject(fn (array $column) => ! empty($column['generation']))
            ->map(fn (array $column): string => $column['name'])
            ->all());
    }

    /** @return list<string> */
    public function primaryKey(string $table): array
    {
        $primary = collect($this->schema->getIndexes($table))->firstWhere('primary', true);

        return $primary['columns'] ?? [];
    }

    /** Proves a backup and this server share APP_KEY (encrypted settings and two-factor secrets need it) without revealing it. */
    public static function keyCheck(): string
    {
        return substr(hash_hmac('sha256', 'newsstand-backup', (string) config('app.key')), 0, 16);
    }
}
