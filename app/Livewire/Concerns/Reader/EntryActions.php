<?php

namespace App\Livewire\Concerns\Reader;

use App\Actions\Reader\TagEntries;
use App\Services\Reader\EntryStates;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;

/**
 * The reader's actions on one story, the open one unless an id is given: read, star, read later and tags.
 */
trait EntryActions
{
    public function toggleRead(?int $id = null): void
    {
        if (! $entry = $this->findEntry($id)) {
            return;
        }

        $this->keepVisible([$entry->id]);
        app(EntryStates::class)->markRead(Auth::user(), [$entry->id], ! $entry->isRead());

        $this->dispatch('unread-changed');
        unset($this->entry, $this->entries);
    }

    public function toggleStar(?int $id = null): void
    {
        if (! $entry = $this->findEntry($id)) {
            return;
        }

        $starred = app(EntryStates::class)->toggleStar(Auth::user(), $entry);

        $this->dispatch('unread-changed');
        unset($this->entry, $this->entries);
        Flux::toast(text: $starred ? __('Starred.') : __('Removed from starred.'), duration: 1500);
    }

    public function toggleLater(?int $id = null): void
    {
        if (! $entry = $this->findEntry($id)) {
            return;
        }

        $later = app(EntryStates::class)->toggleLater(Auth::user(), $entry);

        $this->dispatch('unread-changed');
        unset($this->entry, $this->entries);
        Flux::toast(text: $later ? __('Saved for later.') : __('Removed from read later.'), duration: 1500);
    }

    public function toggleTag(int $tagId, ?int $id = null): void
    {
        if (! $entry = $this->findEntry($id)) {
            return;
        }

        app(TagEntries::class)->toggle(Auth::user(), $entry, $tagId);

        $this->dispatch('tags-changed');
        unset($this->entryTags);
    }

    public function addTag(string $name, ?int $id = null): void
    {
        if (! $entry = $this->findEntry($id)) {
            return;
        }

        try {
            $tag = app(TagEntries::class)->createAndAttach(Auth::user(), $entry, $name);
        } catch (\InvalidArgumentException) {
            return;
        }

        $this->dispatch('tags-changed');
        unset($this->entryTags, $this->userTags);
        Flux::toast(text: __('Tagged #:tag.', ['tag' => $tag->name]), duration: 1500);
    }
}
