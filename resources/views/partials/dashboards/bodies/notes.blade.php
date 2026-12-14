{{-- Recent notes on stories. Never on public links (a private widget type). --}}
@forelse ($items as $note)
    <button type="button" wire:click="open({{ $note->entry_id }})" wire:key="w{{ $widget->id }}-n{{ $note->id }}"
        class="block w-full px-4 py-2.5 text-start hover:bg-zinc-50 dark:hover:bg-zinc-800">
        <span class="flex items-center gap-1.5 text-[0.7rem] font-medium tracking-wide text-zinc-500 uppercase">
            <span class="truncate">{{ $note->user?->name }}</span>
            <span>&middot;</span>
            <span class="shrink-0 normal-case">{{ $note->updated_at->shortRelativeToNowDiffForHumans() }}</span>
        </span>
        <span class="mt-0.5 block font-serif leading-snug font-semibold text-zinc-900 dark:text-zinc-50">{{ $note->entry?->title ?? __('Untitled') }}</span>
        <span class="mt-0.5 line-clamp-2 block text-sm text-zinc-600 dark:text-zinc-300">{{ $note->body }}</span>
    </button>
@empty
    <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ __('No notes yet.') }}</p>
@endforelse
