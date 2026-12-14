<?php

namespace App\Services\Dashboards;

use App\Models\Cve;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\Entry;
use App\Models\User;
use App\Services\Reader\EntryQuery;
use App\Services\Reader\TopStories;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves what a widget shows. Content is scoped to whoever the dashboard belongs to,
 * so members see it without subscribing:
 *   - personal dashboard: the OWNER's feeds, folders, tags, stars and watchlist;
 *   - team dashboard: the TEAM's feeds, folders, tags and watchlist (no stars).
 * Read state comes from the VIEWER (null on public links).
 */
class WidgetContent
{
    public function __construct(
        private EntryQuery $query,
        private TopStories $top,
    ) {}

    /**
     * @param  bool  $unreadOnly  hide stories the viewer has read (ignored without a viewer)
     * @param  list<int>  $keep  stories to show anyway (opened during this visit)
     * @return Collection<int, Entry>|Collection<int, Cve>
     */
    public function for(DashboardWidget $widget, ?User $viewer, bool $unreadOnly = false, array $keep = []): Collection
    {
        $dashboard = $widget->dashboard;
        $unreadOnly = $unreadOnly && $viewer !== null;

        if ($widget->type === 'cves') {
            return $this->cves($widget, $dashboard);
        }

        if ($widget->type === 'top') {
            // Rank first, then drop what the viewer read, so the order stays meaningful.
            $limit = $unreadOnly ? 50 : $widget->limit();
            $owner = $this->personalOwner($dashboard);
            $scoped = $widget->sources() !== [];
            $entries = match (true) {
                $dashboard->isTeamDashboard() => $this->top->forFeeds($this->widgetFeedIds($widget, $dashboard), $limit),
                $owner !== null => $this->top->for($owner, $limit, $scoped ? $this->widgetFeedIds($widget, $dashboard) : null),
                default => collect(),
            };
        } else {
            $query = $this->entries($widget, $dashboard);

            if ($query && $unreadOnly) {
                $query->where(fn (Builder $q) => $q
                    ->whereNotExists($this->readBy($viewer))
                    ->when($keep !== [], fn (Builder $q) => $q->orWhereIn('entries.id', $keep)));
            }

            $entries = $query?->limit($widget->limit())->get() ?? collect();
        }

        $entries = $this->withViewerState($entries, $viewer);

        if ($unreadOnly && $widget->type === 'top') {
            $entries = $entries->filter(fn (Entry $e) => ! $e->isRead() || in_array($e->id, $keep, true))
                ->take($widget->limit())->values();
        }

        return $entries;
    }

    /**
     * Whether a story may be opened from this dashboard: it's from one of the dashboard's
     * feeds, or a tag widget (or, on personal dashboards, a starred widget) includes it.
     */
    public function canShow(Dashboard $dashboard, int $entryId): bool
    {
        $fromFeeds = DB::table('entries')->where('id', $entryId)
            ->whereIn('feed_id', $this->feedIds($dashboard))->exists();

        if ($fromFeeds) {
            return true;
        }

        $owner = $this->personalOwner($dashboard);

        foreach ($dashboard->widgets as $widget) {
            $visible = match ($widget->type) {
                'tag' => (bool) $this->taggedEntryIds($dashboard, (int) ($widget->config['tag_id'] ?? 0))?->where('entry_tag.entry_id', $entryId)->exists(),
                'starred' => $owner !== null && DB::table('entry_user')->where('user_id', $owner->id)->where('entry_id', $entryId)->whereNotNull('starred_at')->exists(),
                default => false,
            };

            if ($visible) {
                return true;
            }
        }

        return false;
    }

    /** Feed ids the dashboard draws from (subquery), optionally within one folder. */
    public function feedIds(Dashboard $dashboard, ?int $folderId = null): QueryBuilder
    {
        if ($dashboard->isTeamDashboard()) {
            return DB::table('subscriptions')->select('feed_id')->where('team_id', $dashboard->team_id)
                ->when($folderId !== null, fn (QueryBuilder $q) => $q->where('folder_id', $folderId));
        }

        $owner = $this->personalOwner($dashboard);

        // A personal dashboard without an owner can't exist (it's removed with the owner); show nothing.
        return $owner ? $this->query->subscribedFeedIds($owner, $folderId) : DB::table('subscriptions')->select('feed_id')->whereRaw('1 = 0');
    }

    /**
     * Feed ids a widget draws from (subquery): the dashboard's feeds, narrowed to the widget's
     * sources when it has any: "folder:ID", "team:ID" (a team the owner is in; personal dashboards)
     * or "personal" (the owner's own subscriptions). Several sources combine.
     */
    public function widgetFeedIds(DashboardWidget $widget, Dashboard $dashboard): QueryBuilder
    {
        $sources = $widget->sources();

        if ($sources === []) {
            return $this->feedIds($dashboard);
        }

        $folders = $teams = [];
        $personal = false;

        foreach ($sources as $source) {
            [$kind, $id] = array_pad(explode(':', $source, 2), 2, '');
            match ($kind) {
                'folder' => $folders[] = (int) $id,
                'team' => $teams[] = (int) $id,
                'personal' => $personal = true,
                default => null,
            };
        }

        $owner = $this->personalOwner($dashboard);

        if ($owner === null) {
            // A team dashboard only offers the team's own folders.
            $teams = [];
            $personal = false;
        }

        // Narrow the dashboard's own feeds, so a source the owner lost access to shows nothing.
        return $this->feedIds($dashboard)->where(fn (QueryBuilder $q) => $q
            ->whereRaw('1 = 0')
            ->when($folders !== [], fn (QueryBuilder $q) => $q->orWhereIn('folder_id', $folders))
            ->when($teams !== [], fn (QueryBuilder $q) => $q->orWhereIn('team_id', $teams))
            ->when($personal, fn (QueryBuilder $q) => $q->orWhere('user_id', $owner?->id)));
    }

    /**
     * Stories with a tag (subquery): one of the team's tags on a team dashboard, one of the
     * owner's own tags on a personal one. Null when the tag doesn't belong there.
     */
    private function taggedEntryIds(Dashboard $dashboard, int $tagId): ?QueryBuilder
    {
        $tags = DB::table('tags')->select('id')->where('id', $tagId);

        if ($dashboard->isTeamDashboard()) {
            $tags->where('team_id', $dashboard->team_id);
        } elseif ($owner = $this->personalOwner($dashboard)) {
            $tags->where('user_id', $owner->id);
        } else {
            return null;
        }

        return DB::table('entry_tag')->select('entry_tag.entry_id')->whereIn('entry_tag.tag_id', $tags);
    }

    private function personalOwner(Dashboard $dashboard): ?User
    {
        return $dashboard->isTeamDashboard() ? null : $dashboard->owner;
    }

    /** @return Builder<Entry>|null */
    private function entries(DashboardWidget $widget, Dashboard $dashboard): ?Builder
    {
        $config = $widget->config;
        $owner = $this->personalOwner($dashboard);
        $query = Entry::query()
            ->select('entries.*')
            ->with('feed:id,title,url,site_url')
            ->orderByDesc('entries.published_at')
            ->orderByDesc('entries.id');

        $feeds = $this->widgetFeedIds($widget, $dashboard);

        switch ($widget->type) {
            case 'feed':
                $query->whereIn('entries.feed_id', $feeds)->where('entries.feed_id', (int) ($config['feed_id'] ?? 0));
                break;
            case 'folder':
                $query->whereIn('entries.feed_id', $this->feedIds($dashboard, (int) ($config['folder_id'] ?? 0)));
                break;
            case 'search':
                if (trim((string) ($config['query'] ?? '')) === '') {
                    return null;
                }
                $query->whereIn('entries.feed_id', $feeds);
                $this->query->applySearch($query, trim((string) $config['query']));
                break;
            case 'watchlist':
                $query->whereIn('entries.feed_id', $feeds)->whereIn('entries.id', $this->watchlistEntryIds($dashboard));
                break;
            case 'tag':
                $tagged = $this->taggedEntryIds($dashboard, (int) ($config['tag_id'] ?? 0));
                if ($tagged === null) {
                    return null;
                }
                $query->whereIn('entries.id', $tagged);
                break;
            case 'starred':
                if ($owner === null) {
                    return null;
                }
                $query->whereIn('entries.id', DB::table('entry_user')->select('entry_id')->where('user_id', $owner->id)->whereNotNull('starred_at'));
                break;
            default:
                return null;
        }

        // An article that several of these feeds carry is shown once.
        return match ($widget->type) {
            'feed' => $this->query->withoutCopiesIn($query, null),
            'folder' => $this->query->withoutCopiesIn($query, $this->feedIds($dashboard, (int) ($config['folder_id'] ?? 0))),
            'search', 'watchlist' => $this->query->withoutCopiesIn($query, $this->widgetFeedIds($widget, $dashboard)),
            default => $query,
        };
    }

    private function watchlistEntryIds(Dashboard $dashboard): QueryBuilder
    {
        if (! $dashboard->isTeamDashboard()) {
            $owner = $this->personalOwner($dashboard);

            return $owner ? $this->query->watchlistEntryIds($owner) : DB::table('watchlist_hits')->select('entry_id')->whereRaw('1 = 0');
        }

        return DB::table('watchlist_hits')
            ->select('watchlist_hits.entry_id')
            ->join('watchlist_items', 'watchlist_items.id', '=', 'watchlist_hits.watchlist_item_id')
            ->where('watchlist_items.team_id', $dashboard->team_id);
    }

    /** @return Collection<int, Cve> */
    private function cves(DashboardWidget $widget, Dashboard $dashboard): Collection
    {
        $filter = (string) ($widget->config['filter'] ?? 'kev');
        $limit = $widget->limit();
        $mentions = DB::table('cve_entry')
            ->join('entries', 'entries.id', '=', 'cve_entry.entry_id')
            ->whereIn('entries.feed_id', $this->widgetFeedIds($widget, $dashboard))
            ->where('entries.published_at', '>=', now()->subDays($widget->days()))
            ->groupBy('cve_entry.cve_id')
            ->selectRaw('cve_entry.cve_id, count(*) as stories, max(entries.published_at) as last_mentioned_at');

        return Cve::query()
            ->joinSub($mentions, 'm', 'm.cve_id', '=', 'cves.id')
            ->when($filter === 'kev', fn ($q) => $q->where('in_kev', true))
            ->when($filter === 'critical', fn ($q) => $q->where('cvss_score', '>=', 9))
            ->orderByDesc('in_kev')
            ->orderByRaw('cvss_score is null, cvss_score desc')
            ->orderByDesc('m.last_mentioned_at')
            ->limit($limit)
            ->get(['cves.*', 'm.stories', 'm.last_mentioned_at']);
    }

    /** Correlated "the viewer read this story" (NOT EXISTS stays fast with a long read history). */
    private function readBy(User $viewer): QueryBuilder
    {
        return DB::table('entry_user')->selectRaw('1')
            ->whereColumn('entry_user.entry_id', 'entries.id')
            ->where('entry_user.user_id', $viewer->id)
            ->whereNotNull('entry_user.read_at');
    }

    /**
     * @param  Collection<int, Entry>  $entries
     * @return Collection<int, Entry>
     */
    private function withViewerState(Collection $entries, ?User $viewer): Collection
    {
        $read = $viewer && $entries->isNotEmpty()
            ? DB::table('entry_user')->where('user_id', $viewer->id)->whereIn('entry_id', $entries->pluck('id'))
                ->whereNotNull('read_at')->pluck('entry_id')->flip()
            : collect();

        return $entries->each(fn (Entry $e) => $e->setAttribute('read_at', $read->has($e->id) ? now() : null));
    }
}
