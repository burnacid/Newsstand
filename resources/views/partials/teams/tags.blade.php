{{-- The team page's shared tags (ManagesTeamTags). --}}
<flux:card class="space-y-4" data-test="team-tags">
    <div>
        <flux:heading size="lg">{{ __('Tags') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Shared labels for stories. Everyone in the team can put them on stories from the reader’s tag menu, and team dashboards can show them.') }}</flux:text>
    </div>

    @if ($this->isAdmin)
        <form wire:submit="createTag" class="flex items-start gap-2">
            <div class="flex-1">
                <flux:input size="sm" wire:model="newTag" :placeholder="__('New team tag, e.g. needs-patching')" data-test="team-tag-name" />
                <flux:error name="newTag" />
            </div>
            <flux:button size="sm" type="submit" icon="tag" data-test="team-tag-add">{{ __('Add tag') }}</flux:button>
        </form>
    @endif

    <div class="-mx-2 space-y-0.5">
        @forelse ($this->tags as $tag)
            <div class="list-row" wire:key="team-tag-{{ $tag->id }}" x-data="{ renaming: false, name: @js($tag->name) }">
                <span class="flex min-w-0 items-center gap-2">
                    <span @class(['size-2.5 shrink-0 rounded-full', "bg-{$tag->color}-500"])></span>
                    <a href="{{ route('reader', ['s' => 'tag:'.$tag->id]) }}" wire:navigate class="truncate font-medium hover:underline" x-show="! renaming">#{{ $tag->name }}</a>
                    @if ($this->isAdmin)
                        <form x-show="renaming" x-cloak class="flex gap-1" x-on:submit.prevent="$wire.renameTag({{ $tag->id }}, name); renaming = false">
                            <flux:input size="sm" x-model="name" />
                            <flux:button size="sm" type="submit">{{ __('Save') }}</flux:button>
                        </form>
                    @endif
                    <span class="shrink-0 text-xs text-zinc-500">{{ trans_choice(':count story|:count stories', $tag->entries_count) }}</span>
                </span>
                @if ($this->isAdmin)
                    <span class="flex items-center gap-1">
                        <flux:dropdown align="end">
                            <flux:button size="xs" variant="subtle" icon="swatch" :aria-label="__('Color')" :title="__('Color')" />
                            <flux:menu>
                                @foreach (\App\Models\Tag::COLORS as $color)
                                    <flux:menu.item wire:click="recolorTag({{ $tag->id }}, '{{ $color }}')" :icon="$tag->color === $color ? 'check' : null">
                                        <span class="flex items-center gap-2"><span @class(['size-2.5 rounded-full', "bg-{$color}-500"])></span>{{ ucfirst($color) }}</span>
                                    </flux:menu.item>
                                @endforeach
                            </flux:menu>
                        </flux:dropdown>
                        <flux:button size="xs" variant="subtle" icon="pencil" x-on:click="renaming = ! renaming" :tooltip="__('Rename')" />
                        <flux:button size="xs" variant="subtle" icon="trash" wire:click="deleteTag({{ $tag->id }})" data-test="team-tag-delete"
                            wire:confirm="{{ __('Delete #:tag? It is removed from all stories for everyone in the team.', ['tag' => $tag->name]) }}" :tooltip="__('Delete')" />
                    </span>
                @endif
            </div>
        @empty
            <flux:text class="px-2">{{ $this->isAdmin ? __('No team tags yet.') : __('The team has no tags yet.') }}</flux:text>
        @endforelse
    </div>
</flux:card>
