<?php

namespace App\Livewire\Concerns\Teams;

use App\Actions\Feeds\Organizer;
use App\Actions\Feeds\SubscribeToFeed;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\Team;
use App\Services\Feeds\FeedDiscovery;
use App\Services\Feeds\FeedRefresher;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;

/**
 * The team page's shared feeds: team folders, adding feeds (with discovery), editing, refreshing and removing them.
 *
 * @property-read Team $team
 * @property-read bool $isAdmin
 * @property-read string|null $role
 */
trait ManagesSharedFeeds
{
    public string $feedUrl = '';

    public string $feedFolderId = '';

    public string $folderName = '';

    /** @var list<array{url: string, title: string|null}> */
    public array $candidates = [];

    // Edit a shared feed
    public ?int $editingId = null;

    public string $editTitle = '';

    public string $editFolderId = '';

    public bool $editFullText = false;

    /** Advisory feeds followed or dropped from the list below the form. */
    #[On('advisories-changed')]
    public function refreshFeeds(): void
    {
        unset($this->folders);
    }

    #[Computed]
    public function folders(): Collection
    {
        $subscriptions = Organizer::sortSubscriptions($this->team->subscriptions()->with('feed')->get());

        return $this->team->folders()->get()
            ->each(fn (Folder $folder) => $folder->setRelation('subscriptions', $subscriptions->where('folder_id', $folder->id)->values()));
    }

    public function createFolder(): void
    {
        $this->authorizeAdmin();
        $this->validate(['folderName' => [
            'required', 'string', 'max:100',
            Rule::unique('folders', 'name')->where('team_id', $this->teamId),
        ]]);

        $folder = $this->team->folders()->create([
            'name' => $this->folderName,
            'position' => (int) $this->team->folders()->max('position') + 1,
        ]);

        $this->feedFolderId = (string) $folder->id;
        $this->reset('folderName');
        unset($this->folders);
        $this->dispatch('unread-changed');
    }

    public function renameFolder(int $id, string $name): void
    {
        $this->authorizeAdmin();

        $name = trim($name);
        $folder = $this->team->folders()->findOrFail($id);

        if ($name === '' || mb_strlen($name) > 100 || $this->team->folders()->where('name', $name)->whereKeyNot($id)->exists()) {
            Flux::toast(variant: 'danger', text: __('Pick another name.'));

            return;
        }

        $folder->update(['name' => $name]);
        unset($this->folders);
        $this->dispatch('unread-changed');
    }

    public function deleteFolder(int $id): void
    {
        $this->authorizeAdmin();

        $folder = $this->team->folders()->findOrFail($id);
        // Team feeds always live in a team folder: removing the folder removes its feeds.
        $this->team->subscriptions()->where('folder_id', $folder->id)->delete();
        $folder->delete();

        unset($this->folders);
        $this->dispatch('unread-changed');
    }

    public function addFeed(FeedDiscovery $discovery, SubscribeToFeed $subscribe): void
    {
        $this->authorizeAdmin();
        $this->validate([
            'feedUrl' => ['required', 'string', 'max:2048'],
            'feedFolderId' => ['required', Rule::exists('folders', 'id')->where('team_id', $this->teamId)],
        ], ['feedFolderId.required' => __('Create a team folder first.')]);

        $this->candidates = [];

        try {
            $found = $discovery->discover($this->feedUrl);
        } catch (\Throwable $e) {
            $this->addError('feedUrl', __('Could not load that URL: :message', ['message' => $e->getMessage()]));

            return;
        }

        if ($found === []) {
            $this->addError('feedUrl', __('No RSS or Atom feed found at that address.'));

            return;
        }

        if (count($found) === 1) {
            $this->subscribeTo($subscribe, $found[0]->url, $found[0]->title);

            return;
        }

        $this->candidates = array_map(fn ($c) => $c->toArray(), $found);
    }

    public function choose(int $index, SubscribeToFeed $subscribe): void
    {
        $this->authorizeAdmin();

        if ($candidate = $this->candidates[$index] ?? null) {
            $this->subscribeTo($subscribe, $candidate['url'], $candidate['title']);
        }
    }

    public function removeFeed(int $subscriptionId): void
    {
        $this->authorizeAdmin();

        $this->team->subscriptions()->whereKey($subscriptionId)->delete();
        unset($this->folders);
        $this->dispatch('unread-changed');
    }

    public function refreshFeed(int $subscriptionId, FeedRefresher $refresher): void
    {
        $this->authorizeAdmin();

        $subscription = $this->findTeamSubscription($subscriptionId);
        $refresher->refresh($subscription->feed);

        unset($this->folders);
        $this->dispatch('unread-changed');

        $subscription->feed->last_error
            ? Flux::toast(variant: 'danger', text: $subscription->feed->last_error)
            : Flux::toast(variant: 'success', text: __('Feed refreshed.'));
    }

    public function editFeed(int $subscriptionId): void
    {
        $this->authorizeAdmin();

        $subscription = $this->findTeamSubscription($subscriptionId);

        $this->editingId = $subscription->id;
        $this->editTitle = $subscription->custom_title ?? '';
        $this->editFolderId = (string) $subscription->folder_id;
        $this->editFullText = $subscription->full_text;
        $this->resetErrorBag();

        Flux::modal('edit-team-feed')->show();
    }

    public function saveFeed(): void
    {
        $this->authorizeAdmin();
        $this->validate([
            'editTitle' => ['nullable', 'string', 'max:250'],
            // Team feeds always live in one of the team's folders.
            'editFolderId' => ['required', Rule::exists('folders', 'id')->where('team_id', $this->teamId)],
        ]);

        $subscription = $this->findTeamSubscription($this->editingId);
        $folderId = (int) $this->editFolderId;

        $subscription->update([
            'custom_title' => $this->editTitle !== '' ? $this->editTitle : null,
            'full_text' => $this->editFullText,
            'folder_id' => $folderId,
            // Moving to another folder puts the feed at the end of it.
            'position' => $subscription->folder_id === $folderId
                ? $subscription->position
                : (int) $this->team->subscriptions()->where('folder_id', $folderId)->max('position') + 1,
        ]);

        $this->reset('editingId', 'editTitle', 'editFolderId', 'editFullText');
        unset($this->folders);
        $this->dispatch('unread-changed');
        Flux::modal('edit-team-feed')->close();
    }

    private function subscribeTo(SubscribeToFeed $subscribe, string $url, ?string $title): void
    {
        $folder = $this->team->folders()->findOrFail((int) $this->feedFolderId);
        $subscription = $subscribe->handle(Auth::user(), $url, $folder, $title);

        $this->reset('feedUrl', 'candidates');
        unset($this->folders);
        $this->dispatch('unread-changed');

        Flux::toast(variant: 'success', text: __('Added :title for everyone in the team.', ['title' => $subscription->displayTitle()]));
    }

    private function findTeamSubscription(?int $id): Subscription
    {
        return $this->team->subscriptions()->with('feed')->findOrFail($id);
    }
}
