{{-- Vulnerabilities (cves: mentioned in the window; kev: newest in the CISA KEV catalog). --}}
@forelse ($items as $cve)
    <a href="{{ $public ? $cve->nvdUrl() : route('security.cve', $cve->cve_id) }}"
        @if ($public) target="_blank" rel="noopener noreferrer" @else wire:navigate @endif
        class="flex flex-wrap items-center gap-x-2 gap-y-1 px-4 py-2.5 hover:bg-zinc-50 dark:hover:bg-zinc-800" data-test="cve-{{ $cve->cve_id }}">
        <span class="shrink-0 font-mono text-xs font-medium whitespace-nowrap">{{ $cve->cve_id }}</span>
        @if ($cve->cvss_score !== null)
            <flux:badge size="sm" :color="$cve->color()">{{ number_format($cve->cvss_score, 1) }}</flux:badge>
        @endif
        @if ($cve->in_kev && $widget->type === 'cves')
            <flux:badge size="sm" color="red" variant="solid" icon="fire">{{ __('Exploited') }}</flux:badge>
        @endif
        @if ($cve->kev_ransomware)
            <flux:badge size="sm" color="red" :title="__('Known to be used in ransomware campaigns')">{{ __('Ransomware') }}</flux:badge>
        @endif
        @if ($cve->epssLikely())
            <flux:badge size="sm" :color="$cve->epssColor()" :title="__(':chance chance of exploitation in the next 30 days (FIRST EPSS)', ['chance' => $cve->epssLabel()])">EPSS {{ $cve->epssLabel() }}</flux:badge>
        @endif
        <span class="min-w-24 flex-1 truncate text-xs text-zinc-500">{{ $cve->kev_product ? $cve->kev_vendor.' '.$cve->kev_product : \Illuminate\Support\Str::limit($cve->description, 60) }}</span>
        @if ($widget->type === 'kev')
            <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400" @if ($cve->kev_due_on) title="{{ __('Fix by :date (CISA due date)', ['date' => $cve->kev_due_on->isoFormat('D MMM YYYY')]) }}" @endif>{{ $cve->kev_added_on?->isoFormat('D MMM') }}</span>
        @elseif ($cve->stories ?? false)
            <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ trans_choice(':count story|:count stories', $cve->stories) }}</span>
        @endif
    </a>
@empty
    <p class="px-4 py-6 text-center text-sm text-zinc-500">
        @if ($widget->type === 'kev')
            {{ $widget->days() === 1 ? __('Nothing added to KEV in the last 24 hours.') : __('Nothing added to KEV in the last :count days.', ['count' => $widget->days()]) }}
        @else
            {{ $widget->days() === 1 ? __('No vulnerabilities in the last 24 hours.') : __('No vulnerabilities in the last :count days.', ['count' => $widget->days()]) }}
        @endif
    </p>
@endforelse
