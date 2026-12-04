<?php

namespace App\Services\Maintenance;

use App\Models\Entry;
use App\Models\Feed;
use App\Models\StorageSnapshot;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * How big the database is and where the space goes, for Administration → Health.
 * Sizes come from the database itself; where it can't tell (SQLite without dbstat, missing
 * privileges) they are null and the page falls back to row counts.
 */
class DatabaseStats
{
    /** Total size in bytes, or null when the database won't say. */
    public function size(): ?int
    {
        try {
            $size = match (DB::getDriverName()) {
                'pgsql' => DB::scalar('select pg_database_size(current_database())'),
                'mysql', 'mariadb' => DB::scalar('select sum(data_length + index_length) from information_schema.tables where table_schema = database()'),
                'sqlite' => DB::scalar('select page_count * page_size from pragma_page_count(), pragma_page_size()'),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }

        return is_numeric($size) ? (int) $size : null;
    }

    /**
     * The largest tables, with their size in bytes (null when unknown).
     *
     * @return Collection<int, array{name: string, bytes: int|null}>
     */
    public function tables(int $limit = 8): Collection
    {
        try {
            $tables = collect(Schema::getTables());
        } catch (Throwable) {
            return collect();
        }

        return $tables
            ->map(fn (array $table) => ['name' => (string) $table['name'], 'bytes' => isset($table['size']) ? (int) $table['size'] : null])
            ->sortByDesc('bytes')
            ->take($limit)
            ->values();
    }

    /**
     * Feeds holding the most stories: the ones to look at when the database grows fast.
     *
     * @return Collection<int, Feed>
     */
    public function biggestFeeds(int $limit = 10): Collection
    {
        $counts = Entry::query()
            ->selectRaw('feed_id, count(*) as stories')
            ->groupBy('feed_id')
            ->orderByDesc('stories')
            ->limit($limit)
            ->toBase()
            ->pluck('stories', 'feed_id');

        $feeds = Feed::whereKey($counts->keys())->get()->keyBy('id');

        return $counts
            ->map(fn ($stories, $id) => $feeds->get($id)?->setAttribute('stories_count', (int) $stories))
            ->filter()
            ->values();
    }

    /** Record today's size (once a day; a second run updates the row). */
    public function snapshot(): StorageSnapshot
    {
        // whereDate: SQLite keeps the date cast as "Y-m-d 00:00:00", so compare on the date part.
        $snapshot = StorageSnapshot::whereDate('date', now()->toDateString())->first() ?? new StorageSnapshot(['date' => now()->toDateString()]);

        $snapshot->fill([
            'database_bytes' => $this->size(),
            'entries' => Entry::count(),
            'entry_states' => DB::table('entry_user')->count(),
        ])->save();

        return $snapshot;
    }

    /**
     * Daily snapshots for the chart, oldest first.
     *
     * @return Collection<int, StorageSnapshot>
     */
    public function history(int $days = 90): Collection
    {
        return StorageSnapshot::where('date', '>=', now()->subDays($days)->toDateString())->orderBy('date')->get();
    }

    /**
     * Average growth per day over the history, in bytes (or stories when sizes are unknown).
     *
     * @param  Collection<int, StorageSnapshot>  $history
     * @return array{bytes: float|null, entries: float}|null
     */
    public function growthPerDay(Collection $history): ?array
    {
        $first = $history->first();
        $last = $history->last();

        if (! $first || ! $last || $first->is($last)) {
            return null;
        }

        $days = max(1, $first->date->diffInDays($last->date));

        return [
            'bytes' => $first->database_bytes !== null && $last->database_bytes !== null
                ? ($last->database_bytes - $first->database_bytes) / $days
                : null,
            'entries' => ($last->entries - $first->entries) / $days,
        ];
    }
}
