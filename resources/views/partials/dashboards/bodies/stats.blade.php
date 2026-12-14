{{-- Counts for the window, as tiles. --}}
@php
    $labels = [
        'stories' => __('Stories'),
        'cves' => __('CVEs mentioned'),
        'critical' => __('Critical'),
        'exploited' => __('Exploited'),
        'watchlist' => __('Watchlist hits'),
    ];
    $securityDays = $widget->days() <= 7 ? 7 : ($widget->days() <= 30 ? 30 : 90);
    $links = [
        'cves' => route('security', ['filter' => 'mentioned', 'days' => $securityDays]),
        'critical' => route('security', ['filter' => 'critical', 'days' => $securityDays]),
        'exploited' => route('security', ['filter' => 'kev', 'days' => $securityDays]),
        'watchlist' => route('watchlist'),
    ];
@endphp
<div class="grid grid-cols-2 gap-px bg-zinc-100 sm:grid-cols-3 lg:grid-cols-5 dark:bg-zinc-700/60">
    @foreach ($items as $tile)
        @php($href = $public ? null : ($links[$tile->key] ?? null))
        <{{ $href ? 'a' : 'div' }} @if ($href) href="{{ $href }}" wire:navigate @endif data-test="stat-{{ $tile->key }}"
            class="bg-white px-4 py-3 dark:bg-zinc-800 {{ $href ? 'hover:bg-zinc-50 dark:hover:bg-zinc-700/60' : '' }}">
            <div @class(['font-serif text-3xl font-semibold tabular-nums', 'text-red-700 dark:text-red-400' => $tile->key === 'exploited' && $tile->value > 0])>{{ number_format($tile->value) }}</div>
            <div class="mt-0.5 text-xs font-medium tracking-wide text-zinc-500 uppercase">{{ $labels[$tile->key] ?? $tile->key }}</div>
        </{{ $href ? 'a' : 'div' }}>
    @endforeach
</div>
