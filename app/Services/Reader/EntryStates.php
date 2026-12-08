<?php

namespace App\Services\Reader;

use App\Models\Entry;
use App\Models\User;
use App\Services\Teams\FeedAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Writes a user's per-entry state: read, starred, saved for later. */
class EntryStates
{
    /**
     * Copies of the same article in the user's other feeds (same normalized link) follow
     * along, because the reader shows only one of them (EntryQuery::withoutDuplicates).
     *
     * @param  list<int>  $entryIds
     */
    public function markRead(User $user, array $entryIds, bool $read = true): void
    {
        $this->set($user, $this->withCopies($user, $entryIds), 'read_at', $read);
    }

    /**
     * @param  list<int>  $entryIds
     * @return list<int>
     */
    private function withCopies(User $user, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $copies = DB::table('entries')
            ->whereIn('url_hash', DB::table('entries')->select('url_hash')->whereIn('id', $entryIds)->whereNotNull('url_hash'))
            ->whereIn('feed_id', FeedAccess::feedIds($user))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique([...$entryIds, ...$copies]));
    }

    public function toggleStar(User $user, Entry $entry): bool
    {
        $this->set($user, [$entry->id], 'starred_at', $starred = ! $entry->isStarred());

        return $starred;
    }

    public function toggleLater(User $user, Entry $entry): bool
    {
        $this->set($user, [$entry->id], 'read_later_at', $later = ! $entry->isSavedForLater());

        return $later;
    }

    /**
     * Mark every unread entry matched by a reader query as read.
     *
     * @param  Builder<Entry>  $query  from EntryQuery::for()
     * @return int number of entries marked
     */
    public function markAllRead(User $user, Builder $query): int
    {
        $ids = (clone $query)
            ->whereNull('eu.read_at')
            ->reorder()
            ->pluck('entries.id')
            ->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            $this->markRead($user, $chunk);
        }

        return count($ids);
    }

    /**
     * Set several state columns at once (used by rules). Existing values for
     * other columns are left alone.
     *
     * @param  array<string, mixed>  $values  e.g. ['highlight' => 'red', 'starred_at' => now()]
     */
    public function setColumns(User $user, int $entryId, array $values): void
    {
        $this->setColumnsFor([$user->id], $entryId, $values);
    }

    /**
     * The same as setColumns() for several users in one query.
     *
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $values
     */
    public function setColumnsFor(array $userIds, int $entryId, array $values): void
    {
        $allowed = array_intersect_key($values, array_flip(['read_at', 'starred_at', 'read_later_at', 'highlight', 'muted_at']));

        if ($allowed === [] || $userIds === []) {
            return;
        }

        $now = now();
        $rows = array_map(fn (int $id) => ['user_id' => $id, 'entry_id' => $entryId, ...$allowed, 'created_at' => $now, 'updated_at' => $now], $userIds);

        DB::table('entry_user')->upsert($rows, ['user_id', 'entry_id'], [...array_keys($allowed), 'updated_at']);
    }

    /** Clear rule highlight and mute for an entry. */
    public function clearRuleEffects(User $user, int $entryId): void
    {
        DB::table('entry_user')->where('user_id', $user->id)->where('entry_id', $entryId)
            ->update(['highlight' => null, 'muted_at' => null, 'updated_at' => now()]);
    }

    /** @param list<int> $entryIds */
    private function set(User $user, array $entryIds, string $column, bool $on): void
    {
        if ($entryIds === []) {
            return;
        }

        $now = now();

        DB::table('entry_user')->upsert(
            array_map(fn (int $id) => [
                'user_id' => $user->id,
                'entry_id' => $id,
                $column => $on ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $entryIds),
            ['user_id', 'entry_id'],
            [$column, 'updated_at'],
        );
    }
}
