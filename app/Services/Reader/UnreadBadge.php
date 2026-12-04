<?php

namespace App\Services\Reader;

use App\Models\User;
use App\Services\Teams\FeedAccess;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The number on the browser tab and the installed app's icon. Each user picks what it counts
 * (Settings → Appearance): every unread story, only the important ones, or nothing.
 */
class UnreadBadge
{
    public const MODES = ['all', 'important', 'off'];

    public function __construct(private EntryQuery $entries) {}

    /** Null when the user turned the count off. */
    public function count(User $user): ?int
    {
        return match ($user->badge_count ?? 'all') {
            'off' => null,
            'important' => $this->important($user),
            default => $this->all($user),
        };
    }

    /** The same number as "All stories" in the sidebar. */
    private function all(User $user): int
    {
        $counts = $this->entries->unreadCounts($user);

        return $this->entries->unreadTotal($counts, $this->entries->unreadDuplicates($user), $counts->keys());
    }

    /** Unread stories a rule highlighted or a watchlist (yours or a team's) matched; muted ones don't count. */
    private function important(User $user): int
    {
        $rows = DB::table('entries')
            ->whereIn('entries.feed_id', FeedAccess::feedIds($user))
            ->where('entries.published_at', '>=', $this->entries->unreadCutoff())
            ->leftJoin('entry_user as eu', fn (JoinClause $j) => $j
                ->on('eu.entry_id', '=', 'entries.id')
                ->where('eu.user_id', $user->id))
            ->whereNull('eu.read_at')
            ->whereNull('eu.muted_at')
            ->where(fn (QueryBuilder $q) => $q
                ->whereNotNull('eu.highlight')
                ->orWhereIn('entries.id', $this->entries->watchlistEntryIds($user)))
            ->get(['entries.id', 'entries.url_hash']);

        // An article several feeds carry counts once, as in the sidebar.
        return $rows->map(fn ($row) => $row->url_hash ?? 'id:'.$row->id)->unique()->count();
    }
}
