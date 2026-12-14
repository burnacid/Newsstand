{{-- The dashboard page's "Add widget" / "Configure widget" dialog (EditsWidgets). --}}
@if ($this->canEdit())
    <flux:modal name="widget" class="w-full md:w-[32rem]">
        <form wire:submit="saveWidget" class="space-y-5">
            <flux:heading size="lg">{{ $widgetId ? __('Configure widget') : __('Add widget') }}</flux:heading>

            <flux:select wire:model.live="wType" :label="__('Shows')">
                <flux:select.option value="feed">{{ __('A feed') }}</flux:select.option>
                <flux:select.option value="folder">{{ __('A folder') }}</flux:select.option>
                <flux:select.option value="search">{{ __('A saved search') }}</flux:select.option>
                <flux:select.option value="tag">{{ $dashboard->isTeamDashboard() ? __('Stories with a team tag') : __('Tagged stories') }}</flux:select.option>
                @unless ($dashboard->isTeamDashboard())
                    <flux:select.option value="starred">{{ __('Starred stories') }}</flux:select.option>
                @endunless
                <flux:select.option value="top">{{ __('Top stories') }}</flux:select.option>
                <flux:select.option value="cves">{{ __('Vulnerabilities') }}</flux:select.option>
                <flux:select.option value="watchlist">{{ __('Watchlist stories') }}</flux:select.option>
            </flux:select>

            @switch($wType)
                @case('feed')
                    <flux:select wire:key="w-pick-feed" wire:model="wFeedId" :label="__('Feed')" :placeholder="__('Choose a feed')">
                        @foreach ($this->options['feeds'] as $feed)
                            <flux:select.option :value="$feed['id']">{{ $feed['title'] }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @break
                @case('folder')
                    <flux:select wire:key="w-pick-folder" wire:model="wFolderId" :label="__('Folder')" :placeholder="__('Choose a folder')">
                        @foreach ($this->options['folders'] as $folder)
                            <flux:select.option :value="$folder->id">{{ $folder->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @break
                @case('tag')
                    <flux:select wire:key="w-pick-tag" wire:model="wTagId" :label="__('Tag')" :placeholder="__('Choose a tag')">
                        @foreach ($this->options['tags'] as $tag)
                            <flux:select.option :value="$tag->id">#{{ $tag->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @break
                @case('search')
                    <flux:input wire:key="w-pick-query" wire:model="wQuery" :label="__('Search for')" placeholder="ransomware" />
                    @break
                @case('cves')
                    <flux:select wire:key="w-pick-cves" wire:model="wFilter" :label="__('Which vulnerabilities')">
                        <flux:select.option value="kev">{{ __('Actively exploited (CISA KEV)') }}</flux:select.option>
                        <flux:select.option value="critical">{{ __('Critical (CVSS 9+)') }}</flux:select.option>
                        <flux:select.option value="mentioned">{{ __('All mentioned in the news') }}</flux:select.option>
                    </flux:select>
                    <flux:select wire:key="w-pick-days" wire:model="wDays" :label="__('Mentioned in the last')" data-test="widget-days">
                        @foreach (\App\Models\DashboardWidget::CVE_DAYS as $days)
                            <flux:select.option :value="$days">{{ $days === 1 ? __('24 hours') : trans_choice(':count day|:count days', $days) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @break
            @endswitch

            @if (in_array($wType, \App\Models\DashboardWidget::SCOPED_TYPES, true) && $this->sourceOptions() !== [])
                <flux:checkbox.group wire:key="w-pick-sources" wire:model="wSources" :label="__('Only from')" :description="__('Leave all unchecked to use every feed.')" data-test="widget-sources">
                    <div class="max-h-48 space-y-2 overflow-y-auto pe-1">
                        @foreach ($this->sourceOptions() as $key => $label)
                            <flux:checkbox :value="$key" :label="$label" />
                        @endforeach
                    </div>
                </flux:checkbox.group>
            @endif

            @if ($dashboard->isTeamDashboard() && $wType === 'tag' && $this->options['tags']->isEmpty())
                <flux:text size="sm">{{ __(':team has no tags yet. Team owners and admins create them on the team page.', ['team' => $dashboard->team->name]) }}</flux:text>
            @elseif ($dashboard->isTeamDashboard() && in_array($wType, ['feed', 'folder', 'search', 'tag', 'watchlist', 'top', 'cves'], true))
                <flux:text size="sm">{{ __('Widgets use the feeds, folders, tags and watchlist of :team.', ['team' => $dashboard->team->name]) }}</flux:text>
            @elseif ($this->role !== 'owner' && in_array($wType, ['feed', 'folder', 'tag', 'starred'], true))
                <flux:text size="sm">{{ __('Widgets use :name’s feeds, folders and tags.', ['name' => $dashboard->curatorName()]) }}</flux:text>
            @endif

            <flux:input wire:model="wTitle" :label="__('Title')" :placeholder="__('Optional')" />
            <div class="grid grid-cols-2 gap-4">
                <flux:input type="number" min="3" max="20" wire:model="wLimit" :label="__('Items')" />
                <flux:select wire:model="wSize" :label="__('Width')" data-test="widget-size-select">
                    <flux:select.option value="normal">{{ __('Normal') }}</flux:select.option>
                    <flux:select.option value="wide">{{ __('Wide') }}</flux:select.option>
                    <flux:select.option value="full">{{ __('Full width') }}</flux:select.option>
                </flux:select>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="save-widget">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
@endif
