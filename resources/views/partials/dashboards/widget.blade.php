{{-- One widget on the dashboard page: $widget and its $items. --}}
<section data-test="widget-{{ $widget->id }}"
    @class(['flex min-h-0 flex-col overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-800', 'ring-2 ring-emerald-500/30' => $editing])>
    <header class="flex shrink-0 items-center gap-2 border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
        @if ($editing)
            <span class="cursor-grab text-zinc-400 active:cursor-grabbing" data-grid-handle data-test="widget-handle" title="{{ __('Drag to move') }}"><flux:icon.arrows-pointing-out variant="micro" /></span>
        @endif
        <flux:icon :name="$widget->icon()" variant="micro" class="text-emerald-700 dark:text-emerald-400" />
        <h2 class="min-w-0 flex-1 truncate font-serif text-lg font-semibold">{{ $this->widgetTitle($widget) }}</h2>
        @if ($widget->isWindowed())
            <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400" data-test="widget-window">{{ $widget->days() === 1 ? __('24h') : __(':countd', ['count' => $widget->days()]) }}</span>
        @endif
        @if ($editing)
            <flux:dropdown align="end">
                <flux:button size="xs" variant="subtle" icon="view-columns" :aria-label="__('Size')" :tooltip="__('Size')" data-test="widget-size" />
                <flux:menu>
                    <flux:menu.group :heading="__('Width')">
                        @foreach (\App\Models\DashboardWidget::WIDTHS as $w)
                            <flux:menu.item wire:click="resizeWidget({{ $widget->id }}, {{ $w }}, null)" :icon="$widget->w === $w ? 'check' : null" data-test="widget-width-{{ $w }}">{{ \App\Models\DashboardWidget::widthLabel($w) }}</flux:menu.item>
                        @endforeach
                    </flux:menu.group>
                    <flux:menu.group :heading="__('Height')">
                        @foreach (\App\Models\DashboardWidget::HEIGHTS as $h)
                            <flux:menu.item wire:click="resizeWidget({{ $widget->id }}, null, {{ $h }})" :icon="$widget->h === $h ? 'check' : null" data-test="widget-height-{{ $h }}">{{ \App\Models\DashboardWidget::heightLabel($h) }}</flux:menu.item>
                        @endforeach
                    </flux:menu.group>
                </flux:menu>
            </flux:dropdown>
            <flux:button size="xs" variant="subtle" icon="cog-6-tooth" wire:click="editWidget({{ $widget->id }})" :tooltip="__('Configure')" />
            <flux:button size="xs" variant="subtle" icon="trash" wire:click="removeWidget({{ $widget->id }})" wire:confirm="{{ __('Remove this widget?') }}" :tooltip="__('Remove')" />
        @endif
    </header>

    <div @class(['min-h-0 flex-1 overflow-y-auto', 'divide-y divide-zinc-100 dark:divide-zinc-700/60' => ! in_array($widget->type, ['stats', 'note'], true)])>
        @include('partials.dashboards.bodies.'.$widget->bodyView(), ['public' => false])
    </div>
</section>
