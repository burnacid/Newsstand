{{-- Stories (feed, folder, search, tag, starred, later, top, watchlist). $public: link out instead of opening here. --}}
@forelse ($items as $item)
    @if ($public)
        <a href="{{ $item->url }}" target="_blank" rel="noopener noreferrer" class="block px-4 py-2.5 hover:bg-zinc-50 dark:hover:bg-zinc-800">
    @else
        <button type="button" wire:click="open({{ $item->id }})" wire:key="w{{ $widget->id }}-e{{ $item->id }}"
            class="block w-full px-4 py-2.5 text-start hover:bg-zinc-50 dark:hover:bg-zinc-800">
    @endif
        <span class="flex items-center gap-1.5 text-[0.7rem] font-medium tracking-wide text-zinc-500 uppercase">
            <span class="truncate">{{ $item->feed->displayTitle() }}</span>
            <span>&middot;</span>
            <span class="shrink-0 normal-case">{{ $item->published_at->shortRelativeToNowDiffForHumans() }}</span>
            @if ($widget->type === 'top' && ($item->top_sources ?? 1) > 1)
                <flux:badge size="sm" color="emerald" icon="newspaper">{{ $item->top_sources }}</flux:badge>
            @endif
        </span>
        <span @class(['mt-0.5 block font-serif leading-snug', 'font-semibold text-zinc-900 dark:text-zinc-50' => $public || ! $item->isRead(), 'text-zinc-500 dark:text-zinc-400' => ! $public && $item->isRead()])>
            {{ $item->title ?? __('Untitled') }}
        </span>
        <x-reader.signals :signals="array_merge($this->signals[$item->id] ?? [], ['sources' => 1])" class="mt-1" />
    @if ($public)
        </a>
    @else
        </button>
    @endif
@empty
    <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ ! $public && $unreadOnly ? __('All caught up here.') : __('Nothing here yet.') }}</p>
@endforelse
