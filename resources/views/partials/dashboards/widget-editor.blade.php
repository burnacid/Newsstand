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
                    <flux:select.option value="later">{{ __('Read later') }}</flux:select.option>
                @endunless
                <flux:select.option value="top">{{ __('Top stories') }}</flux:select.option>
                <flux:select.option value="cves">{{ __('Vulnerabilities in the news') }}</flux:select.option>
                <flux:select.option value="kev">{{ __('New in CISA KEV') }}</flux:select.option>
                <flux:select.option value="watchlist">{{ __('Watchlist stories') }}</flux:select.option>
                <flux:select.option value="products">{{ __('Watched products') }}</flux:select.option>
                <flux:select.option value="vendors">{{ __('Trending vendors') }}</flux:select.option>
                <flux:select.option value="stats">{{ __('At a glance (counts)') }}</flux:select.option>
                <flux:select.option value="notes">{{ $dashboard->isTeamDashboard() ? __('Recent team notes') : __('My recent notes') }}</flux:select.option>
                <flux:select.option value="note">{{ __('A note (your own text)') }}</flux:select.option>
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
                        <flux:select.option value="likely">{{ __('Likely to be exploited (EPSS 10%+)') }}</flux:select.option>
                        <flux:select.option value="ransomware">{{ __('Used in ransomware') }}</flux:select.option>
                        <flux:select.option value="mentioned">{{ __('All mentioned in the news') }}</flux:select.option>
                    </flux:select>
                    @break
                @case('note')
                    <flux:textarea wire:key="w-pick-body" wire:model="wBody" :label="__('Text')" rows="8" data-test="widget-body"
                        :description="__('Markdown: **bold**, _italic_, - lists, [links](https://…).')" />
                    @break
            @endswitch

            @if (in_array($wType, \App\Models\DashboardWidget::WINDOWED_TYPES, true))
                <flux:select wire:key="w-pick-days" wire:model="wDays" :label="$wType === 'kev' ? __('Added in the last') : __('In the last')" data-test="widget-days">
                    @foreach (\App\Models\DashboardWidget::WINDOW_DAYS as $days)
                        <flux:select.option :value="$days">{{ $days === 1 ? __('24 hours') : trans_choice(':count day|:count days', $days) }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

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
            @elseif ($wType === 'kev')
                <flux:text size="sm">{{ __('The whole CISA catalog, whether or not your feeds covered it yet.') }}</flux:text>
            @elseif ($wType === 'notes' && ! $dashboard->isTeamDashboard())
                <flux:text size="sm">{{ __('Everyone who can see this dashboard sees :name’s notes here, also private ones. Never shown on a public link.', ['name' => $dashboard->curatorName()]) }}</flux:text>
            @elseif ($dashboard->isTeamDashboard() && ! in_array($wType, ['note', 'kev'], true))
                <flux:text size="sm">{{ __('Widgets use the feeds, folders, tags, watchlist and notes of :team.', ['team' => $dashboard->team->name]) }}</flux:text>
            @elseif ($this->role !== 'owner' && in_array($wType, ['feed', 'folder', 'tag', 'starred', 'later', 'products'], true))
                <flux:text size="sm">{{ __('Widgets use :name’s feeds, folders, tags and watchlist.', ['name' => $dashboard->curatorName()]) }}</flux:text>
            @endif
            @if ($wType === 'later')
                <flux:text size="sm">{{ __('Never shown on a public link.') }}</flux:text>
            @endif

            <flux:input wire:model="wTitle" :label="__('Title')" :placeholder="__('Optional')" />
            <div class="grid grid-cols-3 gap-4">
                @unless (in_array($wType, \App\Models\DashboardWidget::UNCOUNTED_TYPES, true))
                    <flux:input type="number" min="3" max="20" wire:model="wLimit" :label="__('Items')" />
                @endunless
<flux:select wire:model="wWidth" :label="__('Width')" data-test="widget-width-select">
                    @foreach (collect(\App\Models\DashboardWidget::WIDTHS)->push($wWidth)->unique()->sort() as $w)
                        <flux:select.option :value="$w">{{ \App\Models\DashboardWidget::widthLabel($w) }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="wHeight" :label="__('Height')" data-test="widget-height-select">
                    @foreach (collect(\App\Models\DashboardWidget::HEIGHTS)->push($wHeight)->unique()->sort() as $h)
                        <flux:select.option :value="$h">{{ \App\Models\DashboardWidget::heightLabel($h) }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="save-widget">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
@endif
