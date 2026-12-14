<?php

namespace App\Livewire\Concerns\Dashboards;

use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Services\Dashboards\Layout;
use App\Services\Teams\FeedAccess;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Renderless;

/**
 * The dashboard page's widget editor: adding, configuring, resizing, removing and ordering widgets, and the feeds,
 * folders and tags a widget can show.
 *
 * @property-read Dashboard $dashboard
 * @property-read array{feeds: Collection<int, mixed>, folders: Collection<int, mixed>, tags: Collection<int, mixed>, teams: Collection<int, mixed>} $options
 */
trait EditsWidgets
{
    public bool $editing = false;

    // Widget form
    public ?int $widgetId = null;

    public string $wType = 'feed';

    public string $wTitle = '';

    public string $wFeedId = '';

    public string $wFolderId = '';

    public string $wTagId = '';

    public string $wQuery = '';

    public string $wFilter = 'kev';

    /** Markdown text of a note widget */
    public string $wBody = '';

    /** @var list<string> teams / folders a scoped widget draws from, e.g. ['folder:3', 'team:2']; empty for all */
    public array $wSources = [];

    public int $wDays = 14;

    public int $wLimit = 8;

    /** Width in columns of 12 */
    public int $wWidth = 4;

    /** Height in rows */
    public int $wHeight = 6;

    /**
     * Widget options come from whoever the content belongs to: the team's feeds, folders and tags
     * on a team dashboard, the owner's feeds, folders and tags on a personal one.
     */
    #[Computed]
    public function options(): array
    {
        $dashboard = $this->dashboard;

        if ($dashboard->isTeamDashboard()) {
            return [
                'feeds' => $dashboard->team->subscriptions()->with('feed:id,title,url')->get()
                    ->map(fn ($s) => ['id' => $s->feed_id, 'title' => $s->displayTitle()])->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->values(),
                'folders' => $dashboard->team->folders()->get(['id', 'name']),
                'tags' => $dashboard->team->tags()->get(['id', 'name']),
                'teams' => collect(),
            ];
        }

        $owner = $dashboard->owner;

        if ($owner === null) {
            return ['feeds' => collect(), 'folders' => collect(), 'tags' => collect(), 'teams' => collect()];
        }

        return [
            'feeds' => FeedAccess::subscriptions($owner)->with('feed:id,title,url')->orderByRaw('user_id is null')->get()->unique('feed_id')
                ->map(fn ($s) => ['id' => $s->feed_id, 'title' => $s->displayTitle()])->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'folders' => FeedAccess::folders($owner)->with('team:id,name')->get(['id', 'name', 'team_id'])
                ->each(fn ($folder) => $folder->setAttribute('name', $folder->team ? $folder->team->name.' · '.$folder->name : $folder->name)),
            'tags' => $owner->tags()->get(['id', 'name']),
            'teams' => $owner->teams()->get(['teams.id', 'teams.name']),
        ];
    }

    /**
     * What a scoped widget can be limited to: the owner's own feeds and their teams (personal
     * dashboards), and folders.
     *
     * @return array<string, string> source key => label
     */
    public function sourceOptions(): array
    {
        $o = $this->options;
        $sources = [];

        if (! $this->dashboard->isTeamDashboard() && $o['teams']->isNotEmpty()) {
            $sources['personal'] = __('My own feeds');

            foreach ($o['teams'] as $team) {
                $sources['team:'.$team->id] = __('Team: :name', ['name' => $team->name]);
            }
        }

        foreach ($o['folders'] as $folder) {
            $sources['folder:'.$folder->id] = __('Folder: :name', ['name' => $folder->name]);
        }

        return $sources;
    }

    public function widgetTitle(DashboardWidget $widget): string
    {
        if ($widget->title) {
            return $widget->title;
        }

        $c = $widget->config;
        $o = $this->options;

        return match ($widget->type) {
            'feed' => $o['feeds']->firstWhere('id', $c['feed_id'] ?? null)['title'] ?? __('Feed'),
            'folder' => $o['folders']->firstWhere('id', $c['folder_id'] ?? null)?->name ?? __('Folder'),
            'tag' => '#'.($o['tags']->firstWhere('id', $c['tag_id'] ?? null)?->name ?? __('tag')),
            default => $widget->defaultTitle($this->dashboard->curatorName()),
        };
    }

    public function toggleEditing(): void
    {
        $this->authorize('update', $this->dashboard);
        $this->editing = ! $this->editing;
    }

    public function newWidget(): void
    {
        $this->authorize('update', $this->dashboard);
        $this->resetWidgetForm();

        Flux::modal('widget')->show();
    }

    public function editWidget(int $id): void
    {
        $this->authorize('update', $this->dashboard);
        $widget = $this->findWidget($id);
        $c = $widget->config;

        $this->resetWidgetForm();
        $this->widgetId = $widget->id;
        $this->wType = $widget->type;
        $this->wTitle = (string) $widget->title;
        $this->wFeedId = (string) ($c['feed_id'] ?? '');
        $this->wFolderId = (string) ($c['folder_id'] ?? '');
        $this->wTagId = (string) ($c['tag_id'] ?? '');
        $this->wQuery = (string) ($c['query'] ?? '');
        $this->wFilter = $widget->cveFilter();
        $this->wBody = $widget->body();
        // Drop sources that are gone (a deleted folder, a team the owner left), so saving still works.
        $this->wSources = array_values(array_intersect($widget->sources(), array_keys($this->sourceOptions())));
        $this->wDays = $widget->days();
        $this->wLimit = $widget->limit();
        $this->wWidth = $widget->w;
        $this->wHeight = $widget->h;

        Flux::modal('widget')->show();
    }

    /** A new widget starts at a height that suits what it shows. */
    public function updatedWType(): void
    {
        if ($this->widgetId === null) {
            $this->wHeight = DashboardWidget::defaultHeight($this->wType);
        }
    }

    public function saveWidget(): void
    {
        $this->authorize('update', $this->dashboard);
        $o = $this->options;

        $this->validate([
            'wType' => ['required', Rule::in($this->widgetTypes())],
            'wWidth' => ['required', 'integer', 'min:1', 'max:'.Layout::COLUMNS],
            'wHeight' => ['required', 'integer', 'min:'.Layout::MIN_H, 'max:'.Layout::MAX_H],
            'wTitle' => ['nullable', 'string', 'max:100'],
            'wLimit' => ['integer', 'min:3', 'max:20'],
            'wFeedId' => ['exclude_unless:wType,feed', 'required', Rule::in($o['feeds']->pluck('id')->map(fn ($id) => (string) $id)->all())],
            'wFolderId' => ['exclude_unless:wType,folder', 'required', Rule::in($o['folders']->pluck('id')->map(fn ($id) => (string) $id)->all())],
            'wTagId' => ['exclude_unless:wType,tag', 'required', Rule::in($o['tags']->pluck('id')->map(fn ($id) => (string) $id)->all())],
            'wQuery' => ['exclude_unless:wType,search', 'required', 'string', 'max:200'],
            'wFilter' => [Rule::in(DashboardWidget::CVE_FILTERS)],
            'wDays' => [Rule::excludeIf(! in_array($this->wType, DashboardWidget::WINDOWED_TYPES, true)), 'integer', Rule::in(DashboardWidget::WINDOW_DAYS)],
            'wBody' => ['exclude_unless:wType,note', 'required', 'string', 'max:'.DashboardWidget::BODY_MAX],
            'wSources' => ['array'],
            'wSources.*' => ['string', Rule::in(array_keys($this->sourceOptions()))],
        ], [], [
            'wFeedId' => __('feed'), 'wFolderId' => __('folder'), 'wTagId' => __('tag'), 'wQuery' => __('search'), 'wBody' => __('text'),
            'wSources.*' => __('source'),
        ]);

        $scoped = in_array($this->wType, DashboardWidget::SCOPED_TYPES, true);

        $config = array_filter([
            'limit' => in_array($this->wType, DashboardWidget::UNCOUNTED_TYPES, true) ? null : $this->wLimit,
            'sources' => $scoped && $this->wSources !== [] ? array_values(array_unique($this->wSources)) : null,
            'days' => in_array($this->wType, DashboardWidget::WINDOWED_TYPES, true) ? $this->wDays : null,
            'feed_id' => $this->wType === 'feed' ? (int) $this->wFeedId : null,
            'folder_id' => $this->wType === 'folder' ? (int) $this->wFolderId : null,
            'tag_id' => $this->wType === 'tag' ? (int) $this->wTagId : null,
            'query' => $this->wType === 'search' ? trim($this->wQuery) : null,
            'filter' => $this->wType === 'cves' ? $this->wFilter : null,
            'body' => $this->wType === 'note' ? trim($this->wBody) : null,
        ], fn ($v) => $v !== null);

        $data = ['type' => $this->wType, 'title' => $this->wTitle ?: null, 'config' => $config, 'w' => $this->wWidth, 'h' => $this->wHeight];

        if ($this->widgetId) {
            $this->findWidget($this->widgetId)->update($data);
        } else {
            // The model puts it in the first free spot.
            $this->dashboard->widgets()->create($data);
        }

        $this->settleLayout();

        Flux::modal('widget')->close();
        $this->editing = true;
        unset($this->dashboard, $this->contents);
    }

    /** Widget types this dashboard offers: team dashboards have no personal stars. */
    public function widgetTypes(): array
    {
        return $this->dashboard->isTeamDashboard()
            ? array_values(array_diff(DashboardWidget::TYPES, DashboardWidget::PERSONAL_TYPES))
            : DashboardWidget::TYPES;
    }

    /** Set a widget's width and/or height from its menu (the grid can also resize by dragging). */
    public function resizeWidget(int $id, ?int $w = null, ?int $h = null): void
    {
        $this->authorize('update', $this->dashboard);
        $widget = $this->findWidget($id);

        $widget->update(array_filter([
            'w' => $w !== null && in_array($w, DashboardWidget::WIDTHS, true) ? $w : null,
            'h' => $h !== null && in_array($h, DashboardWidget::HEIGHTS, true) ? $h : null,
        ], fn ($v) => $v !== null));

        $this->settleLayout();
    }

    public function removeWidget(int $id): void
    {
        $this->authorize('update', $this->dashboard);
        $this->findWidget($id)->delete();
        $this->settleLayout();
        unset($this->contents);
    }

    /**
     * The grid editor moved or resized widgets: store where every widget now is. The page is
     * already showing it, so nothing needs re-rendering.
     *
     * @param  array<int, mixed>  $items  [{id, x, y, w, h}, ...]
     */
    #[Renderless]
    public function saveLayout(array $items): void
    {
        $this->authorize('update', $this->dashboard);

        $moved = collect($items)
            ->filter(fn ($item) => is_array($item) && isset($item['id'], $item['x'], $item['y'], $item['w'], $item['h'])
                && collect([$item['id'], $item['x'], $item['y'], $item['w'], $item['h']])->every(fn ($v) => is_int($v) || (is_string($v) && ctype_digit($v))))
            ->keyBy(fn (array $item) => (int) $item['id']);

        $this->settleLayout($moved->all());
    }

    /**
     * Settle the grid (no overlaps, everything floated up) and store it, with positions in reading order.
     *
     * @param  array<int, array<string, mixed>>  $changes  widget id => new x, y, w, h
     */
    private function settleLayout(array $changes = []): void
    {
        $widgets = $this->dashboard->widgets()->get();
        $layout = Layout::settle($widgets->map(fn (DashboardWidget $w) => isset($changes[$w->id])
            ? ['id' => $w->id, 'x' => (int) $changes[$w->id]['x'], 'y' => (int) $changes[$w->id]['y'], 'w' => (int) $changes[$w->id]['w'], 'h' => (int) $changes[$w->id]['h']]
            : $w->layout())->all());

        foreach ($layout as $position => $place) {
            $widget = $widgets->firstWhere('id', $place['id']);
            $widget?->fill([...array_diff_key($place, ['id' => 0]), 'position' => $position])->save();
        }

        unset($this->dashboard);
    }

    private function findWidget(int $id): DashboardWidget
    {
        return $this->dashboard->widgets()->findOrFail($id);
    }

    private function resetWidgetForm(): void
    {
        $this->reset('widgetId', 'wType', 'wTitle', 'wFeedId', 'wFolderId', 'wTagId', 'wQuery', 'wFilter', 'wBody', 'wSources', 'wDays', 'wLimit', 'wWidth', 'wHeight');
        $this->resetErrorBag();
    }
}
