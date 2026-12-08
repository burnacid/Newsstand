<?php

namespace App\Livewire\Concerns\Reader;

use App\Models\Entry;
use App\Services\Reader\EntryQuery;
use App\Services\Reader\EntryStates;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Renderless;

/**
 * The reader's live list: stories that arrive while it is open, and river stories marked read as you scroll past.
 */
trait FollowsNewStories
{
    /**
     * River view: entries the user scrolled past. Only marks entries that are
     * visible in the current view and still unread. Renderless: the client
     * already dimmed them, so we don't re-render a column of full articles.
     *
     * @param  list<int>  $ids
     */
    #[Renderless]
    public function markSeen(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', array_slice($ids, 0, 200))));

        if ($ids === []) {
            return;
        }

        $unread = app(EntryQuery::class)
            ->for(Auth::user(), $this->parsedSource())
            ->whereIn('entries.id', $ids)
            ->whereNull('eu.read_at')
            ->reorder()
            ->pluck('entries.id')
            ->all();

        if ($unread === []) {
            return;
        }

        app(EntryStates::class)->markRead(Auth::user(), $unread);
        $this->keepVisible($unread);

        $this->dispatch('unread-changed');
    }

    /**
     * Polled by the page: how many stories arrived in this view since it was loaded.
     * Renderless, so polling never re-renders (or reshuffles) the list.
     */
    #[Renderless]
    public function countNew(): int
    {
        if ($this->isTop()) {
            return 0;
        }

        return $this->query()
            ->where('entries.id', '>', $this->newestId)
            ->reorder()
            ->limit(100)
            ->pluck('entries.id')
            ->count();
    }

    /** Pull the new stories into the list. */
    public function showNew(): void
    {
        $this->newestId = (int) Entry::max('id');
        unset($this->entries, $this->signals, $this->entryTags);
        $this->dispatch('unread-changed');
    }
}
