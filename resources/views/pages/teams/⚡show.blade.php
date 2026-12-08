<?php

use App\Livewire\Concerns\Teams\ManagesMembers;
use App\Livewire\Concerns\Teams\ManagesSharedFeeds;
use App\Livewire\Concerns\Teams\ManagesTeamTags;
use App\Models\Team;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * A team: its shared feeds and folders (ManagesSharedFeeds), tags (ManagesTeamTags), members and invitations
 * (ManagesMembers), and settings. The sections' markup is in resources/views/partials/teams.
 */
new #[Title('Team')] class extends Component {
    use ManagesMembers;
    use ManagesSharedFeeds;
    use ManagesTeamTags;

    #[Locked]
    public int $teamId;

    // Settings
    public string $teamName = '';

    public function mount(Team $team): void
    {
        abort_unless($team->isMember(Auth::user()), 404);

        $this->teamId = $team->id;
        $this->teamName = $team->name;
    }

    #[Computed]
    public function team(): Team
    {
        $team = Team::findOrFail($this->teamId);

        // Removed while the page was open.
        abort_unless($team->isMember(Auth::user()), 404);

        return $team;
    }

    #[Computed]
    public function role(): ?string
    {
        return $this->team->roleOf(Auth::user());
    }

    #[Computed]
    public function isAdmin(): bool
    {
        return in_array($this->role, ['owner', 'admin'], true);
    }

    // --- Settings ---

    public function rename(): void
    {
        $this->authorizeAdmin();
        $this->validate(['teamName' => ['required', 'string', 'max:100']]);

        $this->team->update(['name' => trim($this->teamName)]);
        unset($this->team);
        $this->dispatch('unread-changed');
        Flux::toast(variant: 'success', text: __('Team renamed.'));
    }

    public function deleteTeam(): void
    {
        abort_unless($this->role === 'owner', 403);

        $this->team->delete();

        $this->redirectRoute('teams.index', navigate: true);
    }

    private function authorizeAdmin(): void
    {
        abort_unless($this->isAdmin, 403);
    }
}; ?>

<div class="mx-auto w-full max-w-4xl space-y-8">
    @php($team = $this->team)

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:link :href="route('teams.index')" wire:navigate class="text-sm">{{ __('← Teams') }}</flux:link>
            <flux:heading size="xl" level="1" class="mt-1">{{ $team->name }}</flux:heading>
            <flux:text class="mt-1">{{ __('You are :role of this team.', ['role' => __($this->role === 'owner' ? 'the owner' : ($this->role === 'admin' ? 'an admin' : 'a member'))]) }}</flux:text>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button icon="eye" :href="route('watchlist', ['team' => $team->id])" wire:navigate>{{ __('Team watchlist') }}</flux:button>
            @if ($this->isAdmin)
                <flux:button icon="bell" :href="route('alerts.edit', ['team' => $team->id])" wire:navigate>{{ __('Team alerts') }}</flux:button>
                <flux:button icon="adjustments-horizontal" :href="route('rules', ['team' => $team->id])" wire:navigate data-test="team-rules-link">{{ __('Team rules') }}</flux:button>
            @endif
        </div>
    </div>

    {{-- Shared feeds --}}
    @include('partials.teams.shared-feeds')

    {{-- Team tags --}}
    @include('partials.teams.tags')

    {{-- Members --}}
    @include('partials.teams.members')

    {{-- Settings --}}
    <flux:card class="space-y-4">
        <flux:heading size="lg">{{ __('Team settings') }}</flux:heading>

        @if ($this->isAdmin)
            <form wire:submit="rename" class="flex items-start gap-2">
                <div class="flex-1">
                    <flux:input wire:model="teamName" :label="__('Name')" />
                </div>
                <flux:button type="submit" class="mt-6">{{ __('Rename') }}</flux:button>
            </form>
        @endif

        <div class="flex flex-wrap gap-2">
            @if ($this->role !== 'owner')
                <flux:button variant="danger" icon="arrow-right-start-on-rectangle" wire:click="leave"
                    wire:confirm="{{ __('Leave :team? You lose access to its feeds, watchlist and notes.', ['team' => $team->name]) }}" data-test="leave-team">{{ __('Leave team') }}</flux:button>
            @else
                <flux:button variant="danger" icon="trash" wire:click="deleteTeam"
                    wire:confirm="{{ __('Delete :team? Its shared feeds, dashboards, watchlist, alert channels and notes are removed for everyone.', ['team' => $team->name]) }}" data-test="delete-team">{{ __('Delete team') }}</flux:button>
            @endif
        </div>
    </flux:card>
</div>
