<?php

namespace App\Livewire\Concerns\Teams;

use App\Actions\Reader\TagEntries;
use App\Models\Tag;
use App\Models\Team;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;

/**
 * The team page's shared tags: any member puts them on stories, owners and admins manage them here.
 *
 * @property-read Team $team
 * @property-read bool $isAdmin
 * @property-read string|null $role
 */
trait ManagesTeamTags
{
    public string $newTag = '';

    /** Shared labels: any member puts them on stories, owners and admins manage them. */
    #[Computed]
    public function tags(): Collection
    {
        return $this->team->tags()->withCount('entries')->get();
    }

    public function createTag(TagEntries $tagging): void
    {
        $this->authorizeAdmin();
        $this->validate(['newTag' => ['required', 'string', 'max:50']], [], ['newTag' => __('tag')]);

        $tagging->createForTeam($this->team, $this->newTag);

        $this->reset('newTag');
        unset($this->tags);
        $this->dispatch('tags-changed');
    }

    public function renameTag(int $id, string $name): void
    {
        $this->authorizeAdmin();

        $name = trim($name);
        $tag = $this->team->tags()->findOrFail($id);

        if ($name === '' || mb_strlen($name) > 50 || $this->team->tags()->where('name', $name)->whereKeyNot($id)->exists()) {
            Flux::toast(variant: 'danger', text: __('Pick another name.'));

            return;
        }

        $tag->update(['name' => $name]);
        unset($this->tags);
        $this->dispatch('tags-changed');
    }

    public function recolorTag(int $id, string $color): void
    {
        $this->authorizeAdmin();

        if (in_array($color, Tag::COLORS, true)) {
            $this->team->tags()->findOrFail($id)->update(['color' => $color]);
            unset($this->tags);
            $this->dispatch('tags-changed');
        }
    }

    public function deleteTag(int $id): void
    {
        $this->authorizeAdmin();
        $this->team->tags()->findOrFail($id)->delete();

        unset($this->tags);
        $this->dispatch('tags-changed');
    }
}
