{{-- One widget on the dashboard page: $widget and its $items. --}}
<section wire:key="widget-{{ $widget->id }}" wire:sort:item="{{ $widget->id }}"
    @class(['flex flex-col rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-800/60', 'md:col-span-2' => $widget->size !== 'normal', 'xl:col-span-3' => $widget->size === 'full', 'ring-2 ring-emerald-500/30' => $editing])>
    <header class="flex items-center gap-2 border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
        @if ($editing)
            <span class="cursor-grab text-zinc-400" wire:sort:handle><flux:icon.bars-2 variant="micro" /></span>
        @endif
        <flux:icon :name="$widget->icon()" variant="micro" class="text-emerald-700 dark:text-emerald-400" />
        <h2 class="min-w-0 flex-1 truncate font-serif text-lg font-semibold">{{ $this->widgetTitle($widget) }}</h2>
        @if ($widget->type === 'cves')
            <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400" data-test="widget-window">{{ $widget->days() === 1 ? __('24h') : __(':countd', ['count' => $widget->days()]) }}</span>
        @endif
        @if ($editing)
            <flux:dropdown align="end">
                <flux:button size="xs" variant="subtle" icon="arrows-pointing-out" :aria-label="__('Size')" :title="__('Size')" data-test="widget-size" />
                <flux:menu>
                    @foreach (['normal' => __('Normal'), 'wide' => __('Wide'), 'full' => __('Full width')] as $size => $label)
                        <flux:menu.item wire:click="resizeWidget({{ $widget->id }}, '{{ $size }}')" :icon="$widget->size === $size ? 'check' : null" data-test="widget-size-{{ $size }}">{{ $label }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
            <flux:button size="xs" variant="subtle" icon="cog-6-tooth" wire:click="editWidget({{ $widget->id }})" :tooltip="__('Configure')" />
            <flux:button size="xs" variant="subtle" icon="trash" wire:click="removeWidget({{ $widget->id }})" wire:confirm="{{ __('Remove this widget?') }}" :tooltip="__('Remove')" />
        @endif
    </header>

    <div class="flex-1 divide-y divide-zinc-100 dark:divide-zinc-700/60">
        @if ($widget->type === 'cves')
            @forelse ($items as $cve)
                <a href="{{ route('security.cve', $cve->cve_id) }}" wire:navigate class="flex items-center gap-2 px-4 py-2.5 hover:bg-zinc-50 dark:hover:bg-zinc-800">
                    <span class="font-mono text-xs font-medium">{{ $cve->cve_id }}</span>
                    @if ($cve->cvss_score !== null)
                        <flux:badge size="sm" :color="$cve->color()">{{ number_format($cve->cvss_score, 1) }}</flux:badge>
                    @endif
                    @if ($cve->in_kev)
                        <flux:badge size="sm" color="red" variant="solid" icon="fire">{{ __('Exploited') }}</flux:badge>
                    @endif
                    <span class="min-w-0 flex-1 truncate text-xs text-zinc-500">{{ $cve->kev_product ? $cve->kev_vendor.' '.$cve->kev_product : \Illuminate\Support\Str::limit($cve->description, 60) }}</span>
                    <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ trans_choice(':count story|:count stories', $cve->stories) }}</span>
                </a>
            @empty
                <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ $widget->days() === 1 ? __('No vulnerabilities in the last 24 hours.') : __('No vulnerabilities in the last :count days.', ['count' => $widget->days()]) }}</p>
            @endforelse
        @else
            @forelse ($items as $item)
                <button type="button" wire:click="open({{ $item->id }})" wire:key="w{{ $widget->id }}-e{{ $item->id }}"
                    class="block w-full px-4 py-2.5 text-start hover:bg-zinc-50 dark:hover:bg-zinc-800">
                    <span class="flex items-center gap-1.5 text-[0.7rem] font-medium tracking-wide text-zinc-500 uppercase">
                        <span class="truncate">{{ $item->feed->displayTitle() }}</span>
                        <span>&middot;</span>
                        <span class="shrink-0 normal-case">{{ $item->published_at->shortRelativeToNowDiffForHumans() }}</span>
                        @if ($widget->type === 'top' && ($item->top_sources ?? 1) > 1)
                            <flux:badge size="sm" color="emerald" icon="newspaper">{{ $item->top_sources }}</flux:badge>
                        @endif
                    </span>
                    <span @class(['mt-0.5 block font-serif leading-snug', 'font-semibold text-zinc-900 dark:text-zinc-50' => ! $item->isRead(), 'text-zinc-500 dark:text-zinc-400' => $item->isRead()])>
                        {{ $item->title ?? __('Untitled') }}
                    </span>
                    <x-reader.signals :signals="array_merge($this->signals[$item->id] ?? [], ['sources' => 1])" class="mt-1" />
                </button>
            @empty
                <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ $unreadOnly ? __('All caught up here.') : __('Nothing here yet.') }}</p>
            @endforelse
        @endif
    </div>
</section>
