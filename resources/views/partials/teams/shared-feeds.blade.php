{{-- The team page's shared feeds and folders, and the edit dialog (ManagesSharedFeeds). --}}
<flux:card class="space-y-5">
    <div>
        <flux:heading size="lg">{{ __('Shared feeds') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Feeds in team folders show up in everyone’s reader, under the team’s name.') }}</flux:text>
    </div>

    @if ($this->isAdmin)
        <form wire:submit="addFeed" class="grid gap-3 sm:grid-cols-[1fr_12rem_auto] sm:items-start">
            <div>
                <flux:input wire:model="feedUrl" :placeholder="__('Website or feed URL')" data-test="team-feed-url" />
                <flux:error name="feedUrl" />
            </div>
            <div>
                <flux:select wire:model="feedFolderId" :placeholder="__('Folder')" data-test="team-feed-folder">
                    @foreach ($this->folders as $folder)
                        <flux:select.option value="{{ $folder->id }}">{{ $folder->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="feedFolderId" />
            </div>
            <flux:button type="submit" variant="primary" data-test="team-feed-add">{{ __('Add feed') }}</flux:button>
        </form>

        @if ($candidates !== [])
            <div class="space-y-1">
                <flux:text class="text-sm">{{ __('That site has several feeds. Pick one:') }}</flux:text>
                @foreach ($candidates as $index => $candidate)
                    <button type="button" wire:click="choose({{ $index }})" class="block w-full rounded-lg border border-zinc-200 px-3 py-2 text-start text-sm hover:border-emerald-500 dark:border-zinc-700" wire:key="cand-{{ $index }}">
                        <span class="font-medium">{{ $candidate['title'] ?: $candidate['url'] }}</span>
                        <span class="block truncate text-xs text-zinc-500">{{ $candidate['url'] }}</span>
                    </button>
                @endforeach
            </div>
        @endif

        <form wire:submit="createFolder" class="flex items-start gap-2">
            <div class="flex-1">
                <flux:input size="sm" wire:model="folderName" :placeholder="__('New team folder, e.g. Threat intel')" data-test="team-folder-name" />
                <flux:error name="folderName" />
            </div>
            <flux:button size="sm" type="submit" icon="folder-plus" data-test="team-folder-add">{{ __('Add folder') }}</flux:button>
        </form>

        <details class="group rounded-lg border border-zinc-200 dark:border-zinc-700" data-test="team-advisories">
            <summary class="flex cursor-pointer items-center gap-2 px-3 py-2 text-sm font-medium">
                <flux:icon.shield-check variant="micro" class="text-emerald-600 dark:text-emerald-400" />
                {{ __('Follow security advisories for the team') }}
                <flux:icon.chevron-down variant="micro" class="ms-auto transition group-open:rotate-180" />
            </summary>
            <div class="border-t border-zinc-200 p-3 dark:border-zinc-700">
                <livewire:feeds.advisories :team-id="$teamId" :key="'team-advisories-'.$teamId" />
            </div>
        </details>
    @endif

    <div class="space-y-4">
        @forelse ($this->folders as $folder)
            <div wire:key="team-folder-{{ $folder->id }}" x-data="{ renaming: false, name: @js($folder->name) }">
                <div class="flex items-center gap-2">
                    <flux:icon.folder class="size-4 text-zinc-400" />
                    <span class="font-medium" x-show="! renaming">{{ $folder->name }}</span>
                    @if ($this->isAdmin)
                        <form x-show="renaming" x-cloak class="flex gap-1" x-on:submit.prevent="$wire.renameFolder({{ $folder->id }}, name); renaming = false">
                            <flux:input size="sm" x-model="name" />
                            <flux:button size="sm" type="submit">{{ __('Save') }}</flux:button>
                        </form>
                        <flux:spacer />
                        <flux:button size="xs" variant="subtle" icon="pencil" x-on:click="renaming = ! renaming" :tooltip="__('Rename')" />
                        <flux:button size="xs" variant="subtle" icon="trash" wire:click="deleteFolder({{ $folder->id }})"
                            wire:confirm="{{ __('Delete :folder and remove its feeds for everyone in the team?', ['folder' => $folder->name]) }}" :tooltip="__('Delete folder')" />
                    @endif
                </div>
                <div class="mt-1 ms-6 space-y-0.5">
                    @forelse ($folder->subscriptions as $subscription)
                        @php($feed = $subscription->feed)
                        <div class="flex items-center gap-2 text-sm" wire:key="team-sub-{{ $subscription->id }}" data-test="team-sub-{{ $subscription->id }}">
                            <span class="min-w-0 flex-1 truncate">{{ $subscription->displayTitle() }}</span>
                            <span class="hidden shrink-0 text-xs text-zinc-500 sm:inline">{{ $feed->last_fetched_at?->diffForHumans() ?? __('Pending') }}</span>
                            @if ($feed->last_fetched_at === null)
                                <flux:badge size="sm" color="zinc">{{ __('Queued') }}</flux:badge>
                            @elseif (! $feed->isHealthy())
                                <flux:tooltip :content="$feed->last_error">
                                    <flux:badge size="sm" color="red">{{ trans_choice(':count error|:count errors', $feed->error_count) }}</flux:badge>
                                </flux:tooltip>
                            @endif
                            @if ($this->isAdmin)
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button size="xs" variant="subtle" icon="ellipsis-horizontal" data-test="team-sub-menu" />
                                    <flux:menu>
                                        <flux:menu.item icon="arrow-path" wire:click="refreshFeed({{ $subscription->id }})" data-test="team-sub-refresh">{{ __('Refresh now') }}</flux:menu.item>
                                        <flux:menu.item icon="pencil-square" wire:click="editFeed({{ $subscription->id }})" data-test="team-sub-edit">{{ __('Edit') }}</flux:menu.item>
                                        @if ($feed->site_url)
                                            <flux:menu.item icon="arrow-top-right-on-square" :href="$feed->site_url" target="_blank">{{ __('Visit site') }}</flux:menu.item>
                                        @endif
                                        <flux:menu.separator />
                                        <flux:menu.item icon="trash" variant="danger" wire:click="removeFeed({{ $subscription->id }})"
                                            wire:confirm="{{ __('Remove :feed for everyone in the team?', ['feed' => $subscription->displayTitle()]) }}">{{ __('Remove') }}</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            @endif
                        </div>
                    @empty
                        <flux:text class="text-sm">{{ __('No feeds in this folder yet.') }}</flux:text>
                    @endforelse
                </div>
            </div>
        @empty
            <flux:text>{{ $this->isAdmin ? __('Create a team folder, then add feeds to it.') : __('The team has no shared feeds yet.') }}</flux:text>
        @endforelse
    </div>
</flux:card>

@if ($this->isAdmin)
    <flux:modal name="edit-team-feed" class="md:w-96">
        <form wire:submit="saveFeed" class="space-y-5">
            <flux:heading size="lg">{{ __('Edit shared feed') }}</flux:heading>
            <flux:input wire:model="editTitle" :label="__('Custom title')" :placeholder="__('Leave empty to use the feed title')" />
            <flux:select wire:model="editFolderId" :label="__('Team folder')">
                @foreach ($this->folders as $folder)
                    <flux:select.option value="{{ $folder->id }}">{{ $folder->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="editFolderId" />
            <flux:switch wire:model="editFullText" :label="__('Fetch full article text')"
                :description="__('For feeds that only publish a summary. Others subscribed to this feed will see the full text too.')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="team-sub-save">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
@endif
