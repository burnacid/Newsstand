<?php

namespace App\Services\Maintenance;

use App\Models\Setting;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Writes the database to one gzip-compressed file of JSON lines. The format doesn't depend on the database, so a
 * backup restores into PostgreSQL, MySQL/MariaDB or SQLite (also a different one than it came from):
 *
 *   {"newsstand_backup": 1, "version": …, "migrations": [...], "order": [...], "deferred": {...}, ...}   header
 *   {"table": "users", "columns": ["id", "name", ...]}                                                  per table
 *   [1, "Ada", ...]                                                                                      per row
 *   {"end": true, "counts": {"users": 3, ...}}                                                         trailer
 *
 * Files are written under a temporary name and renamed when complete: a half-written backup never looks finished.
 */
class DatabaseBackup
{
    public const FORMAT = 1;

    public const EXTENSION = '.ndjson.gz';

    private const CHUNK = 1000;

    public static function directory(): string
    {
        return storage_path('app/backups');
    }

    /**
     * @param  string|null  $path  a file, a folder, or null for storage/app/backups
     * @return array{path: string, bytes: int, rows: int, counts: array<string, int>}
     */
    public function write(?string $path = null, ?string $connection = null): array
    {
        $db = DB::connection($connection);
        $file = $this->target($path);
        $partial = $file.'.partial';

        File::ensureDirectoryExists(dirname($file));
        $gz = gzopen($partial, 'wb6');

        if ($gz === false) {
            throw new RuntimeException("Can't write {$partial}.");
        }

        try {
            $schema = new BackupSchema($db);
            $plan = $schema->plan();

            $this->line($gz, [
                'newsstand_backup' => self::FORMAT,
                'version' => config('newsstand.version'),
                'created_at' => now()->toIso8601String(),
                'driver' => $db->getDriverName(),
                'key_check' => BackupSchema::keyCheck(),
                'migrations' => $db->table('migrations')->orderBy('id')->pluck('migration')->all(),
                'order' => $plan['order'],
                'deferred' => (object) $plan['deferred'],
            ]);

            $counts = [];
            foreach ($plan['order'] as $table) {
                $counts[$table] = $this->table($gz, $db, $schema, $table);
            }

            $this->line($gz, ['end' => true, 'counts' => (object) $counts]);
        } catch (\Throwable $e) {
            gzclose($gz);
            @unlink($partial);

            throw $e;
        }

        gzclose($gz);
        rename($partial, $file);

        $result = ['path' => $file, 'bytes' => (int) filesize($file), 'rows' => array_sum($counts), 'counts' => $counts];

        if ($connection === null) {
            Setting::set('backup.last', ['at' => now()->toIso8601String(), 'file' => basename($file), 'bytes' => $result['bytes'], 'rows' => $result['rows']]);
        }

        return $result;
    }

    /**
     * Delete all but the newest $keep backups in the folder.
     *
     * @return list<string> the deleted files
     */
    public static function prune(int $keep, ?string $directory = null): array
    {
        $files = collect(File::glob(($directory ?? self::directory()).'/newsstand-*'.self::EXTENSION))
            ->map(fn (string $file): string => $file)
            ->sortDesc() // names start with the date and time
            ->values();

        $old = array_values($files->slice(max(1, $keep))->all());
        File::delete($old);

        return $old;
    }

    /** @param resource $gz */
    private function table($gz, Connection $db, BackupSchema $schema, string $table): int
    {
        $columns = $schema->writableColumns($table);
        $this->line($gz, ['table' => $table, 'columns' => $columns]);

        $key = $schema->primaryKey($table);
        $query = $db->table($table)->select($columns);

        if ($key === ['id']) {
            $rows = $query->lazyById(self::CHUNK);
        } else {
            // Pivot tables: page through in a stable order (the key, or every column when there is none).
            foreach ($key !== [] ? $key : $columns as $column) {
                $query->orderBy($column);
            }

            $rows = $query->lazy(self::CHUNK);
        }

        $count = 0;
        foreach ($rows as $row) {
            $row = (array) $row;
            $this->line($gz, array_map(fn (string $column) => $row[$column] ?? null, $columns));
            $count++;
        }

        return $count;
    }

    /**
     * @param  resource  $gz
     * @param  array<mixed>|object  $data
     */
    private function line($gz, array|object $data): void
    {
        gzwrite($gz, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n");
    }

    private function target(?string $path): string
    {
        $name = 'newsstand-'.now()->format('Y-m-d-His').self::EXTENSION;

        if ($path === null || $path === '') {
            return self::directory().DIRECTORY_SEPARATOR.$name;
        }

        return is_dir($path) || str_ends_with($path, '/') || str_ends_with($path, '\\')
            ? rtrim($path, '/\\').DIRECTORY_SEPARATOR.$name
            : $path;
    }
}
