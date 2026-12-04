<?php

use App\Models\Cve;
use App\Models\Entry;
use App\Models\Feed;
use App\Services\Reader\EntryQuery;
use App\Services\Reader\ReaderSource;
use App\Services\Watchlist\WatchlistMatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Everything Newsstand knows about one CVE: scores, exploitation, affected
 * products, and every story about it in the viewer's feeds.
 */
new #[Title('Vulnerability')] class extends Component {
    #[Locked]
    public int $cveRowId;

    public function mount(string $cveId): void
    {
        $cve = Cve::where('cve_id', strtoupper($cveId))->first();

        abort_if($cve === null, 404);

        $this->cveRowId = $cve->id;
    }

    #[Computed]
    public function cve(): Cve
    {
        return Cve::with('products')->findOrFail($this->cveRowId);
    }

    /** Stories about this CVE that the viewer can read, newest first. */
    #[Computed]
    public function stories(): Collection
    {
        return $this->mentions()->reject(fn ($entry) => $entry->feed->isAdvisory())->values();
    }

    /** Posts from advisory feeds (vendors, CERTs) about this CVE, listed above the press coverage. */
    #[Computed]
    public function advisories(): Collection
    {
        return $this->mentions()->filter(fn ($entry) => $entry->feed->isAdvisory())->values();
    }

    #[Computed]
    public function mentions(): Collection
    {
        return app(EntryQuery::class)
            ->for(Auth::user(), ReaderSource::all())
            ->whereIn('entries.id', DB::table('cve_entry')->select('entry_id')->where('cve_id', $this->cveRowId))
            ->with('feed:id,title,url,kind')
            ->limit(100)
            ->get();
    }

    /**
     * What happened to this CVE, oldest first: published, first story and first advisory in the viewer's feeds,
     * scored by NVD, added to CISA KEV, CISA's fix deadline (which may still be ahead).
     *
     * @return Collection<int, array{key: string, rank: int, at: CarbonInterface, time: bool, icon: string, tone: string, title: string, detail: string|null, href: string|null, future: bool}>
     */
    #[Computed]
    public function timeline(): Collection
    {
        $cve = $this->cve;
        $events = collect();
        $add = fn (string $key, int $rank, ?CarbonInterface $at, string $icon, string $tone, string $title, ?string $detail = null, ?string $href = null, bool $time = false) => $at && $events->push([
            'key' => $key, 'rank' => $rank, 'at' => $at, 'time' => $time, 'icon' => $icon, 'tone' => $tone,
            'title' => $title, 'detail' => $detail, 'href' => $href, 'future' => $at->isFuture(),
        ]);

        $add('published', 1, $cve->published_at, 'document-text', 'zinc', __('Published as a CVE'));

        $first = fn (bool $advisory): ?Entry => app(EntryQuery::class)
            ->for(Auth::user(), ReaderSource::all())
            ->whereIn('entries.id', DB::table('cve_entry')->select('entry_id')->where('cve_id', $this->cveRowId))
            ->when($advisory, fn ($q) => $q->whereIn('entries.feed_id', Feed::advisoryIds()), fn ($q) => $q->whereNotIn('entries.feed_id', Feed::advisoryIds()))
            ->with('feed:id,title,url,kind')
            ->reorder()
            ->orderBy('entries.published_at')
            ->orderBy('entries.id')
            ->first();

        if ($advisory = $first(true)) {
            $add('advisory', 2, $advisory->published_at, 'shield-check', 'emerald', __('Advisory from :feed', ['feed' => $advisory->feed->displayTitle()]),
                $advisory->title, route('reader', ['show' => 'all', 'e' => $advisory->id]), time: true);
        }

        if ($story = $first(false)) {
            $add('story', 2, $story->published_at, 'newspaper', 'emerald', __('First in your feeds: :feed', ['feed' => $story->feed->displayTitle()]),
                $story->title, route('reader', ['show' => 'all', 'e' => $story->id]), time: true);
        }

        if ($cve->cvss_score !== null) {
            $add('scored', 3, $cve->scored_at, 'chart-bar', $cve->color(), __('Scored by NVD: :severity :score', ['severity' => ucfirst((string) $cve->severity), 'score' => number_format($cve->cvss_score, 1)]));
        }

        $add('kev', 4, $cve->kev_added_on, 'fire', 'red', __('Added to CISA’s Known Exploited Vulnerabilities'),
            $cve->published_at && $cve->kev_added_on ? trans_choice(':count day after it was published|:count days after it was published', (int) $cve->published_at->startOfDay()->diffInDays($cve->kev_added_on->startOfDay())) : null);

        $add('due', 5, $cve->kev_due_on, 'calendar', 'red', __('CISA’s fix deadline for US federal agencies'),
            $cve->kev_due_on?->isFuture() ? __('In :time', ['time' => $cve->kev_due_on->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE)]) : null);

        return $events->sortBy(fn (array $e) => $e['at']->format('Y-m-d').$e['rank'])->values();
    }

    #[Computed]
    public function onWatchlist(): bool
    {
        return app(WatchlistMatcher::class)->cveIdsFor(Auth::user())->contains($this->cveRowId);
    }

    /** vendor => product names */
    #[Computed]
    public function productsByVendor(): Collection
    {
        return $this->cve->products
            ->groupBy('vendor_key')
            ->map(fn (Collection $rows) => ['vendor' => $rows->first()->vendor, 'products' => $rows->pluck('product')->unique()->values()])
            ->sortBy('vendor', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }
}; ?>

<div class="mx-auto w-full max-w-4xl space-y-8">
    @php($cve = $this->cve)

    <div>
        <flux:breadcrumbs>
            <flux:breadcrumbs.item :href="route('security')" wire:navigate>{{ __('Vulnerabilities') }}</flux:breadcrumbs.item>
            <flux:breadcrumbs.item>{{ $cve->cve_id }}</flux:breadcrumbs.item>
        </flux:breadcrumbs>

        <div class="mt-3 flex flex-wrap items-center gap-3">
            <h1 class="font-mono text-3xl font-semibold tracking-tight">{{ $cve->cve_id }}</h1>
            @if ($cve->cvss_score !== null)
                <flux:badge :color="$cve->color()">{{ ucfirst($cve->severity) }} {{ number_format($cve->cvss_score, 1) }}</flux:badge>
            @else
                <flux:badge color="zinc">{{ __('Not scored yet') }}</flux:badge>
            @endif
            @if ($cve->in_kev)
                <flux:badge color="red" variant="solid" icon="fire">{{ __('Actively exploited') }}</flux:badge>
            @elseif ($cve->epssLikely())
                <flux:badge :color="$cve->epssColor()" icon="arrow-trending-up">{{ __('Likely to be exploited') }}</flux:badge>
            @endif
            @if ($this->onWatchlist)
                <flux:badge color="violet" icon="eye" data-test="cve-on-watchlist">{{ __('On your watchlist') }}</flux:badge>
            @endif
        </div>

        @if ($cve->kev_name)
            <p class="mt-3 font-serif text-xl">{{ $cve->kev_name }}</p>
        @endif
        @if ($cve->description)
            <p class="mt-3 leading-relaxed text-zinc-700 dark:text-zinc-300">{{ $cve->description }}</p>
        @endif

        <div class="mt-4 flex flex-wrap gap-2">
            <flux:button size="sm" icon:trailing="arrow-top-right-on-square" :href="$cve->nvdUrl()" target="_blank" rel="noopener noreferrer">{{ __('NVD') }}</flux:button>
            <flux:button size="sm" variant="ghost" icon="magnifying-glass" :href="route('reader', ['show' => 'all', 'q' => $cve->cve_id])" wire:navigate>{{ __('Search stories') }}</flux:button>
        </div>
    </div>

    <div class="grid gap-4 md:grid-cols-2">
        @if ($cve->in_kev)
            <flux:card class="space-y-2 border-red-200 dark:border-red-900/60">
                <flux:heading class="flex items-center gap-2"><flux:icon.fire variant="mini" class="text-red-600" /> {{ __('CISA: known exploited') }}</flux:heading>
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                    @if ($cve->kev_vendor)<dt class="text-zinc-500">{{ __('Product') }}</dt><dd>{{ $cve->kev_vendor }} {{ $cve->kev_product }}</dd>@endif
                    @if ($cve->kev_added_on)<dt class="text-zinc-500">{{ __('Added') }}</dt><dd>{{ $cve->kev_added_on->isoFormat('D MMMM YYYY') }}</dd>@endif
                    @if ($cve->kev_due_on)<dt class="text-zinc-500">{{ __('Fix deadline') }}</dt><dd>{{ $cve->kev_due_on->isoFormat('D MMMM YYYY') }}</dd>@endif
                    <dt class="text-zinc-500">{{ __('Ransomware') }}</dt><dd>{{ $cve->kev_ransomware ? __('Known to be used') : __('Not known') }}</dd>
                </dl>
            </flux:card>
        @endif

        <flux:card class="space-y-2">
            <flux:heading>{{ __('Severity') }}</flux:heading>
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                <dt class="text-zinc-500">{{ __('CVSS') }}</dt><dd>{{ $cve->cvss_score !== null ? number_format($cve->cvss_score, 1).' ('.ucfirst($cve->severity).')' : __('not scored yet') }}</dd>
                @if ($cve->cvss_vector)<dt class="text-zinc-500">{{ __('Vector') }}</dt><dd class="font-mono text-xs break-all">{{ $cve->cvss_vector }}</dd>@endif
                @if ($cve->published_at)<dt class="text-zinc-500">{{ __('Published') }}</dt><dd>{{ $cve->published_at->isoFormat('D MMMM YYYY') }}</dd>@endif
                <dt class="text-zinc-500">{{ __('Checked') }}</dt><dd>{{ $cve->nvd_checked_at?->diffForHumans() ?? __('not yet') }}</dd>
                <dt class="text-zinc-500"><abbr title="{{ __('Exploit Prediction Scoring System, by FIRST') }}" class="no-underline">EPSS</abbr></dt>
                <dd data-test="cve-epss">
                    @if ($cve->epss_score !== null)
                        <span @class(['font-medium', 'text-red-700 dark:text-red-400' => $cve->epss_score >= 0.5, 'text-amber-700 dark:text-amber-400' => $cve->epssLikely() && $cve->epss_score < 0.5])>{{ $cve->epssLabel() }}</span>
                        {{ __('chance of exploitation in the next 30 days') }}
                        @if ($cve->epss_percentile !== null)
                            <span class="text-zinc-500">· {{ __('higher than :percentile% of CVEs', ['percentile' => floor($cve->epss_percentile * 100)]) }}</span>
                        @endif
                    @else
                        {{ $cve->epss_checked_at ? __('no score from FIRST yet') : __('not checked yet') }}
                    @endif
                </dd>
            </dl>
        </flux:card>
    </div>

    @if ($this->timeline->isNotEmpty())
        <section class="space-y-3" data-test="cve-timeline">
            <flux:heading size="lg">{{ __('Timeline') }}</flux:heading>
            <ol class="relative space-y-4 border-s border-zinc-200 ps-6 dark:border-zinc-700">
                @foreach ($this->timeline as $event)
                    <li class="relative" wire:key="event-{{ $event['key'] }}" data-test="timeline-{{ $event['key'] }}">
                        <span @class([
                            'absolute -start-[2.16rem] top-0 flex size-5 items-center justify-center rounded-full ring-4 ring-white dark:ring-zinc-900',
                            'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300' => $event['tone'] === 'red',
                            'bg-orange-100 text-orange-700 dark:bg-orange-950 dark:text-orange-300' => $event['tone'] === 'orange',
                            'bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300' => $event['tone'] === 'amber',
                            'bg-lime-100 text-lime-700 dark:bg-lime-950 dark:text-lime-300' => $event['tone'] === 'lime',
                            'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' => $event['tone'] === 'emerald',
                            'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300' => ! in_array($event['tone'], ['red', 'orange', 'amber', 'lime', 'emerald'], true),
                            'border border-dashed border-current' => $event['future'],
                        ])>
                            <flux:icon :name="$event['icon']" variant="micro" class="size-3" />
                        </span>
                        <div class="text-xs text-zinc-500">
                            {{ $event['at']->isoFormat($event['time'] ? 'D MMM YYYY, HH:mm' : 'D MMM YYYY') }}
                            @if ($event['future'])
                                · <span class="font-medium text-red-700 dark:text-red-400">{{ __('upcoming') }}</span>
                            @endif
                        </div>
                        <div class="text-sm font-medium">{{ $event['title'] }}</div>
                        @if ($event['detail'])
                            @if ($event['href'])
                                <a href="{{ $event['href'] }}" wire:navigate class="text-sm text-zinc-600 hover:underline dark:text-zinc-300">{{ $event['detail'] }}</a>
                            @else
                                <div class="text-sm text-zinc-600 dark:text-zinc-300">{{ $event['detail'] }}</div>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    @if ($this->productsByVendor->isNotEmpty())
        <section class="space-y-3">
            <flux:heading size="lg">{{ __('Affected products') }}</flux:heading>
            <div class="flex flex-wrap gap-2">
                @foreach ($this->productsByVendor->take(30) as $group)
                    <div class="rounded-lg border border-zinc-200 px-3 py-2 text-sm dark:border-zinc-700">
                        <span class="font-medium">{{ \Illuminate\Support\Str::title($group['vendor']) }}</span>
                        <span class="text-zinc-500">· {{ $group['products']->take(6)->implode(', ') }}@if ($group['products']->count() > 6) {{ __('and :n more', ['n' => $group['products']->count() - 6]) }}@endif</span>
                    </div>
                @endforeach
            </div>
            <flux:text size="sm">
                <flux:link :href="route('watchlist')" wire:navigate>{{ __('Add a product to your watchlist') }}</flux:link>
                {{ __('to be told about vulnerabilities like this.') }}
            </flux:text>
        </section>
    @endif

    @if ($this->advisories->isNotEmpty())
        <section class="space-y-3" data-test="cve-advisories">
            <flux:heading size="lg">{{ trans_choice('Advisory|Advisories', $this->advisories->count()) }}</flux:heading>
            <ul class="space-y-2">
                @foreach ($this->advisories as $advisory)
                    <li class="flex flex-wrap items-baseline gap-x-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" wire:key="advisory-{{ $advisory->id }}">
                        <flux:icon.shield-check variant="micro" class="self-center text-emerald-600 dark:text-emerald-400" />
                        <span class="text-sm font-medium">{{ $advisory->feed->displayTitle() }}</span>
                        <span class="text-xs text-zinc-500">{{ $advisory->published_at->isoFormat('D MMM YYYY') }}</span>
                        <a href="{{ route('reader', ['show' => 'all', 'e' => $advisory->id]) }}" wire:navigate class="basis-full hover:underline">{{ $advisory->title }}</a>
                        @if ($advisory->url)
                            <flux:link :href="$advisory->url" target="_blank" rel="noopener noreferrer" class="text-xs">{{ __('Open the advisory') }}</flux:link>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="space-y-3">
        <flux:heading size="lg">{{ trans_choice(':count story in your feeds|:count stories in your feeds', $this->stories->count()) }}</flux:heading>
        <ol class="relative space-y-4 border-s border-zinc-200 ps-6 dark:border-zinc-700">
            @forelse ($this->stories as $story)
                <li class="relative" wire:key="story-{{ $story->id }}">
                    <span class="absolute -start-[1.81rem] top-1.5 size-3 rounded-full border-2 border-white bg-emerald-600 dark:border-zinc-900"></span>
                    <div class="text-xs text-zinc-500">{{ $story->published_at->isoFormat('D MMM YYYY, HH:mm') }} · {{ $story->feed->displayTitle() }}</div>
                    <a href="{{ route('reader', ['show' => 'all', 'e' => $story->id]) }}" wire:navigate class="font-serif text-lg leading-snug hover:underline">{{ $story->title }}</a>
                </li>
            @empty
                <li class="text-sm text-zinc-500">{{ __('None of your feeds mention it yet.') }}</li>
            @endforelse
        </ol>
    </section>
</div>
