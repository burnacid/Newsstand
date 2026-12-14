<?php

use App\Livewire\Concerns\Dashboards\EditsWidgets;
use App\Livewire\Concerns\Dashboards\ManagesSharing;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\Entry;
use App\Services\Dashboards\WidgetContent;
use App\Services\Reader\EntryQuery;
use App\Services\Reader\EntryStates;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * A dashboard: widgets of stories and vulnerabilities, read in a modal. Editing widgets is EditsWidgets, the owner's
 * sharing and settings are ManagesSharing; their dialogs are partials in resources/views/partials/dashboards.
 */
new #[Title('Dashboard')] class extends Component {
    use EditsWidgets;
    use ManagesSharing;

    #[Locked]
    public int $dashboardId;

    public ?int $openEntryId = null;

    /** Hide stories this viewer has read. Remembered per dashboard in the session. */
    public bool $unreadOnly = false;

    /** Stories opened during this visit stay visible in unread-only mode until you leave. */
    public array $keep = [];

    public function mount(Dashboard $dashboard): void
    {
        $this->authorize('view', $dashboard);

        $this->dashboardId = $dashboard->id;
        $this->dashboardName = $dashboard->name;
        $this->unreadOnly = (bool) session("dashboards.{$dashboard->id}.unread", false);
    }

    public function updatedUnreadOnly(bool $value): void
    {
        session(["dashboards.{$this->dashboardId}.unread" => $value]);
        $this->keep = [];
        unset($this->contents);
    }

    // --- Data ---

    #[Computed]
    public function dashboard(): Dashboard
    {
        return Dashboard::with(['owner', 'team', 'widgets'])->findOrFail($this->dashboardId);
    }

    #[Computed]
    public function role(): ?string
    {
        return $this->dashboard->roleOf(Auth::user());
    }

    public function canEdit(): bool
    {
        return in_array($this->role, ['owner', 'editor'], true);
    }

    /** widget id => entries or CVEs */
    #[Computed]
    public function contents(): array
    {
        $content = app(WidgetContent::class);

        return $this->dashboard->widgets
            ->mapWithKeys(fn (DashboardWidget $w) => [$w->id => $content->for($w, Auth::user(), $this->unreadOnly, $this->keep)])
            ->all();
    }

    #[Computed]
    public function signals(): array
    {
        $ids = collect($this->contents)->flatten(1)->filter(fn ($item) => $item instanceof Entry)->pluck('id')->unique()->values()->all();

        return app(EntryQuery::class)->signalsFor($ids);
    }

    #[Computed]
    public function openEntry(): ?Entry
    {
        return $this->openEntryId ? Entry::with('feed')->find($this->openEntryId) : null;
    }

    // --- Reading ---

    public function open(int $entryId): void
    {
        if (! app(WidgetContent::class)->canShow($this->dashboard, $entryId)) {
            return;
        }

        $this->openEntryId = $entryId;
        $this->keep[] = $entryId;
        app(EntryStates::class)->markRead(Auth::user(), [$entryId]);
        $this->dispatch('unread-changed');
        unset($this->contents, $this->openEntry);

        Flux::modal('story')->show();
    }

    // --- Default ---

    public function isDefault(): bool
    {
        return Auth::user()->default_dashboard_id === $this->dashboardId;
    }

    /** The sidebar "Dashboards" link opens your default dashboard. */
    public function toggleDefault(): void
    {
        $this->authorize('view', $this->dashboard);

        $user = Auth::user();
        $user->forceFill(['default_dashboard_id' => $this->isDefault() ? null : $this->dashboardId])->save();

        $this->dispatch('dashboards-changed');
        Flux::toast(text: $this->isDefault()
            ? __('“:name” is now your default dashboard.', ['name' => $this->dashboard->name])
            : __('No default dashboard. The Dashboards link opens the overview.'));
    }
}; ?>

<div class="mx-auto w-full max-w-7xl space-y-6">
    @php($dashboard = $this->dashboard)

    {{-- Header --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <flux:breadcrumbs>
                <flux:breadcrumbs.item :href="route('dashboards.index')" wire:navigate>{{ __('Dashboards') }}</flux:breadcrumbs.item>
                <flux:breadcrumbs.item>{{ $dashboard->name }}</flux:breadcrumbs.item>
            </flux:breadcrumbs>
            <flux:heading size="xl" level="1" class="mt-2">{{ $dashboard->name }}</flux:heading>
            @if ($dashboard->isTeamDashboard())
                <flux:text class="mt-1" data-test="dashboard-team-label">
                    {{ __('Team :team', ['team' => $dashboard->team->name]) }}
                    · {{ match ($this->role) { 'owner' => __('you manage it'), 'editor' => __('you can edit'), default => __('view only') } }}
                </flux:text>
            @elseif ($this->role !== 'owner')
                <flux:text class="mt-1">{{ __('Shared by :name', ['name' => $dashboard->curatorName()]) }} · {{ $this->role === 'editor' ? __('you can edit') : __('view only') }}</flux:text>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button variant="ghost" icon="star" wire:click="toggleDefault" data-test="toggle-default"
                :icon:variant="$this->isDefault() ? 'solid' : 'outline'" @class(['text-amber-500!' => $this->isDefault()])
                :tooltip="$this->isDefault() ? __('Default dashboard (click to unset)') : __('Make this your default dashboard')"
                :aria-pressed="$this->isDefault() ? 'true' : 'false'" />
            <div class="me-2 flex items-center rounded-lg bg-zinc-100 p-0.5 dark:bg-zinc-800" data-test="unread-toggle">
                <flux:button size="sm" :variant="$unreadOnly ? 'subtle' : 'filled'" wire:click="$set('unreadOnly', false)" aria-pressed="{{ $unreadOnly ? 'false' : 'true' }}">{{ __('All') }}</flux:button>
                <flux:button size="sm" :variant="$unreadOnly ? 'filled' : 'subtle'" wire:click="$set('unreadOnly', true)" data-test="unread-only" aria-pressed="{{ $unreadOnly ? 'true' : 'false' }}">{{ __('Unread') }}</flux:button>
            </div>
            @if ($this->canEdit())
                @if ($editing)
                    <flux:button icon="plus" wire:click="newWidget" data-test="add-widget">{{ __('Add widget') }}</flux:button>
                @endif
                <flux:button :variant="$editing ? 'primary' : 'ghost'" :icon="$editing ? 'check' : 'pencil-square'" wire:click="toggleEditing" data-test="toggle-editing">
                    {{ $editing ? __('Done') : __('Edit') }}
                </flux:button>
            @endif
            @if ($this->role === 'owner')
                <flux:modal.trigger name="share">
                    <flux:button icon="share" data-test="share">{{ __('Share') }}</flux:button>
                </flux:modal.trigger>
                <flux:dropdown align="end">
                    <flux:button variant="ghost" icon="ellipsis-horizontal" data-test="dashboard-menu" :aria-label="__('Dashboard options')" />
                    <flux:menu>
                        <flux:modal.trigger name="rename"><flux:menu.item icon="pencil">{{ __('Rename') }}</flux:menu.item></flux:modal.trigger>
                        <flux:menu.item icon="trash" variant="danger" wire:click="deleteDashboard"
                            wire:confirm="{{ __('Delete this dashboard for everyone it is shared with?') }}">{{ __('Delete dashboard') }}</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            @elseif ($this->isDirectMember())
                <flux:button variant="ghost" icon="arrow-right-start-on-rectangle" wire:click="leave"
                    wire:confirm="{{ __('Remove this dashboard from your list?') }}">{{ __('Leave') }}</flux:button>
            @endif
        </div>
    </div>

    {{-- Widgets --}}
    @if ($dashboard->widgets->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 p-12 text-center dark:border-zinc-700">
            <flux:icon.squares-plus class="mx-auto size-8 text-zinc-400" />
            <flux:heading class="mt-3">{{ __('This dashboard is empty') }}</flux:heading>
            @if ($this->canEdit())
                <flux:button class="mt-4" icon="plus" wire:click="newWidget">{{ __('Add a widget') }}</flux:button>
            @endif
        </div>
    @endif

    {{--
        Viewing: a CSS grid placed from each widget's x, y, w, h. Editing: gridstack moves and resizes the same
        widgets (dashboard-grid.js) and owns their place attributes (wire:ignore.self), so the grid is re-created
        whenever the stored layout changes (added, removed or resized from a menu).
    --}}
    <div class="dash-grid-wrap">
        @if ($editing)
            <div class="grid-stack dash-edit" x-data="dashboardGrid" wire:ignore.self data-test="widget-grid"
                wire:key="widgets-edit-{{ md5($dashboard->widgets->map(fn ($w) => implode(',', $w->layout()))->implode(';')) }}">
                @foreach ($dashboard->widgets as $widget)
                    @php($items = $this->contents[$widget->id] ?? collect())
                    <div class="grid-stack-item" wire:key="gs-{{ $widget->id }}" wire:ignore.self
                        gs-id="{{ $widget->id }}" gs-x="{{ $widget->x }}" gs-y="{{ $widget->y }}" gs-w="{{ $widget->w }}" gs-h="{{ $widget->h }}"
                        gs-min-h="{{ \App\Services\Dashboards\Layout::MIN_H }}" gs-max-h="{{ \App\Services\Dashboards\Layout::MAX_H }}">
                        <div class="grid-stack-item-content">
                            @include('partials.dashboards.widget')
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <div class="dash-grid" wire:key="widgets-view" data-test="widget-grid">
                @foreach ($dashboard->widgets as $widget)
                    @php($items = $this->contents[$widget->id] ?? collect())
                    <div class="dash-cell" wire:key="cell-{{ $widget->id }}" style="--x: {{ $widget->x }}; --y: {{ $widget->y }}; --w: {{ $widget->w }}; --h: {{ $widget->h }}">
                        @include('partials.dashboards.widget')
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Story --}}
    <flux:modal name="story" class="w-full max-w-3xl" x-on:close="$wire.set('openEntryId', null)">
        @if ($entry = $this->openEntry)
            <x-reader.article :entry="$entry" :signals="$this->signals[$entry->id] ?? app(\App\Services\Reader\EntryQuery::class)->signalsFor([$entry->id])[$entry->id]" class="!px-0 !py-2" />
        @endif
    </flux:modal>

    {{-- Widget editor, sharing and settings --}}
    @include('partials.dashboards.widget-editor')
    @include('partials.dashboards.sharing')
</div>
