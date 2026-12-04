<?php

use App\Services\Reader\UnreadBadge;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Appearance settings')] class extends Component {
    public string $badgeCount = 'all';

    public function mount(): void
    {
        $this->badgeCount = Auth::user()->badge_count ?? 'all';
    }

    public function updatedBadgeCount(): void
    {
        $this->validate(['badgeCount' => ['required', 'in:'.implode(',', UnreadBadge::MODES)]]);

        Auth::user()->forceFill(['badge_count' => $this->badgeCount])->save();

        // badge.js listens for this and updates the tab and app icon right away.
        $this->dispatch('unread-changed');
        Flux::toast(text: __('Saved.'));
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Appearance settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Appearance')" :subheading="__('Update the appearance settings for your account')">
        <div class="space-y-8">
            <flux:radio.group x-data variant="segmented" x-model="$flux.appearance">
                <flux:radio value="light" icon="sun">{{ __('Light') }}</flux:radio>
                <flux:radio value="dark" icon="moon">{{ __('Dark') }}</flux:radio>
                <flux:radio value="system" icon="computer-desktop">{{ __('System') }}</flux:radio>
            </flux:radio.group>

            <flux:radio.group wire:model.live="badgeCount" :label="__('Unread count on the browser tab and app icon')" data-test="badge-count">
                <flux:radio value="all" :label="__('All unread stories')" :description="__('The same number as All stories in the sidebar.')" />
                <flux:radio value="important" :label="__('Only important stories')" :description="__('Unread stories a rule highlighted or that match your or your team’s watchlist.')" />
                <flux:radio value="off" :label="__('Don’t show a count')" />
            </flux:radio.group>
        </div>
    </x-pages::settings.layout>
</section>
