{{-- Watched products with their CVEs and stories in the window. --}}
@forelse ($items as $row)
    @if ($public)
        <div class="flex items-center gap-2 px-4 py-2.5">
    @else
        <a href="{{ route('watchlist') }}" wire:navigate class="flex items-center gap-2 px-4 py-2.5 hover:bg-zinc-50 dark:hover:bg-zinc-800">
    @endif
        <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ $row->label }}</span>
        @if ($row->kev > 0)
            <flux:badge size="sm" color="red" variant="solid" icon="fire">{{ $row->kev }}</flux:badge>
        @endif
        <span @class(['shrink-0 text-xs', 'text-zinc-500 dark:text-zinc-400' => $row->cves === 0, 'font-medium' => $row->cves > 0])>{{ trans_choice(':count CVE|:count CVEs', $row->cves) }}</span>
        <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ trans_choice(':count story|:count stories', $row->stories) }}</span>
    @if ($public)
        </div>
    @else
        </a>
    @endif
@empty
    <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ __('No products on the watchlist yet.') }}</p>
@endforelse
