<?php

use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\Tag;
use App\Models\User;
use App\Services\Dashboards\Layout as GridLayout;
use App\Services\Dashboards\WidgetContent;
use App\Services\Reader\EntryQuery;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Read-only public view of a dashboard via its share link. Headlines link to
 * the original articles; no article text, no read state, no editing.
 */
new #[Layout('layouts::public')] #[Title('Shared dashboard')] class extends Component {
    #[Locked]
    public int $dashboardId;

    public function mount(string $token): void
    {
        $dashboard = Dashboard::where('share_token', $token)->first();

        abort_if(! $dashboard || strlen($token) < 32, 404);

        $this->dashboardId = $dashboard->id;
    }

    #[Computed]
    public function dashboard(): Dashboard
    {
        return Dashboard::with(['owner', 'team', 'widgets'])->findOrFail($this->dashboardId);
    }

    /** Whose unread stories the link shows; null for every story (see Dashboard::publicReader). */
    #[Computed]
    public function reader(): ?User
    {
        return $this->dashboard->publicReader();
    }

    #[Computed]
    public function contents(): array
    {
        $content = app(WidgetContent::class);

        // "Only unread": stories the owner (or the admin who turned it on) hasn't read. That user's read
        // state is only used to filter; private widgets stay off the link (see widgets()).
        $reader = $this->reader;

        return $this->widgets
            ->mapWithKeys(fn (DashboardWidget $w) => [$w->id => $content->for($w, $reader, $reader !== null)])
            ->all();
    }

    #[Computed]
    public function signals(): array
    {
        $ids = collect($this->contents)->flatten(1)->filter(fn ($i) => $i instanceof Entry)->pluck('id')->unique()->values()->all();

        return app(EntryQuery::class)->signalsFor($ids);
    }

    /** Feed, folder and tag widgets name what they show; the rest have generic titles. */
    public function title(DashboardWidget $widget): string
    {
        if ($widget->title) {
            return $widget->title;
        }

        $c = $widget->config;

        return match ($widget->type) {
            'feed' => Feed::find($c['feed_id'] ?? 0)?->displayTitle() ?? __('Feed'),
            'folder' => Folder::find($c['folder_id'] ?? 0)?->name ?? __('Folder'),
            'tag' => '#'.(Tag::find($c['tag_id'] ?? 0)?->name ?? __('tag')),
            default => $widget->defaultTitle($this->dashboard->curatorName()),
        };
    }

    /**
     * Where the public widgets go, in reading order.
     *
     * @return list<array{id: int, x: int, y: int, w: int, h: int}>
     */
    #[Computed]
    public function layout(): array
    {
        return GridLayout::settle($this->widgets->map(fn (DashboardWidget $w) => $w->layout())->all());
    }

    /** @return Collection<int, DashboardWidget> widgets a public link shows: no working material */
    #[Computed]
    public function widgets(): Collection
    {
        return $this->dashboard->widgets->reject(fn (DashboardWidget $w) => $w->isPrivate())->values();
    }
}; ?>

<div class="space-y-6">
    <div class="flex items-end justify-between gap-4 border-b border-zinc-300 pb-4 dark:border-zinc-700">
        <div>
            <div class="text-[0.7rem] font-medium tracking-[0.2em] text-zinc-500 uppercase">{{ now()->isoFormat('dddd, D MMMM YYYY') }}</div>
            <h1 class="mt-2 font-serif text-4xl font-semibold tracking-tight">{{ $this->dashboard->name }}</h1>
        </div>
        <span class="text-sm text-zinc-500">
            {{ __('Curated by :name', ['name' => $this->dashboard->curatorName()]) }}
            @if ($this->reader)
                · <span data-test="public-unread-label">{{ __('Unread stories') }}</span>
            @endif
        </span>
    </div>

    {{-- The owner's layout; private widgets are left out, so the rest float up to close the gaps. --}}
    <div class="dash-grid-wrap"><div class="dash-grid">
        @foreach ($this->layout as $place)
            @php($widget = $this->widgets->firstWhere('id', $place['id']))
            @php($items = $this->contents[$widget->id] ?? collect())
            <div class="dash-cell" wire:key="pc-{{ $widget->id }}" style="--x: {{ $place['x'] }}; --y: {{ $place['y'] }}; --w: {{ $place['w'] }}; --h: {{ $place['h'] }}">
            <section class="flex min-h-0 flex-col overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-800">
                <header class="flex shrink-0 items-center gap-2 border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
                    <flux:icon :name="$widget->icon()" variant="micro" class="text-emerald-700 dark:text-emerald-400" />
                    <h2 class="min-w-0 flex-1 truncate font-serif text-lg font-semibold">{{ $this->title($widget) }}</h2>
                    @if ($widget->isWindowed())
                        <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ $widget->days() === 1 ? __('24h') : __(':countd', ['count' => $widget->days()]) }}</span>
                    @endif
                </header>
                <div @class(['min-h-0 flex-1 overflow-y-auto', 'divide-y divide-zinc-100 dark:divide-zinc-700/60' => ! in_array($widget->type, ['stats', 'note'], true)])>
                    @include('partials.dashboards.bodies.'.$widget->bodyView(), ['public' => true, 'unreadOnly' => $this->reader !== null])
                </div>
            </section>
            </div>
        @endforeach
    </div></div>
</div>
