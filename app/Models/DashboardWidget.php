<?php

namespace App\Models;

use App\Services\Dashboards\Layout;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Types and their config:
 *   feed     ['feed_id' => int]          latest stories from one of the owner's feeds
 *   folder   ['folder_id' => int]        latest stories from one of the owner's folders
 *   search   ['query' => string]         stories matching a saved search
 *   tag      ['tag_id' => int]           stories the owner tagged (curated lists)
 *   starred  []                          the owner's starred stories
 *   top      []                          top stories of the last 48 hours
 *   cves     ['filter' => kev|critical|likely|ransomware|mentioned]  vulnerabilities in the news
 *   watchlist []                         stories about the owner's watched products
 *   kev      []                          CVEs most recently added to the CISA KEV catalog
 *   products []                          watched products with their CVEs and stories in the window
 *   stats    []                          counts for the window: stories, CVEs, critical, exploited, watchlist
 *   vendors  []                          vendors most often affected by CVEs in the news
 *   note     ['body' => string]          free Markdown text
 *   later    []                          the owner's read-later stories
 *   notes    []                          recent notes on stories (the team's, or the owner's own)
 * All types accept ['limit' => 3..20]. The WINDOWED_TYPES accept ['days' => 1|7|14|30|90]. The
 * SCOPED_TYPES also accept ['sources' => ['folder:ID', 'team:ID', 'personal', ...]] to draw from
 * only those folders / teams instead of every feed. Team dashboards use the team's feeds, folders,
 * tags, watchlist and notes instead of the owner's, and have no PERSONAL_TYPES.
 *
 * @property int $id
 * @property int $dashboard_id
 * @property string $type
 * @property string|null $title
 * @property array<string, mixed> $config
 * @property int $x column (0-11) on the dashboard's 12-column grid
 * @property int $y row
 * @property int $w width in columns (1-12)
 * @property int $h height in rows (see App\Services\Dashboards\Layout)
 * @property int $position reading order (top to bottom, left to right), for narrow screens
 */
#[Fillable(['type', 'title', 'config', 'x', 'y', 'w', 'h', 'position'])]
class DashboardWidget extends Model
{
    public const TYPES = ['feed', 'folder', 'search', 'tag', 'starred', 'later', 'top', 'cves', 'kev', 'watchlist', 'products', 'vendors', 'stats', 'notes', 'note'];

    /** Personal collections; not available on team dashboards (which use team tags instead). */
    public const PERSONAL_TYPES = ['starred', 'later'];

    /** Working material: never shown on a public link. */
    public const PRIVATE_TYPES = ['later', 'notes'];

    /** Types that show the last N days (see WINDOW_DAYS). */
    public const WINDOWED_TYPES = ['cves', 'kev', 'products', 'vendors', 'stats'];

    /** Types without an item count: a note, a row of tiles. */
    public const UNCOUNTED_TYPES = ['note', 'stats'];

    public const CVE_FILTERS = ['kev', 'critical', 'likely', 'ransomware', 'mentioned'];

    /** Widths the editor offers, in columns of 12: a quarter, a third, half, two thirds, all. */
    public const WIDTHS = [3, 4, 6, 8, 12];

    /** Heights the editor offers, in rows. */
    public const HEIGHTS = [3, 6, 9, 12];

    /** Types that draw from all the dashboard's feeds, and so can be narrowed to some teams or folders. */
    public const SCOPED_TYPES = ['search', 'top', 'cves', 'watchlist', 'products', 'vendors', 'stats'];

    /** Time windows the WINDOWED_TYPES offer, in days. */
    public const WINDOW_DAYS = [1, 7, 14, 30, 90];

    /** Longest note text. */
    public const BODY_MAX = 5000;

    protected static function booted(): void
    {
        // Widgets created without a place go in the first free spot, at a size that suits them.
        static::creating(function (DashboardWidget $widget) {
            $given = $widget->getAttributes();
            $widget->w = (int) ($given['w'] ?? 4);
            $widget->h = (int) ($given['h'] ?? self::defaultHeight((string) $widget->type));

            if (! isset($given['x'], $given['y'])) {
                $others = self::query()->where('dashboard_id', $widget->dashboard_id)->get(['id', 'x', 'y', 'w', 'h'])
                    ->map(fn (DashboardWidget $o) => ['id' => $o->id, 'x' => $o->x, 'y' => $o->y, 'w' => $o->w, 'h' => $o->h]);
                ['x' => $widget->x, 'y' => $widget->y] = Layout::freeSpot($others, $widget->w, $widget->h);
            }
        });
    }

    public static function widthLabel(int $w): string
    {
        return match ($w) {
            3 => __('A quarter'),
            4 => __('A third'),
            6 => __('Half'),
            8 => __('Two thirds'),
            12 => __('Full width'),
            default => trans_choice(':count column|:count columns', $w),
        };
    }

    public static function heightLabel(int $h): string
    {
        return match ($h) {
            3 => __('Short'),
            6 => __('Medium'),
            9 => __('Tall'),
            12 => __('Extra tall'),
            default => trans_choice(':count row|:count rows', $h),
        };
    }

    /** A starting height that fits the widget's content, in rows. */
    public static function defaultHeight(string $type): int
    {
        return match ($type) {
            'stats' => 2,
            'note' => 4,
            default => 6,
        };
    }

    /** @return array{id: int, x: int, y: int, w: int, h: int} */
    public function layout(): array
    {
        return ['id' => $this->id, 'x' => $this->x, 'y' => $this->y, 'w' => $this->w, 'h' => $this->h];
    }

    protected function casts(): array
    {
        return ['config' => 'array', 'x' => 'integer', 'y' => 'integer', 'w' => 'integer', 'h' => 'integer'];
    }

    /** @return BelongsTo<Dashboard, $this> */
    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(Dashboard::class);
    }

    public function limit(): int
    {
        return max(3, min(20, (int) ($this->config['limit'] ?? 8)));
    }

    /** The widget's time window in days (WINDOWED_TYPES). */
    public function days(): int
    {
        $days = (int) ($this->config['days'] ?? 14);

        return in_array($days, self::WINDOW_DAYS, true) ? $days : 14;
    }

    public function isWindowed(): bool
    {
        return in_array($this->type, self::WINDOWED_TYPES, true);
    }

    public function isPrivate(): bool
    {
        return in_array($this->type, self::PRIVATE_TYPES, true);
    }

    /** The note widget's Markdown text. */
    public function body(): string
    {
        return (string) ($this->config['body'] ?? '');
    }

    /** The note as safe HTML: raw HTML is dropped and only http(s)/mailto links are kept. */
    public function bodyHtml(): string
    {
        return Str::markdown($this->body(), ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    /** CVE filter of the vulnerabilities widget. */
    public function cveFilter(): string
    {
        $filter = (string) ($this->config['filter'] ?? 'kev');

        return in_array($filter, self::CVE_FILTERS, true) ? $filter : 'kev';
    }

    /**
     * A title that needs no names from the dashboard's feeds, folders or tags.
     * (Feed, folder and tag widgets are titled by the dashboard page.)
     */
    public function defaultTitle(string $curator): string
    {
        $c = $this->config;

        return match ($this->type) {
            'feed' => __('Feed'),
            'folder' => __('Folder'),
            'tag' => __('Tagged stories'),
            'search' => __('Search: :q', ['q' => $c['query'] ?? '']),
            'starred' => __('Starred by :name', ['name' => $curator]),
            'later' => __('Read later'),
            'top' => __('Top stories'),
            'watchlist' => __(':name’s watchlist', ['name' => $curator]),
            'cves' => match ($this->cveFilter()) {
                'critical' => __('Critical vulnerabilities'),
                'likely' => __('Likely to be exploited'),
                'ransomware' => __('Used in ransomware'),
                'mentioned' => __('Vulnerabilities in the news'),
                default => __('Actively exploited'),
            },
            'kev' => __('New in CISA KEV'),
            'products' => __('Watched products'),
            'vendors' => __('Trending vendors'),
            'stats' => __('At a glance'),
            'notes' => __('Recent notes'),
            'note' => __('Note'),
            default => Str::headline($this->type),
        };
    }

    /** Which body partial (resources/views/partials/dashboards/bodies) renders this widget. */
    public function bodyView(): string
    {
        return match ($this->type) {
            'cves', 'kev' => 'cves',
            'products', 'vendors', 'stats', 'notes', 'note' => $this->type,
            default => 'stories',
        };
    }

    /**
     * The teams / folders this widget is limited to, e.g. ['folder:3', 'team:2']; empty for all feeds.
     *
     * @return list<string>
     */
    public function sources(): array
    {
        if (! in_array($this->type, self::SCOPED_TYPES, true)) {
            return [];
        }

        return array_values(array_filter((array) ($this->config['sources'] ?? []), fn ($s) => is_string($s) && $s !== ''));
    }

    public function icon(): string
    {
        return match ($this->type) {
            'feed' => 'rss',
            'folder' => 'folder',
            'search' => 'magnifying-glass',
            'tag' => 'tag',
            'starred' => 'star',
            'top' => 'fire',
            'cves' => 'shield-exclamation',
            'watchlist' => 'eye',
            'kev' => 'fire',
            'products' => 'cube',
            'vendors' => 'building-office',
            'stats' => 'chart-bar',
            'note' => 'document-text',
            'later' => 'clock',
            'notes' => 'chat-bubble-left-ellipsis',
            default => 'squares-2x2',
        };
    }
}
