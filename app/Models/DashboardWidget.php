<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Types and their config:
 *   feed     ['feed_id' => int]          latest stories from one of the owner's feeds
 *   folder   ['folder_id' => int]        latest stories from one of the owner's folders
 *   search   ['query' => string]         stories matching a saved search
 *   tag      ['tag_id' => int]           stories the owner tagged (curated lists)
 *   starred  []                          the owner's starred stories
 *   top      []                          top stories of the last 48 hours
 *   cves     ['filter' => kev|critical|mentioned, 'days' => 1|7|14|30|90]  vulnerabilities in the news
 *   watchlist []                         stories about the owner's watched products
 * All types accept ['limit' => 3..20]. The SCOPED_TYPES also accept ['sources' => ['folder:ID',
 * 'team:ID', 'personal', ...]] to draw from only those folders / teams instead of every feed. Team dashboards use the team's feeds, folders, tags and
 * watchlist instead of the owner's, and have no starred widgets.
 *
 * @property int $id
 * @property int $dashboard_id
 * @property string $type
 * @property string|null $title
 * @property array<string, mixed> $config
 * @property string $size normal (one column) | wide (two columns) | full (the whole row)
 * @property int $position
 */
#[Fillable(['type', 'title', 'config', 'size', 'position'])]
class DashboardWidget extends Model
{
    public const TYPES = ['feed', 'folder', 'search', 'tag', 'starred', 'top', 'cves', 'watchlist'];

    /** Personal collections; not available on team dashboards (which use team tags instead). */
    public const PERSONAL_TYPES = ['starred'];

    public const SIZES = ['normal', 'wide', 'full'];

    /** Types that draw from all the dashboard's feeds, and so can be narrowed to some teams or folders. */
    public const SCOPED_TYPES = ['search', 'top', 'cves', 'watchlist'];

    /** Time windows the vulnerabilities widget offers, in days. */
    public const CVE_DAYS = [1, 7, 14, 30, 90];

    protected $attributes = ['size' => 'normal'];

    protected function casts(): array
    {
        return ['config' => 'array'];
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

    /** Vulnerabilities mentioned within this many days (vulnerabilities widget). */
    public function days(): int
    {
        $days = (int) ($this->config['days'] ?? 14);

        return in_array($days, self::CVE_DAYS, true) ? $days : 14;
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
            default => 'squares-2x2',
        };
    }
}
