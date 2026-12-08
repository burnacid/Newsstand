{{-- The team page's members and invitations (ManagesMembers). --}}
<flux:card class="space-y-5">
    <flux:heading size="lg">{{ __('Members') }}</flux:heading>

    <div class="-mx-2 space-y-0.5">
        @foreach ($this->members as $member)
            @php($memberRole = $member->pivot->role)
            <div class="flex items-center gap-3 rounded-lg px-2 py-1.5" wire:key="member-{{ $member->id }}">
                <flux:avatar size="sm" :name="$member->name" />
                <div class="min-w-0 flex-1">
                    <div class="truncate text-sm font-medium">{{ $member->name }} @if ($member->is(auth()->user()))<span class="text-zinc-500">({{ __('you') }})</span>@endif</div>
                    <div class="truncate text-xs text-zinc-500">{{ $member->email }}</div>
                </div>
                @if ($memberRole === 'owner')
                    <flux:badge size="sm" color="emerald">{{ __('Owner') }}</flux:badge>
                @elseif ($this->role === 'owner' && ! $member->is(auth()->user()))
                    <flux:select size="sm" class="!w-28" wire:change="changeRole({{ $member->id }}, $event.target.value)" data-test="member-role-{{ $member->id }}">
                        <flux:select.option value="member" :selected="$memberRole === 'member'">{{ __('Member') }}</flux:select.option>
                        <flux:select.option value="admin" :selected="$memberRole === 'admin'">{{ __('Admin') }}</flux:select.option>
                    </flux:select>
                @else
                    <flux:badge size="sm">{{ $memberRole === 'admin' ? __('Admin') : __('Member') }}</flux:badge>
                @endif

                @if ($memberRole !== 'owner' && ! $member->is(auth()->user()) && ($this->role === 'owner' || ($this->role === 'admin' && $memberRole === 'member')))
                    <flux:dropdown align="end">
                        <flux:button size="sm" variant="subtle" icon="ellipsis-horizontal" />
                        <flux:menu>
                            @if ($this->role === 'owner')
                                <flux:menu.item icon="key" wire:click="makeOwner({{ $member->id }})"
                                    wire:confirm="{{ __('Make :name the owner? You will become an admin.', ['name' => $member->name]) }}">{{ __('Make owner') }}</flux:menu.item>
                            @endif
                            <flux:menu.item icon="user-minus" variant="danger" wire:click="removeMember({{ $member->id }})"
                                wire:confirm="{{ __('Remove :name from the team?', ['name' => $member->name]) }}">{{ __('Remove from team') }}</flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                @endif
            </div>
        @endforeach
    </div>

    @if ($this->isAdmin)
        <flux:separator />

        <form wire:submit="addMember" class="flex flex-col gap-2 sm:flex-row sm:items-start">
            <div class="flex-1">
                <flux:input wire:model="memberEmail" type="email" :placeholder="__('Email of a Newsstand user')" data-test="member-email" />
                <flux:error name="memberEmail" />
            </div>
            @if ($this->role === 'owner')
                <flux:select wire:model="memberRole" class="sm:!w-32">
                    <flux:select.option value="member">{{ __('Member') }}</flux:select.option>
                    <flux:select.option value="admin">{{ __('Admin') }}</flux:select.option>
                </flux:select>
            @endif
            <flux:button type="submit" variant="primary" data-test="member-add">{{ __('Add') }}</flux:button>
        </form>

        <div class="space-y-2">
            <div class="flex flex-wrap items-center gap-2">
                <flux:heading>{{ __('Invite links') }}</flux:heading>
                <flux:spacer />
                @if ($this->role === 'owner')
                    <flux:select size="sm" wire:model="inviteRole" class="!w-32">
                        <flux:select.option value="member">{{ __('Member') }}</flux:select.option>
                        <flux:select.option value="admin">{{ __('Admin') }}</flux:select.option>
                    </flux:select>
                @endif
                <flux:button size="sm" icon="link" wire:click="createInvite" data-test="invite-create">{{ __('New invite link') }}</flux:button>
            </div>
            <flux:text class="text-sm">{{ __('Anyone with a Newsstand account and the link can join, until it expires (:days days). Revoke a link to stop it working.', ['days' => \App\Services\Teams\TeamManager::INVITE_DAYS]) }}</flux:text>
            @foreach ($this->invitations as $invitation)
                <div class="flex items-center gap-2" wire:key="invite-{{ $invitation->id }}">
                    <flux:input size="sm" readonly :value="$invitation->url()" copyable class="flex-1" data-test="invite-url" />
                    <flux:badge size="sm">{{ $invitation->role === 'admin' ? __('Admin') : __('Member') }}</flux:badge>
                    <span class="shrink-0 text-xs text-zinc-500">{{ __('expires :time', ['time' => $invitation->expires_at->diffForHumans()]) }}</span>
                    <flux:button size="sm" variant="subtle" icon="trash" wire:click="revokeInvite({{ $invitation->id }})" :tooltip="__('Revoke')" />
                </div>
            @endforeach
        </div>
    @endif
</flux:card>
