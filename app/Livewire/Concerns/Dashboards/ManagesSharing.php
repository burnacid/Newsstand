<?php

namespace App\Livewire\Concerns\Dashboards;

use App\Models\Dashboard;
use App\Models\Team;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

/**
 * The dashboard page's owner settings: sharing with users, giving it to a team, the public link, renaming and
 * deleting; and leaving a dashboard shared with you.
 *
 * @property-read Dashboard $dashboard
 * @property-read Collection<int, User> $members
 * @property-read Collection<int, Team> $adminTeams
 */
trait ManagesSharing
{
    public string $shareEmail = '';

    public string $shareRole = 'viewer';

    public string $dashboardName = '';

    #[Computed]
    public function members(): Collection
    {
        return $this->dashboard->members()->orderBy('name')->get();
    }

    public function share(): void
    {
        $this->authorize('manage', $this->dashboard);
        $this->validate(['shareEmail' => ['required', 'email'], 'shareRole' => ['in:viewer,editor']]);

        $user = User::where('email', Str::lower(trim($this->shareEmail)))->first();

        if (! $user) {
            $this->addError('shareEmail', __('There is no Newsstand user with that email address.'));

            return;
        }

        if ($user->id === $this->dashboard->owner_id) {
            $this->addError('shareEmail', __('You already own this dashboard.'));

            return;
        }

        $this->dashboard->members()->syncWithoutDetaching([$user->id => ['role' => $this->shareRole]]);
        $this->dashboard->members()->updateExistingPivot($user->id, ['role' => $this->shareRole]);

        $this->reset('shareEmail');
        unset($this->members);
        Flux::toast(variant: 'success', text: __('Shared with :name.', ['name' => $user->name]));
    }

    /** Teams you own or administer: the ones you can give a dashboard to. */
    #[Computed]
    public function adminTeams(): Collection
    {
        return Auth::user()->teams()->wherePivotIn('role', ['owner', 'admin'])->get();
    }

    /**
     * Give the dashboard to a team ('' = make it yours personally). Team dashboards belong to the
     * team: its owners and admins manage them and its members view them.
     */
    public function moveTo(string $teamId): void
    {
        $this->authorize('manage', $this->dashboard);

        $user = Auth::user();
        $dashboard = $this->dashboard;

        if ($teamId === '') {
            $dashboard->forceFill(['team_id' => null, 'owner_id' => $user->id])->save();
            $message = __('“:name” is now your personal dashboard.', ['name' => $dashboard->name]);
        } else {
            $team = $this->adminTeams->firstWhere('id', (int) $teamId);

            if (! $team) {
                return;
            }

            $dashboard->forceFill(['team_id' => $team->id])->save();
            $message = __('“:name” now belongs to :team.', ['name' => $dashboard->name, 'team' => $team->name]);
        }

        unset($this->dashboard, $this->role, $this->options, $this->contents);
        $this->dispatch('dashboards-changed');
        Flux::toast(variant: 'success', text: $message);
    }

    /** Whether the current user has a direct share (and so can leave the dashboard). */
    public function isDirectMember(): bool
    {
        return $this->dashboard->members()->whereKey(Auth::id())->exists();
    }

    public function changeRole(int $userId, string $role): void
    {
        $this->authorize('manage', $this->dashboard);

        if (in_array($role, Dashboard::ROLES, true)) {
            $this->dashboard->members()->updateExistingPivot($userId, ['role' => $role]);
            unset($this->members);
        }
    }

    public function removeMember(int $userId): void
    {
        $this->authorize('manage', $this->dashboard);
        $this->dashboard->members()->detach($userId);
        unset($this->members);
    }

    public function togglePublicLink(): void
    {
        $this->authorize('manage', $this->dashboard);

        $this->dashboard->forceFill(['share_token' => $this->dashboard->share_token ? null : Str::random(40)])->save();
        unset($this->dashboard);
    }

    /** Show only the stories you haven't read on the public link (or every story again). */
    public function togglePublicUnread(): void
    {
        $this->authorize('manage', $this->dashboard);

        $on = $this->dashboard->publicReader() === null;
        $this->dashboard->forceFill(['public_unread_user_id' => $on ? Auth::id() : null])->save();
        unset($this->dashboard);
    }

    public function regeneratePublicLink(): void
    {
        $this->authorize('manage', $this->dashboard);

        $this->dashboard->forceFill(['share_token' => Str::random(40)])->save();
        unset($this->dashboard);
        Flux::toast(text: __('New link created. The old link no longer works.'));
    }

    public function rename(): void
    {
        $this->authorize('manage', $this->dashboard);
        $this->validate(['dashboardName' => ['required', 'string', 'max:100']]);

        $this->dashboard->update(['name' => $this->dashboardName]);
        unset($this->dashboard);
        $this->dispatch('dashboards-changed');
        Flux::modal('rename')->close();
    }

    public function deleteDashboard(): void
    {
        $this->authorize('manage', $this->dashboard);
        $this->dashboard->delete();

        $this->redirectRoute('dashboards.index', navigate: true);
    }

    public function leave(): void
    {
        $this->dashboard->members()->detach(Auth::id());

        $this->redirectRoute('dashboards.index', navigate: true);
    }
}
