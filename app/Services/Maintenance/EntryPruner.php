<?php

namespace App\Services\Maintenance;

use App\Models\Alert;
use App\Models\Entry;
use App\Models\Setting;
use App\Models\StoryCluster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Deletes old stories nobody kept. Kept: starred, saved for later, tagged (personal or team) or with a note.
 */
class EntryPruner
{
    /** Admins set this under Administration → Settings; NEWSSTAND_RETENTION_DAYS is the default. */
    public static function retentionDays(): int
    {
        return max(1, (int) Setting::get('retention_days', config('newsstand.retention_days')));
    }

    /** @return Builder<Entry> */
    public function prunable(?int $days = null): Builder
    {
        return $this->old($days)
            ->whereDoesntHave('users', fn ($q) => $q->whereNotNull('starred_at')->orWhereNotNull('read_later_at'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('entry_tag')->whereColumn('entry_tag.entry_id', 'entries.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('entry_notes')->whereColumn('entry_notes.entry_id', 'entries.id'));
    }

    /**
     * Delete in small chunks so the cascades into the pivot tables stay short, and remember the result
     * for the Health page.
     *
     * @return array{at: string, days: int, deleted: int, kept: int, clusters: int}
     */
    public function prune(): array
    {
        $days = self::retentionDays();
        $deleted = 0;

        while (($ids = $this->prunable($days)->orderBy('id')->limit(1000)->pluck('id'))->isNotEmpty()) {
            $deleted += Entry::whereKey($ids)->delete();
        }

        $result = [
            'at' => now()->toIso8601String(),
            'days' => $days,
            'deleted' => $deleted,
            // Everything still older than the limit was kept on purpose.
            'kept' => $this->old($days)->count(),
            'clusters' => StoryCluster::doesntHave('entries')->delete(),
        ];

        Alert::where('created_at', '<', now()->subDays(90))->delete(); // alert history

        Setting::set('prune.last_run', $result);

        return $result;
    }

    /** @return array{at: Carbon, days: int, deleted: int, kept: int, clusters: int}|null */
    public static function lastRun(): ?array
    {
        $run = Setting::get('prune.last_run');

        if (! is_array($run) || ! isset($run['at'])) {
            return null;
        }

        return [
            'at' => Carbon::parse($run['at']),
            'days' => (int) ($run['days'] ?? 0),
            'deleted' => (int) ($run['deleted'] ?? 0),
            'kept' => (int) ($run['kept'] ?? 0),
            'clusters' => (int) ($run['clusters'] ?? 0),
        ];
    }

    /** @return Builder<Entry> */
    private function old(?int $days): Builder
    {
        return Entry::query()->where('published_at', '<', now()->subDays($days ?? self::retentionDays()));
    }
}
