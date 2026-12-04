<?php

namespace App\Livewire\Concerns\Reader;

use App\Models\SavedSearch;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;

/**
 * The reader's saved searches: keeping the current search in the sidebar.
 *
 * @property-read SavedSearch|null $savedSearch
 */
trait SavesSearches
{
    /** The saved search matching the current source and search, if any. */
    #[Computed]
    public function savedSearch(): ?SavedSearch
    {
        return $this->isSearching()
            ? Auth::user()->savedSearches()->where('source', $this->parsedSource()->key())->where('query', trim($this->search))->first()
            : null;
    }

    /** Keep the current search in the sidebar, or take it out again. */
    public function toggleSavedSearch(): void
    {
        if (! $this->isSearching()) {
            return;
        }

        if ($saved = $this->savedSearch) {
            $saved->delete();
            Flux::toast(text: __('Removed from saved searches.'), duration: 1500);
        } else {
            $query = mb_substr(trim($this->search), 0, 250);
            Auth::user()->savedSearches()->create([
                'name' => mb_substr($query, 0, 100),
                'source' => $this->parsedSource()->key(),
                'query' => $query,
            ]);
            Flux::toast(text: __('Saved. It is listed in the sidebar.'), duration: 2000);
        }

        unset($this->savedSearch);
        $this->dispatch('saved-searches-changed');
    }
}
