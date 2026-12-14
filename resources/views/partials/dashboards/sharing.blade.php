{{-- The dashboard owner's Share and Rename dialogs (ManagesSharing). --}}
@if ($this->role === 'owner')
    <flux:modal name="share" class="w-full md:w-[34rem]">
        <div class="space-y-6">
            <flux:heading size="lg">{{ __('Share “:name”', ['name' => $dashboard->name]) }}</flux:heading>

            <form wire:submit="share" class="flex items-start gap-2">
                <div class="flex-1">
                    <flux:input wire:model="shareEmail" type="email" :placeholder="__('Email of a Newsstand user')" />
                    <flux:error name="shareEmail" />
                </div>
                <flux:select wire:model="shareRole" class="!w-32">
                    <flux:select.option value="viewer">{{ __('Can view') }}</flux:select.option>
                    <flux:select.option value="editor">{{ __('Can edit') }}</flux:select.option>
                </flux:select>
                <flux:button type="submit" variant="primary" data-test="share-submit">{{ __('Share') }}</flux:button>
            </form>

            @if ($this->adminTeams->isNotEmpty() || $dashboard->isTeamDashboard())
                <div class="space-y-1">
                    <flux:select :label="__('Belongs to')" wire:change="moveTo($event.target.value)" data-test="dashboard-owner-select"
                        wire:confirm="{{ __('Move this dashboard? Team dashboards use the team’s feeds and are managed by its owners and admins; personal ones use your own feeds.') }}">
                        <flux:select.option value="" :selected="! $dashboard->isTeamDashboard()">{{ __('You (personal)') }}</flux:select.option>
                        @foreach ($this->adminTeams as $t)
                            <flux:select.option value="{{ $t->id }}" :selected="$dashboard->team_id === $t->id">{{ __('Team :team', ['team' => $t->name]) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:text class="text-xs">{{ __('A team dashboard belongs to the team: its owners and admins manage it, members can view it. It stays when you leave.') }}</flux:text>
                </div>
            @endif

            @if ($this->members->isNotEmpty())
                <div class="-mx-2 space-y-0.5">
                    @foreach ($this->members as $member)
                        <div class="list-row" wire:key="member-{{ $member->id }}">
                            <span class="flex min-w-0 items-center gap-2">
                                <flux:avatar size="xs" :name="$member->name" :initials="$member->initials()" />
                                <span class="truncate">{{ $member->name }}</span>
                                <span class="truncate text-xs text-zinc-500">{{ $member->email }}</span>
                            </span>
                            <span class="flex items-center gap-1">
                                <flux:select size="sm" class="!w-28" wire:change="changeRole({{ $member->id }}, $event.target.value)">
                                    <flux:select.option value="viewer" :selected="$member->pivot->role === 'viewer'">{{ __('Can view') }}</flux:select.option>
                                    <flux:select.option value="editor" :selected="$member->pivot->role === 'editor'">{{ __('Can edit') }}</flux:select.option>
                                </flux:select>
                                <flux:button size="xs" variant="subtle" icon="x-mark" wire:click="removeMember({{ $member->id }})" :tooltip="__('Remove')" />
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif

            <flux:separator />

            <div class="space-y-3">
                <flux:switch :checked="(bool) $dashboard->share_token" wire:click="togglePublicLink" data-test="public-link-toggle"
                    :label="__('Public read-only link')" :description="__('Anyone with the link can see headlines, without signing in.')" />
                @if ($url = $dashboard->publicUrl())
                    <div class="flex items-center gap-2" x-data="{ copied: false }">
                        <flux:input readonly :value="$url" size="sm" class="flex-1" />
                        <flux:button size="sm" icon="clipboard" x-on:click="navigator.clipboard.writeText(@js($url)); copied = true; setTimeout(() => copied = false, 1500)">
                            <span x-text="copied ? @js(__('Copied')) : @js(__('Copy'))"></span>
                        </flux:button>
                        <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="regeneratePublicLink" :tooltip="__('New link (the old one stops working)')" />
                    </div>
                    @php($reader = $dashboard->publicReader())
                    <flux:switch :checked="$reader !== null" wire:click="togglePublicUnread" data-test="public-unread-toggle"
                        :label="$reader && $reader->id !== auth()->id() ? __('Only stories :name hasn’t read', ['name' => $reader->name]) : __('Only stories I haven’t read')"
                        :description="__('Stories leave the link as they are read, so it works as a to-read list. Visitors can tell what has been read.')" />
                @endif
            </div>
        </div>
    </flux:modal>

    <flux:modal name="rename" class="md:w-96">
        <form wire:submit="rename" class="space-y-5">
            <flux:heading size="lg">{{ __('Rename dashboard') }}</flux:heading>
            <flux:input wire:model="dashboardName" :label="__('Name')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
@endif
