<?php

namespace App\Livewire\Concerns\Teams;

use App\Models\Team;
use App\Models\User;
use App\Services\Teams\TeamManager;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

/**
 * The team page's members: adding people, roles, handing over ownership, invite links and leaving.
 *
 * @property-read Team $team
 * @property-read bool $isAdmin
 * @property-read string|null $role
 */
trait ManagesMembers
{
    public string $memberEmail = '';

    public string $memberRole = 'member';

    public string $inviteRole = 'member';

    #[Computed]
    public function members(): Collection
    {
        return $this->team->members()
            ->orderByRaw("case team_user.role when 'owner' then 0 when 'admin' then 1 else 2 end")
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function invitations(): Collection
    {
        return $this->team->invitations()->where('expires_at', '>', now())->latest()->get();
    }

    public function addMember(TeamManager $teams): void
    {
        $this->authorizeAdmin();
        $this->validate(['memberEmail' => ['required', 'email'], 'memberRole' => ['in:member,admin']]);

        $user = User::where('email', Str::lower(trim($this->memberEmail)))->first();

        if (! $user) {
            $this->addError('memberEmail', __('There is no Newsstand user with that email address. Send them an invite link instead.'));

            return;
        }

        if ($this->team->isMember($user)) {
            $this->addError('memberEmail', __(':name is already in this team.', ['name' => $user->name]));

            return;
        }

        // Only the owner hands out admin rights.
        $teams->addMember($this->team, $user, $this->role === 'owner' ? $this->memberRole : 'member');

        $this->reset('memberEmail', 'memberRole');
        unset($this->members);
        Flux::toast(variant: 'success', text: __('Added :name.', ['name' => $user->name]));
    }

    public function changeRole(int $userId, string $role, TeamManager $teams): void
    {
        $target = $this->members->firstWhere('id', $userId);

        if ($target && $teams->changeRole($this->team, Auth::user(), $target, $role)) {
            unset($this->members);
        } else {
            Flux::toast(variant: 'danger', text: __('You can’t change that member’s role.'));
        }
    }

    public function removeMember(int $userId, TeamManager $teams): void
    {
        $target = $this->members->firstWhere('id', $userId);

        if ($target && $teams->removeMember($this->team, Auth::user(), $target)) {
            unset($this->members);
            Flux::toast(text: __('Removed :name.', ['name' => $target->name]));
        }
    }

    public function makeOwner(int $userId, TeamManager $teams): void
    {
        $target = $this->members->firstWhere('id', $userId);

        if ($target && $teams->transferOwnership($this->team, Auth::user(), $target)) {
            unset($this->members, $this->role, $this->isAdmin);
            Flux::toast(variant: 'success', text: __(':name now owns the team.', ['name' => $target->name]));
        }
    }

    public function createInvite(TeamManager $teams): void
    {
        $this->authorizeAdmin();

        $teams->invite($this->team, Auth::user(), $this->inviteRole === 'admin' ? 'admin' : 'member');
        unset($this->invitations);
    }

    public function revokeInvite(int $id): void
    {
        $this->authorizeAdmin();

        $this->team->invitations()->whereKey($id)->delete();
        unset($this->invitations);
    }

    public function leave(TeamManager $teams): void
    {
        if (! $teams->leave($this->team, Auth::user())) {
            Flux::toast(variant: 'danger', text: __('The owner can’t leave. Hand the team over to someone else, or delete it.'));

            return;
        }

        $this->redirectRoute('teams.index', navigate: true);
    }
}
