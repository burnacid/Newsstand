<?php

use App\Actions\Feeds\SubscribeToFeed;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\Team;
use App\Services\Feeds\AdvisoryCatalog;
use App\Services\Watchlist\WatchlistMatcher;
use App\Support\UrlNormalizer;
use Flux\Flux;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/*
 * Security advisory feeds to follow with one click (AdvisoryCatalog). On Manage feeds for yourself; on a team
 * page (teamId) for the whole team, by its owners and admins.
 */
new class extends Component {
    #[Locked]
    public ?int $teamId = null;

    public string $search = '';

    /** "advisories" (a folder of that name, made when needed), a folder id, or "" for no folder (personal only). */
    public string $folderChoice = 'advisories';

    public function mount(?int $teamId = null): void
    {
        $this->teamId = $teamId;

        if ($teamId !== null) {
            abort_unless($this->team?->isAdmin(Auth::user()), 403);
        }
    }

    #[Computed]
    public function team(): ?Team
    {
        return $this->teamId ? Team::find($this->teamId) : null;
    }

    /** @return HasMany<Folder, \App\Models\User|Team> */
    private function ownerFolders(): HasMany
    {
        return $this->team ? $this->team->folders() : Auth::user()->folders();
    }

    /** @return HasMany<Subscription, \App\Models\User|Team> */
    private function ownerSubscriptions(): HasMany
    {
        return $this->team ? $this->team->subscriptions() : Auth::user()->subscriptions();
    }

    #[Computed]
    public function folders(): Collection
    {
        return $this->ownerFolders()->orderBy('position')->get(['id', 'name']);
    }

    /** Feed URL hash → subscription id, for the catalog feeds already followed. */
    #[Computed]
    public function following(): Collection
    {
        $hashes = AdvisoryCatalog::all()->mapWithKeys(fn (array $feed) => [UrlNormalizer::hash($feed['url']) => $feed['key']]);

        return $this->ownerSubscriptions()
            ->join('feeds', 'feeds.id', '=', 'subscriptions.feed_id')
            ->whereIn('feeds.url_hash', $hashes->keys())
            ->pluck('subscriptions.id', 'feeds.url_hash')
            ->mapWithKeys(fn ($id, $hash) => [$hashes[$hash] => $id]);
    }

    /** Catalog feeds from vendors on the watchlist (yours and your teams', or the team's) that aren't followed yet. */
    #[Computed]
    public function suggestions(): Collection
    {
        $items = $this->team ? $this->team->watchlist()->get() : WatchlistMatcher::itemsFor(Auth::user())->get();
        $names = $items->flatMap(fn ($item) => [$item->vendor, $item->product, ...($item->aliases ?? [])]);

        return AdvisoryCatalog::forNames($names)->reject(fn (array $feed) => $this->following->has($feed['key']))->values();
    }

    /** The catalog grouped by type, filtered by the search box. */
    #[Computed]
    public function groups(): Collection
    {
        $needle = mb_strtolower(trim($this->search));

        return AdvisoryCatalog::all()
            ->filter(fn (array $feed) => $needle === '' || str_contains(mb_strtolower(implode(' ', [
                $feed['publisher'], $feed['name'], ...($feed['vendors'] ?? []),
            ])), $needle))
            ->groupBy('type')
            ->sortBy(fn ($feeds, $type) => array_search($type, array_keys(AdvisoryCatalog::TYPES), true));
    }

    public function follow(string $key, SubscribeToFeed $subscribe): void
    {
        $this->authorizeOwner();
        $feed = AdvisoryCatalog::find($key);
        abort_if($feed === null, 404);

        $subscription = $subscribe->handle(Auth::user(), $feed['url'], $this->targetFolder(), $feed['publisher'].': '.$feed['name'], $feed['site']);

        unset($this->following, $this->suggestions, $this->folders);
        $this->dispatch('unread-changed');
        $this->dispatch('dashboards-changed'); // the sidebar lists folders and feeds
        $this->dispatch('advisories-changed'); // the page's own feed list

        Flux::toast(variant: 'success', text: $this->team
            ? __('Added :title for everyone in the team.', ['title' => $subscription->displayTitle()])
            : __('Subscribed to :title.', ['title' => $subscription->displayTitle()]));
    }

    public function unfollow(string $key): void
    {
        $this->authorizeOwner();
        $id = $this->following->get($key);

        if ($id !== null) {
            $this->ownerSubscriptions()->whereKey($id)->delete();
        }

        unset($this->following, $this->suggestions);
        $this->dispatch('unread-changed');
        $this->dispatch('dashboards-changed');
        $this->dispatch('advisories-changed');
        Flux::toast(text: __('Unsubscribed.'));
    }

    /** Team feeds always go in a team folder; personal ones may stay unfiled. */
    private function targetFolder(): ?Folder
    {
        if ($this->folderChoice === '' && ! $this->team) {
            return null;
        }

        if ($this->folderChoice !== 'advisories' && $this->folderChoice !== '') {
            return $this->ownerFolders()->findOrFail((int) $this->folderChoice);
        }

        return $this->ownerFolders()->firstOrCreate(
            ['name' => __('Advisories')],
            ['position' => (int) $this->ownerFolders()->max('position') + 1],
        );
    }

    private function authorizeOwner(): void
    {
        if ($this->teamId !== null) {
            abort_unless($this->team?->isAdmin(Auth::user()), 403);
        }
    }
}; ?>

<div class="space-y-4" data-test="advisory-catalog">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search vendors and agencies')" class="flex-1" data-test="advisory-search" />
        <flux:select wire:model="folderChoice" :label="__('Add to')" class="sm:max-w-56" data-test="advisory-folder">
            @unless ($this->folders->contains('name', __('Advisories')))
                <flux:select.option value="advisories">{{ __('New folder “Advisories”') }}</flux:select.option>
            @endunless
            @foreach ($this->folders as $folder)
                <flux:select.option value="{{ $folder->name === __('Advisories') ? 'advisories' : $folder->id }}">{{ $folder->name }}</flux:select.option>
            @endforeach
            @unless ($teamId)
                <flux:select.option value="">{{ __('No folder') }}</flux:select.option>
            @endunless
        </flux:select>
    </div>

    @if ($this->suggestions->isNotEmpty() && $search === '')
        <div class="space-y-2 rounded-lg border border-emerald-200 bg-emerald-50/60 p-3 dark:border-emerald-900 dark:bg-emerald-950/30" data-test="advisory-suggestions">
            <flux:text size="sm" class="font-medium text-zinc-800 dark:text-zinc-200">{{ $teamId ? __('For the team’s watchlist') : __('For your watchlist') }}</flux:text>
            @foreach ($this->suggestions as $feed)
                <div class="flex items-center justify-between gap-3" wire:key="suggest-{{ $feed['key'] }}">
                    <span class="min-w-0 truncate text-sm"><span class="font-medium">{{ $feed['publisher'] }}</span> · {{ $feed['name'] }}</span>
                    <flux:button size="xs" variant="primary" icon="plus" wire:click="follow('{{ $feed['key'] }}')">{{ __('Follow') }}</flux:button>
                </div>
            @endforeach
        </div>
    @endif

    @forelse ($this->groups as $type => $feeds)
        <section class="space-y-1" wire:key="advisory-type-{{ $type }}">
            <flux:heading size="sm" class="text-zinc-500 dark:text-zinc-400">{{ __(AdvisoryCatalog::TYPES[$type]) }}</flux:heading>
            <div class="-mx-2">
                @foreach ($feeds as $feed)
                    @php($followed = $this->following->has($feed['key']))
                    <div class="list-row" wire:key="advisory-{{ $feed['key'] }}" data-test="advisory-{{ $feed['key'] }}">
                        <span class="min-w-0">
                            <span class="block truncate"><span class="font-medium">{{ $feed['publisher'] }}</span> · {{ $feed['name'] }}
                                @isset($feed['language'])
                                    <flux:badge size="sm" class="ms-1 uppercase">{{ $feed['language'] }}</flux:badge>
                                @endisset
                            </span>
                            <a href="{{ $feed['site'] }}" target="_blank" rel="noopener noreferrer" class="block truncate text-xs text-zinc-500 hover:underline">{{ parse_url($feed['site'], PHP_URL_HOST) }}</a>
                        </span>
                        @if ($followed)
                            {{-- Separate keys: morphing one button into the other would keep the old wire:confirm. --}}
                            <flux:button size="xs" variant="subtle" icon="check" wire:key="following-{{ $feed['key'] }}" wire:click="unfollow('{{ $feed['key'] }}')"
                                wire:confirm="{{ __('Unsubscribe from this feed?') }}" aria-label="{{ __('Following. Unsubscribe from :title', ['title' => $feed['publisher']]) }}">{{ __('Following') }}</flux:button>
                        @else
                            <flux:button size="xs" icon="plus" wire:key="follow-{{ $feed['key'] }}" wire:click="follow('{{ $feed['key'] }}')" aria-label="{{ __('Follow :title', ['title' => $feed['publisher'].' '.$feed['name']]) }}">{{ __('Follow') }}</flux:button>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @empty
        <flux:text size="sm">{{ __('Nothing in the list matches. You can still paste any feed address under Add a feed.') }}</flux:text>
    @endforelse
</div>
