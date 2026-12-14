<?php

use App\Jobs\FetchFeed;
use App\Models\Cve;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Setting;
use App\Models\User;
use App\Services\Maintenance\DatabaseStats;
use App\Services\Maintenance\EntryPruner;
use App\Services\Security\NvdClient;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Health · Administration')] class extends Component {
    public function mount(): void
    {
        $this->authorize('admin');
    }

    /** @return array{at: ?Carbon, ok: bool} */
    private function timestamp(string $key, int $okWithinMinutes): array
    {
        $value = Setting::get($key);
        $at = $value ? Carbon::parse($value) : null;

        return ['at' => $at, 'ok' => $at !== null && $at->greaterThan(now()->subMinutes($okWithinMinutes))];
    }

    #[Computed]
    public function checks(): array
    {
        $pendingJobs = rescue(fn () => Queue::size(), null, false);

        return [
            'scheduler' => $this->timestamp('scheduler.last_run_at', 3),
            'kev' => $this->timestamp('kev.last_synced_at', 36 * 60) + ['count' => Cve::where('in_kev', true)->count()],
            'queue' => ['driver' => config('queue.default'), 'pending' => $pendingJobs, 'ok' => $pendingJobs !== null && $pendingJobs < 500],
            'failed' => DB::table('failed_jobs')->count(),
            'feed_errors' => Feed::where('error_count', '>', 0)->whereHas('subscriptions')->count(),
            'nvd_pending' => Cve::whereNull('cvss_score')->whereHas('entries', fn ($q) => $q->where('published_at', '>=', now()->subDays(30)))->count(),
            'nvd_key' => (bool) config('newsstand.security.nvd_api_key'),
            'nvd_key_rejected' => NvdClient::keyRejected(),
            'backup' => $this->lastBackup(),
        ];
    }

    /** @return array{at: ?Carbon, ok: bool, daily: bool, bytes: int} */
    private function lastBackup(): array
    {
        $last = Setting::get('backup.last');
        $at = is_array($last) && isset($last['at']) ? Carbon::parse($last['at']) : null;
        $daily = (bool) config('newsstand.backup.daily');

        return [
            'at' => $at,
            'daily' => $daily,
            'bytes' => (int) (is_array($last) ? ($last['bytes'] ?? 0) : 0),
            // Nightly backups should be at most a day old; without them, any backup at all is fine.
            'ok' => $daily ? $at !== null && $at->greaterThan(now()->subHours(26)) : true,
        ];
    }

    #[Computed]
    public function totals(): array
    {
        return [
            __('Users') => User::count(),
            __('Feeds') => Feed::whereHas('subscriptions')->count(),
            __('Stories') => Entry::count(),
            __('CVEs in stories') => DB::table('cve_entry')->distinct()->count('cve_id'),
        ];
    }

    /** Database size, growth and pruning. */
    #[Computed]
    public function storage(): array
    {
        $stats = app(DatabaseStats::class);
        $history = $stats->history();
        $days = EntryPruner::retentionDays();

        return [
            'size' => $stats->size(),
            'tables' => $stats->tables(),
            'history' => $history,
            'growth' => $stats->growthPerDay($history),
            'feeds' => $stats->biggestFeeds(),
            'days' => $days,
            'retention_overridden' => Setting::get('retention_days') !== null,
            'last_prune' => EntryPruner::lastRun(),
            'due' => app(EntryPruner::class)->prunable($days)->count(),
            'oldest' => Entry::min('published_at'),
        ];
    }

    /**
     * Points for the size chart: by bytes when the database reports its size, otherwise by stories.
     *
     * x and y are in the chart's viewBox (CHART_WIDTH × CHART_HEIGHT); x follows the date, so missed days show as gaps.
     *
     * @return array{unit: string, line: string, points: list<array{label: string, text: string, x: float, y: float}>}
     */
    #[Computed]
    public function chart(): array
    {
        /** @var Collection<int, \App\Models\StorageSnapshot> $history */
        $history = $this->storage['history'];
        $bytes = $history->isNotEmpty() && $history->every(fn ($s) => $s->database_bytes !== null);
        $value = fn ($s) => $bytes ? (int) $s->database_bytes : $s->entries;

        if ($history->count() < 2) {
            return ['unit' => $bytes ? 'bytes' : 'stories', 'line' => '', 'points' => []];
        }

        $first = $history->first()->date;
        $span = max(1, $first->diffInDays($history->last()->date));
        $max = max(1, $history->max($value)) * 1.1; // headroom above the highest point

        $points = $history->map(fn ($s) => [
            'label' => $s->date->isoFormat('D MMM YYYY'),
            'text' => $bytes ? Number::fileSize($s->database_bytes, 1) : trans_choice(':count story|:count stories', $s->entries, ['count' => number_format($s->entries)]),
            'x' => round($first->diffInDays($s->date) / $span * self::CHART_WIDTH, 1),
            'y' => round(self::CHART_HEIGHT - $value($s) / $max * self::CHART_HEIGHT, 1),
        ])->values();

        return [
            'unit' => $bytes ? 'bytes' : 'stories',
            'line' => $points->map(fn ($p, $i) => ($i ? 'L' : 'M').$p['x'].' '.$p['y'])->implode(' '),
            'points' => $points->all(),
        ];
    }

    public const CHART_WIDTH = 600;

    public const CHART_HEIGHT = 160;

    #[Computed]
    public function failedJobs(): Collection
    {
        return DB::table('failed_jobs')->orderByDesc('failed_at')->limit(20)->get()->map(fn ($job) => (object) [
            'uuid' => $job->uuid,
            'name' => class_basename(json_decode($job->payload, true)['displayName'] ?? 'Job'),
            'error' => Str::limit(strtok((string) $job->exception, "\n"), 200),
            'failed_at' => Carbon::parse($job->failed_at),
        ]);
    }

    #[Computed]
    public function brokenFeeds(): Collection
    {
        return Feed::where('error_count', '>', 0)->whereHas('subscriptions')->withCount('subscriptions')
            ->orderByDesc('error_count')->limit(50)->get();
    }

    public function retryJob(string $uuid): void
    {
        $this->authorize('admin');
        Artisan::call('queue:retry', ['id' => [$uuid]]);
        unset($this->failedJobs, $this->checks);
        Flux::toast(text: __('Queued again.'));
    }

    public function forgetJob(string $uuid): void
    {
        $this->authorize('admin');
        Artisan::call('queue:forget', ['id' => $uuid]);
        unset($this->failedJobs, $this->checks);
    }

    public function flushFailed(): void
    {
        $this->authorize('admin');
        Artisan::call('queue:flush');
        unset($this->failedJobs, $this->checks);
    }

    public function retryFeed(int $id): void
    {
        $this->authorize('admin');
        FetchFeed::dispatch(Feed::findOrFail($id));
        Flux::toast(text: __('Fetch queued.'));
    }
}; ?>

<x-pages::admin.layout :heading="__('Health')" :subheading="__('Is everything running? Background work, data sources and feeds.')">
    @php($c = $this->checks)

    <div class="space-y-8">
        {{-- Status --}}
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @php($cards = [
                [__('Scheduler'), $c['scheduler']['ok'], $c['scheduler']['at'] ? __('last run :time', ['time' => $c['scheduler']['at']->diffForHumans()]) : __('never ran. Is `schedule:work` running?')],
                [__('Queue'), $c['queue']['ok'], $c['queue']['pending'] === null ? __('can’t reach the :driver queue', ['driver' => $c['queue']['driver']]) : trans_choice(':count job waiting (:driver)|:count jobs waiting (:driver)', $c['queue']['pending'], ['driver' => $c['queue']['driver']])],
                [__('Failed jobs'), $c['failed'] === 0, trans_choice(':count failed job|:count failed jobs', $c['failed'])],
                [__('CISA KEV'), $c['kev']['ok'], $c['kev']['at'] ? __(':count entries, synced :time', ['count' => number_format($c['kev']['count']), 'time' => $c['kev']['at']->diffForHumans()]) : __('not synced yet')],
                [__('NVD scores'), $c['nvd_pending'] < 50 && ! $c['nvd_key_rejected'], trans_choice(':count CVE waiting for a score|:count CVEs waiting for a score', $c['nvd_pending']).match (true) {
                    $c['nvd_key_rejected'] !== null => ' · '.__('NVD rejected the API key (:reason); looking up without it. Check NVD_API_KEY.', ['reason' => $c['nvd_key_rejected']]),
                    $c['nvd_key'] => '',
                    default => ' · '.__('no API key'),
                }],
                [__('Feeds'), $c['feed_errors'] === 0, trans_choice(':count feed with errors|:count feeds with errors', $c['feed_errors'])],
                [__('Backups'), $c['backup']['ok'], match (true) {
                    $c['backup']['at'] !== null => __('last :time (:size)', ['time' => $c['backup']['at']->diffForHumans(), 'size' => Number::fileSize($c['backup']['bytes'], 1)]).($c['backup']['daily'] ? '' : ' · '.__('nightly backups are off')),
                    $c['backup']['daily'] => __('none yet; the first runs tonight at 02:30'),
                    default => __('nightly backups are off (NEWSSTAND_BACKUP_DAILY)'),
                }],
            ])
            @foreach ($cards as [$label, $ok, $detail])
                <div class="flex items-start gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-800/60" data-test="health-card">
                    @if ($ok)
                        <flux:icon.check-circle class="mt-0.5 size-5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    @else
                        <flux:icon.exclamation-triangle class="mt-0.5 size-5 shrink-0 text-amber-500" />
                    @endif
                    <div class="min-w-0">
                        <div class="font-medium">{{ $label }}</div>
                        <div class="text-sm text-zinc-500 dark:text-zinc-400">{{ $detail }}</div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="flex flex-wrap gap-x-8 gap-y-2 text-sm text-zinc-600 dark:text-zinc-400">
            @foreach ($this->totals as $label => $count)
                <span><span class="font-serif text-xl font-semibold text-zinc-900 dark:text-zinc-100">{{ number_format($count) }}</span> {{ $label }}</span>
            @endforeach
            @if (config('queue.default') === 'redis')
                <flux:link href="/horizon" target="_blank" class="ms-auto">{{ __('Open Horizon') }}</flux:link>
            @endif
        </div>

        {{-- Storage --}}
        @php($s = $this->storage)
        <section class="space-y-4" data-test="storage">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <flux:heading>{{ __('Database') }}</flux:heading>
                <flux:link :href="route('admin.settings')" wire:navigate class="text-sm">{{ __('Change how long stories are kept') }}</flux:link>
            </div>

            <div class="flex flex-wrap gap-x-8 gap-y-2 text-sm text-zinc-600 dark:text-zinc-400">
                <span data-test="database-size">
                    @if ($s['size'] !== null)
                        <span class="font-serif text-xl font-semibold text-zinc-900 dark:text-zinc-100">{{ Number::fileSize($s['size'], 1) }}</span> {{ __('in use') }}
                    @else
                        {{ __('This database doesn’t report its size.') }}
                    @endif
                </span>
                @if ($s['growth'])
                    <span data-test="database-growth">
                        <span class="font-serif text-xl font-semibold text-zinc-900 dark:text-zinc-100">{{ $s['growth']['bytes'] !== null ? ($s['growth']['bytes'] < 0 ? '−' : '+').Number::fileSize(abs($s['growth']['bytes']), 1) : ($s['growth']['entries'] < 0 ? '−' : '+').number_format(abs($s['growth']['entries'])) }}</span>
                        {{ $s['growth']['bytes'] !== null ? __('a day') : __('stories a day') }}
                    </span>
                @endif
                <span>
                    <span class="font-serif text-xl font-semibold text-zinc-900 dark:text-zinc-100">{{ trans_choice(':count day|:count days', $s['days']) }}</span>
                    {{ __('kept') }}@if ($s['retention_overridden']) <span class="text-zinc-500">({{ __('set under Settings') }})</span>@endif
                </span>
                @if ($s['oldest'])
                    <span>{{ __('Oldest story: :date', ['date' => Carbon::parse($s['oldest'])->isoFormat('D MMM YYYY')]) }}</span>
                @endif
            </div>

            {{-- Size over time: one series, so no legend; hover snaps to the nearest day. --}}
            @php($chart = $this->chart)
            @php($points = $chart['points'])
            @if ($points !== [])
                @php($w = $this::CHART_WIDTH)
                @php($h = $this::CHART_HEIGHT)
                @php($line = $chart['line'])
                @php($lastPoint = $points[array_key_last($points)])
                <figure class="space-y-2" x-data="{ points: @js($points), i: null,
                        pick(e) {
                            const r = this.$refs.plot.getBoundingClientRect();
                            const x = (e.clientX - r.left) / r.width * {{ $w }};
                            this.i = this.points.reduce((best, p, n) => Math.abs(p.x - x) < Math.abs(this.points[best].x - x) ? n : best, 0);
                        } }">
                    <figcaption class="text-sm text-zinc-500 dark:text-zinc-400">
                        {{ $chart['unit'] === 'bytes' ? __('Database size, last :n days', ['n' => 90]) : __('Stories stored, last :n days', ['n' => 90]) }}
                    </figcaption>
                    <div class="relative">
                        <svg x-ref="plot" viewBox="0 0 {{ $w }} {{ $h }}" preserveAspectRatio="none" class="h-40 w-full touch-none overflow-visible text-emerald-600 dark:text-emerald-500"
                             role="img" aria-label="{{ __('Chart of the database size over time; the table below has the numbers.') }}"
                             @pointermove="pick($event)" @pointerdown="pick($event)" @pointerleave="i = null" data-test="storage-chart">
                            <line x1="0" y1="{{ $h }}" x2="{{ $w }}" y2="{{ $h }}" class="stroke-zinc-200 dark:stroke-zinc-700" stroke-width="1" vector-effect="non-scaling-stroke" />
                            <path d="{{ $line }} L{{ $w }} {{ $h }} L0 {{ $h }} Z" fill="currentColor" fill-opacity="0.1" />
                            <path d="{{ $line }}" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
                            {{-- Crosshair. x-show, not x-if: <template> doesn't work inside SVG. --}}
                            <line x-show="i !== null" :x1="i === null ? 0 : points[i].x" :x2="i === null ? 0 : points[i].x" x1="0" x2="0" y1="0" y2="{{ $h }}"
                                  class="stroke-zinc-400 dark:stroke-zinc-500" stroke-width="1" vector-effect="non-scaling-stroke" style="display: none" />
                            {{-- Wider than the 2px line: a dot on the hovered day --}}
                            <circle x-show="i !== null" :cx="i === null ? 0 : points[i].x" :cy="i === null ? 0 : points[i].y" r="4" cx="0" cy="0"
                                    fill="currentColor" class="stroke-white dark:stroke-zinc-800" stroke-width="2" vector-effect="non-scaling-stroke" style="display: none" />
                        </svg>
                        <div x-show="i !== null" x-cloak class="pointer-events-none absolute top-0 -translate-x-1/2 rounded-md border border-zinc-200 bg-white px-2 py-1 text-xs shadow-sm dark:border-zinc-700 dark:bg-zinc-800"
                             :style="i !== null && { left: Math.min(90, Math.max(10, points[i].x / {{ $w }} * 100)) + '%' }">
                            <div class="text-zinc-500 dark:text-zinc-400" x-text="i !== null && points[i].label"></div>
                            <div class="font-medium text-zinc-900 dark:text-zinc-100" x-text="i !== null && points[i].text"></div>
                        </div>
                        {{-- Value at the end of the line --}}
                        <div class="absolute -top-5 right-0 text-xs font-medium text-zinc-700 dark:text-zinc-300">{{ $lastPoint['text'] }}</div>
                    </div>
                    <div class="flex justify-between text-xs text-zinc-500 dark:text-zinc-400">
                        <span>{{ $points[0]['label'] }}</span>
                        <span>{{ $lastPoint['label'] }}</span>
                    </div>
                    <details class="text-sm">
                        <summary class="cursor-pointer text-zinc-500 dark:text-zinc-400">{{ __('Show as table') }}</summary>
                        <table class="mt-2 w-full max-w-md text-start">
                            <thead><tr class="text-xs text-zinc-500"><th class="py-1 text-start font-medium">{{ __('Date') }}</th><th class="py-1 text-end font-medium">{{ __('Size') }}</th><th class="py-1 text-end font-medium">{{ __('Stories') }}</th></tr></thead>
                            <tbody>
                                @foreach (array_reverse($s['history']->all()) as $snapshot)
                                    <tr class="border-t border-zinc-100 dark:border-zinc-700/60">
                                        <td class="py-1">{{ $snapshot->date->isoFormat('D MMM YYYY') }}</td>
                                        <td class="py-1 text-end tabular-nums">{{ $snapshot->database_bytes !== null ? Number::fileSize($snapshot->database_bytes, 1) : '–' }}</td>
                                        <td class="py-1 text-end tabular-nums">{{ number_format($snapshot->entries) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </details>
                </figure>
            @else
                <flux:text size="sm">{{ __('The growth chart fills in as the scheduler records the size each night.') }}</flux:text>
            @endif

            <div class="grid gap-6 lg:grid-cols-2">
                {{-- Biggest tables, largest first --}}
                @php($tables = $s['tables']->filter(fn ($t) => $t['bytes'] !== null))
                @if ($tables->isNotEmpty())
                    @php($largest = max(1, $tables->max('bytes')))
                    <div class="space-y-2" data-test="storage-tables">
                        <flux:heading size="sm">{{ __('Largest tables') }}</flux:heading>
                        @foreach ($tables as $table)
                            <div class="text-sm" title="{{ $table['name'] }}: {{ Number::fileSize($table['bytes'], 1) }}">
                                <div class="flex justify-between gap-3">
                                    <span class="truncate font-mono text-xs">{{ $table['name'] }}</span>
                                    <span class="shrink-0 tabular-nums text-zinc-600 dark:text-zinc-400">{{ Number::fileSize($table['bytes'], 1) }}</span>
                                </div>
                                <div class="mt-1 h-2 rounded-e bg-emerald-600 dark:bg-emerald-500" style="width: {{ max(1, round($table['bytes'] / $largest * 100, 1)) }}%"></div>
                            </div>
                        @endforeach
                    </div>
                @endif

                {{-- Feeds with the most stories --}}
                @if ($s['feeds']->isNotEmpty())
                    <div class="space-y-2" data-test="storage-feeds">
                        <flux:heading size="sm">{{ __('Feeds with the most stories') }}</flux:heading>
                        <ol class="space-y-1 text-sm">
                            @foreach ($s['feeds'] as $feed)
                                <li class="flex justify-between gap-3">
                                    <span class="truncate">{{ $feed->displayTitle() }}</span>
                                    <span class="shrink-0 tabular-nums text-zinc-600 dark:text-zinc-400">{{ number_format($feed->stories_count) }}</span>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @endif
            </div>

            {{-- Pruning --}}
            <div class="rounded-lg border border-zinc-200 p-3 text-sm text-zinc-600 dark:border-zinc-700 dark:text-zinc-400" data-test="prune-status">
                @if ($last = $s['last_prune'])
                    {{ __('Last cleanup :time: deleted :deleted older than :days days, kept :kept that someone starred, saved, tagged or wrote a note on.', [
                        'time' => $last['at']->diffForHumans(),
                        'deleted' => number_format($last['deleted']),
                        'days' => $last['days'],
                        'kept' => number_format($last['kept']),
                    ]) }}
                @else
                    {{ __('The nightly cleanup hasn’t run yet.') }}
                @endif
                {{ trans_choice('Tonight: about :count story to delete.|Tonight: about :count stories to delete.', $s['due'], ['count' => number_format($s['due'])]) }}
            </div>
        </section>

        {{-- Failed jobs --}}
        <section class="space-y-3">
            <div class="flex items-center justify-between">
                <flux:heading>{{ __('Failed jobs') }}</flux:heading>
                @if ($this->failedJobs->isNotEmpty())
                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="flushFailed" wire:confirm="{{ __('Delete all failed jobs?') }}">{{ __('Delete all') }}</flux:button>
                @endif
            </div>
            @forelse ($this->failedJobs as $job)
                <div class="flex items-start gap-3 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700" wire:key="job-{{ $job->uuid }}">
                    <div class="min-w-0 flex-1">
                        <div class="font-medium">{{ $job->name }} <span class="font-normal text-zinc-500">· {{ $job->failed_at->diffForHumans() }}</span></div>
                        <div class="truncate font-mono text-xs text-zinc-500" title="{{ $job->error }}">{{ $job->error }}</div>
                    </div>
                    <flux:button size="xs" variant="subtle" icon="arrow-path" wire:click="retryJob('{{ $job->uuid }}')" :tooltip="__('Retry')" />
                    <flux:button size="xs" variant="subtle" icon="x-mark" wire:click="forgetJob('{{ $job->uuid }}')" :tooltip="__('Delete')" />
                </div>
            @empty
                <flux:text>{{ __('No failed jobs.') }}</flux:text>
            @endforelse
        </section>

        {{-- Broken feeds --}}
        <section class="space-y-3">
            <flux:heading>{{ __('Feeds with errors') }}</flux:heading>
            @forelse ($this->brokenFeeds as $feed)
                <div class="flex items-start gap-3 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700" wire:key="feed-{{ $feed->id }}">
                    <div class="min-w-0 flex-1">
                        <div class="font-medium">{{ $feed->displayTitle() }}
                            <span class="font-normal text-zinc-500">· {{ trans_choice(':count error in a row|:count errors in a row', $feed->error_count) }} · {{ trans_choice(':count subscriber|:count subscribers', $feed->subscriptions_count) }}</span>
                        </div>
                        <div class="truncate text-xs text-zinc-500">{{ $feed->url }}</div>
                        <div class="text-xs text-red-600 dark:text-red-400">{{ $feed->last_error }}</div>
                    </div>
                    <flux:button size="xs" variant="subtle" icon="arrow-path" wire:click="retryFeed({{ $feed->id }})" :tooltip="__('Fetch now')" />
                </div>
            @empty
                <flux:text>{{ __('All feeds are fetching fine.') }}</flux:text>
            @endforelse
        </section>
    </div>
</x-pages::admin.layout>
