<?php

namespace App\Services\Dashboards;

use App\Models\Cve;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\Entry;
use App\Models\EntryNote;
use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\Reader\EntryQuery;
use App\Services\Reader\TopStories;
use App\Services\Teams\FeedAccess;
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
     * @return Collection<int, mixed> stories (Entry), CVEs (Cve), notes (EntryNote) or rows (object)
     */
    public function for(DashboardWidget $widget, ?User $viewer, bool $unreadOnly = false, array $keep = []): Collection
    {
        $dashboard = $widget->dashboard;
        $unreadOnly = $unreadOnly && $viewer !== null;

        // Working material stays off public links.
        if ($viewer === null && $widget->isPrivate()) {
            return collect();
        }

        $other = match ($widget->type) {
            'cves' => $this->cves($widget, $dashboard),
            'kev' => $this->kev($widget),
            'products' => $this->products($widget, $dashboard),
            'vendors' => $this->vendors($widget, $dashboard),
            'stats' => $this->stats($widget, $dashboard),
            'notes' => $this->notes($widget, $dashboard),
            'note' => collect(),
            default => null,
        };

        if ($other !== null) {
            return $other;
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
                'later' => $owner !== null && DB::table('entry_user')->where('user_id', $owner->id)->where('entry_id', $entryId)->whereNotNull('read_later_at')->exists(),
                'notes' => $this->notesQuery($dashboard)->where('entry_id', $entryId)->exists(),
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
            case 'later':
                if ($owner === null) {
                    return null;
                }
                $column = $widget->type === 'starred' ? 'starred_at' : 'read_later_at';
                $query->whereIn('entries.id', DB::table('entry_user')->select('entry_id')->where('user_id', $owner->id)->whereNotNull($column));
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

    /**
     * Watchlist items behind the dashboard: the team's, or the owner's own and their teams'.
     *
     * @return Builder<WatchlistItem>
     */
    private function watchlistItems(Dashboard $dashboard): Builder
    {
        if ($dashboard->isTeamDashboard()) {
            return WatchlistItem::query()->where('team_id', $dashboard->team_id);
        }

        $owner = $this->personalOwner($dashboard);

        return $owner
            ? WatchlistItem::query()->where(fn (Builder $q) => $q->where('user_id', $owner->id)->orWhereIn('team_id', FeedAccess::teamIds($owner)))
            : WatchlistItem::query()->whereRaw('1 = 0');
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

    /** CVE mentions (cve_entry rows) in the widget's feeds within its window. */
    private function mentions(DashboardWidget $widget, Dashboard $dashboard): QueryBuilder
    {
        return DB::table('cve_entry')
            ->join('entries', 'entries.id', '=', 'cve_entry.entry_id')
            ->whereIn('entries.feed_id', $this->widgetFeedIds($widget, $dashboard))
            ->where('entries.published_at', '>=', now()->subDays($widget->days()));
    }

    /** @return Collection<int, Cve> */
    private function cves(DashboardWidget $widget, Dashboard $dashboard): Collection
    {
        $filter = $widget->cveFilter();
        $limit = $widget->limit();
        $mentions = $this->mentions($widget, $dashboard)
            ->groupBy('cve_entry.cve_id')
            ->selectRaw('cve_entry.cve_id, count(*) as stories, max(entries.published_at) as last_mentioned_at');

        return Cve::query()
            ->joinSub($mentions, 'm', 'm.cve_id', '=', 'cves.id')
            ->when($filter === 'kev', fn ($q) => $q->where('in_kev', true))
            ->when($filter === 'critical', fn ($q) => $q->where('cvss_score', '>=', 9))
            ->when($filter === 'ransomware', fn ($q) => $q->where('in_kev', true)->where('kev_ransomware', true))
            // The likeliest to be exploited first (FIRST EPSS).
            ->when($filter === 'likely', fn ($q) => $q->where('epss_score', '>=', Cve::EPSS_LIKELY)->orderByDesc('epss_score'))
            ->orderByDesc('in_kev')
            ->orderByRaw('cvss_score is null, cvss_score desc')
            ->orderByDesc('m.last_mentioned_at')
            ->limit($limit)
            ->get(['cves.*', 'm.stories', 'm.last_mentioned_at']);
    }

    /**
     * CVEs most recently added to the CISA KEV catalog: the whole catalog, not only what the
     * dashboard's feeds mention, with how many of the dashboard's stories mention each.
     *
     * @return Collection<int, Cve>
     */
    private function kev(DashboardWidget $widget): Collection
    {
        $cves = Cve::query()
            ->where('in_kev', true)
            ->where('kev_added_on', '>=', now()->subDays($widget->days())->toDateString())
            ->orderByDesc('kev_added_on')
            ->orderByRaw('cvss_score is null, cvss_score desc')
            ->orderByDesc('id')
            ->limit($widget->limit())
            ->get();

        $stories = $cves->isEmpty() ? collect() : DB::table('cve_entry')
            ->join('entries', 'entries.id', '=', 'cve_entry.entry_id')
            ->whereIn('entries.feed_id', $this->feedIds($widget->dashboard))
            ->whereIn('cve_entry.cve_id', $cves->modelKeys())
            ->groupBy('cve_entry.cve_id')
            ->selectRaw('cve_entry.cve_id, count(*) as stories')
            ->pluck('stories', 'cve_id');

        return $cves->each(fn (Cve $cve) => $cve->setAttribute('stories', (int) ($stories[$cve->id] ?? 0)));
    }

    /**
     * Watched products, each with the CVEs affecting it that the widget's feeds mentioned in the
     * window (and how many of those are exploited), and its stories in the window.
     *
     * @return Collection<int, object{item: WatchlistItem, label: string, cves: int, kev: int, stories: int<0, max>}&\stdClass>
     */
    private function products(DashboardWidget $widget, Dashboard $dashboard): Collection
    {
        $mentioned = $this->mentions($widget, $dashboard)->select('cve_entry.cve_id');
        $feeds = $this->widgetFeedIds($widget, $dashboard);
        $since = now()->subDays($widget->days());

        return $this->watchlistItems($dashboard)->get()
            ->map(function (WatchlistItem $item) use ($mentioned, $feeds, $since) {
                $cves = DB::table('cves')
                    ->whereIn('id', $item->cveProducts()->select('cve_id'))
                    ->whereIn('id', clone $mentioned)
                    ->selectRaw('count(*) as cves')
                    ->selectRaw('count(case when in_kev = ? then 1 end) as kev', [true])
                    ->first();

                $stories = DB::table('watchlist_hits')
                    ->join('entries', 'entries.id', '=', 'watchlist_hits.entry_id')
                    ->where('watchlist_hits.watchlist_item_id', $item->id)
                    ->whereIn('entries.feed_id', clone $feeds)
                    ->where('entries.published_at', '>=', $since)
                    ->count();

                return (object) [
                    'item' => $item,
                    'label' => $item->label(),
                    'cves' => (int) ($cves->cves ?? 0),
                    'kev' => (int) ($cves->kev ?? 0),
                    'stories' => $stories,
                ];
            })
            ->sortBy([['kev', 'desc'], ['cves', 'desc'], ['stories', 'desc'], ['label', 'asc']])
            ->take($widget->limit())
            ->values();
    }

    /**
     * Vendors most often affected by the CVEs the widget's feeds mentioned in the window.
     *
     * @return Collection<int, object{vendor: string, cves: int, kev: int, stories: int}&\stdClass>
     */
    private function vendors(DashboardWidget $widget, Dashboard $dashboard): Collection
    {
        return $this->mentions($widget, $dashboard)
            ->join('cve_products', 'cve_products.cve_id', '=', 'cve_entry.cve_id')
            ->join('cves', 'cves.id', '=', 'cve_entry.cve_id')
            ->groupBy('cve_products.vendor_key')
            ->selectRaw('max(cve_products.vendor) as vendor')
            ->selectRaw('count(distinct cve_entry.cve_id) as cves')
            ->selectRaw('count(distinct case when cves.in_kev = ? then cves.id end) as kev', [true])
            ->selectRaw('count(distinct cve_entry.entry_id) as stories')
            ->orderByDesc('cves')
            ->orderByDesc('stories')
            ->orderBy('cve_products.vendor_key')
            ->limit($widget->limit())
            ->get()
            ->map(fn (object $row) => (object) [
                'vendor' => (string) $row->vendor,
                'cves' => (int) $row->cves,
                'kev' => (int) $row->kev,
                'stories' => (int) $row->stories,
            ]);
    }

    /**
     * Counts for the window in the widget's feeds.
     *
     * @return Collection<int, object{key: string, value: int}&\stdClass>
     */
    private function stats(DashboardWidget $widget, Dashboard $dashboard): Collection
    {
        $feeds = $this->widgetFeedIds($widget, $dashboard);
        $since = now()->subDays($widget->days());

        $stories = DB::table('entries')->whereIn('feed_id', $feeds)->where('published_at', '>=', $since)->count();

        $cves = DB::table('cves')
            ->whereIn('id', $this->mentions($widget, $dashboard)->select('cve_entry.cve_id'))
            ->selectRaw('count(*) as mentioned')
            ->selectRaw('count(case when cvss_score >= 9 then 1 end) as critical')
            ->selectRaw('count(case when in_kev = ? then 1 end) as exploited', [true])
            ->first();

        $watchlist = DB::table('entries')
            ->whereIn('feed_id', clone $feeds)
            ->where('published_at', '>=', $since)
            ->whereIn('id', $this->watchlistEntryIds($dashboard))
            ->count();

        return collect([
            'stories' => $stories,
            'cves' => (int) ($cves->mentioned ?? 0),
            'critical' => (int) ($cves->critical ?? 0),
            'exploited' => (int) ($cves->exploited ?? 0),
            'watchlist' => $watchlist,
        ])->map(fn (int $value, string $key) => (object) ['key' => $key, 'value' => $value])->values();
    }

    /**
     * Notes behind the dashboard: the team's notes on a team dashboard, the notes the owner
     * wrote on a personal one.
     *
     * @return Builder<EntryNote>
     */
    private function notesQuery(Dashboard $dashboard): Builder
    {
        if ($dashboard->isTeamDashboard()) {
            return EntryNote::query()->where('team_id', $dashboard->team_id);
        }

        $owner = $this->personalOwner($dashboard);

        return $owner ? EntryNote::query()->where('user_id', $owner->id) : EntryNote::query()->whereRaw('1 = 0');
    }

    /** @return Collection<int, EntryNote> */
    private function notes(DashboardWidget $widget, Dashboard $dashboard): Collection
    {
        return $this->notesQuery($dashboard)
            ->with(['entry.feed:id,title,url,site_url', 'user:id,name'])
            ->latest('updated_at')
            ->latest('id')
            ->limit($widget->limit())
            ->get();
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
