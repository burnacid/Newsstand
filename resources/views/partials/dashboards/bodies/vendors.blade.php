{{-- Vendors most often affected by CVEs in the news. --}}
@php($most = max(1, (int) $items->max('cves')))
@forelse ($items as $row)
    @if ($public)
        <div class="relative flex items-center gap-2 px-4 py-2.5">
    @else
        <a href="{{ route('security', ['filter' => 'mentioned', 'days' => $widget->days() <= 7 ? 7 : ($widget->days() <= 30 ? 30 : 90), 'q' => $row->vendor]) }}" wire:navigate
            class="relative flex items-center gap-2 px-4 py-2.5 hover:bg-zinc-50 dark:hover:bg-zinc-800">
    @endif
        <span class="absolute inset-y-1 start-0 rounded-e bg-emerald-600/10 dark:bg-emerald-400/10" style="width: {{ round($row->cves / $most * 100) }}%" aria-hidden="true"></span>
        <span class="relative min-w-0 flex-1 truncate text-sm font-medium">{{ \Illuminate\Support\Str::ucfirst($row->vendor) }}</span>
        @if ($row->kev > 0)
            <flux:badge size="sm" color="red" variant="solid" icon="fire" class="relative">{{ $row->kev }}</flux:badge>
        @endif
        <span class="relative shrink-0 text-xs font-medium">{{ trans_choice(':count CVE|:count CVEs', $row->cves) }}</span>
        <span class="relative shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ trans_choice(':count story|:count stories', $row->stories) }}</span>
    @if ($public)
        </div>
    @else
        </a>
    @endif
@empty
    <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ __('No vulnerabilities with known vendors in this window.') }}</p>
@endforelse
