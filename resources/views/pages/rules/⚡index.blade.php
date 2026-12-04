<?php

use App\Jobs\EvaluateRules;
use App\Models\AlertChannel;
use App\Models\Rule;
use App\Models\Team;
use App\Models\User;
use App\Services\Rules\RuleConditions;
use App\Services\Rules\RuleEvaluator;
use App\Services\Teams\FeedAccess;
use App\Services\Alerts\AlertDispatcher;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule as ValidationRule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Rules')] class extends Component {
    /** '' for your own rules, or the id of a team you own or administer. */
    #[Url(as: 'team')]
    public string $teamId = '';

    public ?int $editingId = null;

    public string $name = '';

    public string $match = 'all';

    /** @var list<array{type: string, value: mixed}> */
    public array $conditions = [];

    public string $highlight = '';

    public string $tagId = '';

    public bool $star = false;

    public bool $later = false;

    public bool $markRead = false;

    public bool $mute = false;

    /** @var list<string> alert channel ids to notify */
    public array $alertChannels = [];

    public bool $applyToRecent = true;

    /** Ready-made rules for the security use case. */
    public const TEMPLATES = [
        'exploited' => ['name' => 'Actively exploited vulnerabilities', 'conditions' => [['type' => 'kev', 'value' => null]], 'actions' => ['highlight' => 'red', 'star' => true]],
        'critical' => ['name' => 'Critical vulnerabilities (CVSS 9+)', 'conditions' => [['type' => 'cvss', 'value' => 9]], 'actions' => ['highlight' => 'orange']],
        'likely' => ['name' => 'Likely to be exploited (EPSS 10%+)', 'conditions' => [['type' => 'epss', 'value' => 10]], 'actions' => ['highlight' => 'amber']],
        'big' => ['name' => 'Big stories (3+ sources)', 'conditions' => [['type' => 'sources', 'value' => 3]], 'actions' => ['highlight' => 'amber']],
    ];

    /** Teams whose rules this user may manage (owner or admin). */
    #[Computed]
    public function managedTeams(): Collection
    {
        return Auth::user()->managedTeams()->get();
    }

    /** The team whose rules are shown, or null for your own. */
    #[Computed]
    public function team(): ?Team
    {
        return $this->teamId !== '' ? $this->managedTeams->firstWhere('id', (int) $this->teamId) : null;
    }

    public function updatedTeamId(): void
    {
        unset($this->team, $this->rules, $this->feeds, $this->folders, $this->channels, $this->tags);
        $this->resetEditor();
    }

    private function owner(): User|Team
    {
        return $this->team ?? Auth::user();
    }

    #[Computed]
    public function rules(): Collection
    {
        return $this->owner()->rules()->get();
    }

    /** Team rules run on the team's shared feeds; yours on every feed you read. */
    #[Computed]
    public function feeds(): Collection
    {
        $subscriptions = $this->team
            ? $this->team->subscriptions()->with('feed:id,title,url')->get()
            : FeedAccess::subscriptions(Auth::user())->with('feed:id,title,url')->orderByRaw('user_id is null')->get();

        return $subscriptions->unique('feed_id')
            ->map(fn ($s) => ['id' => $s->feed_id, 'title' => $s->displayTitle()])
            ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    #[Computed]
    public function folders(): Collection
    {
        if ($this->team) {
            return $this->team->folders()->get();
        }

        return FeedAccess::folders(Auth::user())->with('team:id,name')->orderByRaw('team_id is not null')->orderBy('name')->get()
            ->each(fn ($folder) => $folder->setAttribute('name', $folder->team ? $folder->team->name.' · '.$folder->name : $folder->name));
    }

    #[Computed]
    public function channels(): Collection
    {
        if ($this->team) {
            return AlertChannel::query()->where('team_id', $this->team->id)->orderBy('name')->get(['id', 'name', 'type', 'enabled', 'team_id']);
        }

        return AlertDispatcher::usableChannels(Auth::user())->with('team:id,name')->orderByRaw('team_id is not null')->orderBy('name')
            ->get(['id', 'name', 'type', 'enabled', 'team_id'])
            ->each(fn ($channel) => $channel->setAttribute('name', $channel->team ? $channel->team->name.' · '.$channel->name : $channel->name));
    }

    /** Team rules use the team's tags; your rules your own tags and your teams' shared ones. */
    #[Computed]
    public function tags(): Collection
    {
        if ($this->team) {
            return $this->team->tags()->get();
        }

        return FeedAccess::tags(Auth::user())->with('team:id,name')->orderByRaw('tags.team_id is not null')->orderBy('tags.name')->get()
            ->each(fn ($tag) => $tag->setAttribute('label', $tag->team ? $tag->team->name.' · #'.$tag->name : '#'.$tag->name));
    }

    // --- Editor ---

    public function create(): void
    {
        $this->resetEditor();
        $this->conditions = [['type' => 'keyword', 'value' => '']];

        Flux::modal('rule-editor')->show();
    }

    public function edit(int $id): void
    {
        $rule = $this->findRule($id);

        $this->resetEditor();
        $this->editingId = $rule->id;
        $this->name = $rule->name;
        $this->match = $rule->match;
        $this->conditions = array_values($rule->conditions);
        $this->highlight = (string) ($rule->actions['highlight'] ?? '');
        $this->tagId = (string) ($rule->actions['tag_id'] ?? '');
        $this->star = (bool) ($rule->actions['star'] ?? false);
        $this->later = (bool) ($rule->actions['later'] ?? false);
        $this->markRead = (bool) ($rule->actions['read'] ?? false);
        $this->mute = (bool) ($rule->actions['mute'] ?? false);
        $this->alertChannels = array_map('strval', $rule->actions['alert'] ?? []);
        $this->applyToRecent = false;

        Flux::modal('rule-editor')->show();
    }

    public function addCondition(): void
    {
        $this->conditions[] = ['type' => 'keyword', 'value' => ''];
    }

    public function removeCondition(int $index): void
    {
        unset($this->conditions[$index]);
        $this->conditions = array_values($this->conditions);
    }

    /** Reset the value when the condition type changes. */
    public function updatedConditions(mixed $value, ?string $key = null): void
    {
        // The whole list was replaced: nothing to reset.
        if ($key !== null && str_ends_with($key, '.type')) {
            $index = (int) explode('.', $key)[0];
            $this->conditions[$index]['value'] = match ($value) {
                'cvss' => 9,
                'epss' => 10,
                'sources' => 3,
                'has_cve', 'kev', 'watchlist' => null,
                default => '',
            };
        }
    }

    public function save(RuleEvaluator $evaluator): void
    {
        $data = $this->validated();

        $rule = $this->editingId
            ? tap($this->findRule($this->editingId))->update($data)
            : $this->owner()->rules()->create([...$data, 'position' => (int) $this->owner()->rules()->max('position') + 1]);

        $applied = $this->applyToRecent ? $evaluator->applyToRecent($rule) : 0;

        Flux::modal('rule-editor')->close();
        unset($this->rules);
        $this->dispatch('unread-changed');
        $this->dispatch('tags-changed');

        Flux::toast(variant: 'success', text: $this->applyToRecent
            ? trans_choice('Rule saved. It matched :count story from the last 30 days.|Rule saved. It matched :count stories from the last 30 days.', $applied)
            : __('Rule saved.'));
    }

    public function useTemplate(string $key, RuleEvaluator $evaluator): void
    {
        $template = self::TEMPLATES[$key] ?? null;

        if (! $template) {
            return;
        }

        if ($this->team) {
            // Team rules don't star, save, read or mute for everyone.
            $template['actions'] = array_intersect_key($template['actions'], array_flip(Rule::TEAM_ACTIONS));
        }

        $rule = $this->owner()->rules()->create([...$template, 'match' => 'all', 'position' => (int) $this->owner()->rules()->max('position') + 1]);
        $applied = $evaluator->applyToRecent($rule);

        unset($this->rules);
        $this->dispatch('unread-changed');
        Flux::toast(variant: 'success', text: trans_choice('Added. Matched :count story from the last 30 days.|Added. Matched :count stories from the last 30 days.', $applied));
    }

    public function toggle(int $id): void
    {
        $rule = $this->findRule($id);
        $rule->update(['enabled' => ! $rule->enabled]);
        unset($this->rules);
    }

    public function delete(int $id): void
    {
        $this->findRule($id)->delete();
        unset($this->rules);
    }

    // --- Helpers ---

    /** @return array<string, mixed> */
    private function validated(): array
    {
        $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'match' => ['required', 'in:all,any'],
            'conditions' => ['required', 'array', 'min:1', 'max:10'],
            'conditions.*.type' => ['required', ValidationRule::in(Rule::CONDITION_TYPES)],
            'highlight' => ['nullable', ValidationRule::in(['', ...Rule::HIGHLIGHTS])],
            'tagId' => ['nullable', ValidationRule::in(['', ...$this->tags->pluck('id')->map(fn ($id) => (string) $id)])],
        ], [], ['conditions.*.type' => __('condition')]);

        $conditions = [];
        foreach ($this->conditions as $i => $condition) {
            $conditions[] = $this->cleanCondition($i, $condition);
        }

        $actions = array_filter([
            'highlight' => $this->highlight ?: null,
            'tag_id' => $this->tagId !== '' ? (int) $this->tagId : null,
            'star' => $this->star,
            'later' => $this->later,
            'read' => $this->markRead,
            'mute' => $this->mute,
            // Only channels this user (or team) may use.
            'alert' => $this->channels->pluck('id')->intersect(array_map('intval', $this->alertChannels))->values()->all() ?: null,
        ]);

        if ($this->team) {
            $actions = array_intersect_key($actions, array_flip(Rule::TEAM_ACTIONS));
        }

        if ($actions === []) {
            throw ValidationException::withMessages(['actions' => __('Choose at least one thing for the rule to do.')]);
        }

        return ['name' => $this->name, 'match' => $this->match, 'conditions' => $conditions, 'actions' => $actions];
    }

    /** @return array{type: string, value: mixed} */
    private function cleanCondition(int $i, array $condition): array
    {
        $type = $condition['type'];
        $value = $condition['value'] ?? null;
        $fail = fn (string $message) => throw ValidationException::withMessages(["conditions.{$i}.value" => $message]);

        $value = match ($type) {
            'keyword', 'not_keyword', 'title' => trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 500) : $fail(__('Enter one or more words, separated by commas.')),
            'regex' => RuleConditions::isValidRegex((string) $value) ? (string) $value : $fail(__('That is not a valid regular expression.')),
            'feed' => $this->feeds->contains('id', (int) $value) ? (int) $value : $fail(__('Pick one of your feeds.')),
            'folder' => $this->folders->contains('id', (int) $value) ? (int) $value : $fail(__('Pick one of your folders.')),
            'cvss' => is_numeric($value) && $value >= 0 && $value <= 10 ? round((float) $value, 1) : $fail(__('Enter a score from 0 to 10.')),
            'epss' => is_numeric($value) && $value > 0 && $value <= 100 ? round((float) $value, 1) : $fail(__('Enter a percentage above 0, up to 100.')),
            'sources' => is_numeric($value) && $value >= 2 && $value <= 50 ? (int) $value : $fail(__('Enter a number from 2 to 50.')),
            default => null,
        };

        return ['type' => $type, 'value' => $value];
    }

    private function findRule(int $id): Rule
    {
        return $this->owner()->rules()->findOrFail($id);
    }

    private function resetEditor(): void
    {
        $this->reset('editingId', 'name', 'match', 'conditions', 'highlight', 'tagId', 'star', 'later', 'markRead', 'mute', 'alertChannels');
        $this->applyToRecent = true;
        $this->resetErrorBag();
    }

    /** Human summary of a rule, e.g. "mentions an exploited CVE → highlight red, star". */
    public function describe(Rule $rule): string
    {
        $feeds = $this->feeds->pluck('title', 'id');
        $folders = $this->folders->pluck('name', 'id');

        $conditions = collect($rule->conditions)->map(fn ($c) => match ($c['type']) {
            'keyword' => __('text has “:v”', ['v' => $c['value']]),
            'not_keyword' => __('text lacks “:v”', ['v' => $c['value']]),
            'title' => __('title has “:v”', ['v' => $c['value']]),
            'regex' => __('matches /:v/', ['v' => $c['value']]),
            'feed' => __('from :v', ['v' => $feeds[$c['value']] ?? __('a removed feed')]),
            'folder' => __('in :v', ['v' => $folders[$c['value']] ?? __('a removed folder')]),
            'has_cve' => __('mentions a CVE'),
            'cvss' => __('CVSS ≥ :v', ['v' => $c['value']]),
            'epss' => __('EPSS ≥ :v%', ['v' => $c['value']]),
            'kev' => __('actively exploited'),
            'watchlist' => $rule->isTeamRule() ? __('on the team watchlist') : __('on my watchlist'),
            'sources' => __(':v+ sources', ['v' => $c['value']]),
            default => $c['type'],
        })->implode($rule->match === 'any' ? ' '.__('or').' ' : ' '.__('and').' ');

        $tags = $this->tags->pluck('name', 'id');
        $highlightFor = $rule->isTeamRule() ? ' '.__('for everyone') : '';
        $a = $rule->actions;
        $actions = collect([
            ! empty($a['highlight']) ? __('highlight :c', ['c' => $a['highlight']]).$highlightFor : null,
            ! empty($a['tag_id']) ? '#'.($tags[$a['tag_id']] ?? '?') : null,
            ! empty($a['star']) ? __('star') : null,
            ! empty($a['later']) ? __('read later') : null,
            ! empty($a['read']) ? __('mark read') : null,
            ! empty($a['mute']) ? __('mute') : null,
            ! empty($a['alert']) ? __('alert') : null,
        ])->filter()->implode(', ');

        return "{$conditions} → {$actions}";
    }
}; ?>

<div class="mx-auto w-full max-w-4xl space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Rules') }}</flux:heading>
            <flux:text class="mt-1 max-w-xl">{{ __('Decide what matters. When a new story matches a rule, Newsstand highlights, tags, stars or mutes it for you. Each rule acts on a story once, so undoing an action sticks.') }}</flux:text>
        </div>
        <div class="flex items-center gap-2">
            @if ($this->managedTeams->isNotEmpty())
                <flux:select size="sm" class="!w-56" wire:model.live="teamId" data-test="rules-team">
                    <flux:select.option value="">{{ __('Your rules') }}</flux:select.option>
                    @foreach ($this->managedTeams as $t)
                        <flux:select.option value="{{ $t->id }}">{{ __('Team: :name', ['name' => $t->name]) }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <flux:button variant="primary" icon="plus" wire:click="create" data-test="new-rule">{{ __('New rule') }}</flux:button>
        </div>
    </div>

    @if ($this->team)
        <flux:callout icon="user-group" data-test="team-rules-note">
            <flux:callout.text>{{ __('Rules of :team run on the team’s shared feeds. They can add a team tag, highlight a story for everyone in the team and alert the team’s channels. Starring, saving, reading and muting stay personal.', ['team' => $this->team->name]) }}</flux:callout.text>
        </flux:callout>
    @endif

    @if ($this->rules->isEmpty())
        <flux:card class="space-y-4">
            <flux:heading size="lg">{{ __('Start with a security preset') }}</flux:heading>
            <div class="grid gap-3 md:grid-cols-2">
                @foreach ([
                    'exploited' => ['fire', __('Actively exploited'), $this->team ? __('Stories about CVEs in CISA’s Known Exploited Vulnerabilities list: highlight red for everyone.') : __('Stories about CVEs in CISA’s Known Exploited Vulnerabilities list: highlight red and star.')],
                    'critical' => ['shield-exclamation', __('Critical CVEs'), __('Stories mentioning a CVE with CVSS 9.0 or higher: highlight orange.')],
                    'likely' => ['arrow-trending-up', __('Likely to be exploited'), __('Stories mentioning a CVE that FIRST’s EPSS gives a 10% or higher chance of exploitation: highlight amber.')],
                    'big' => ['newspaper', __('Big stories'), __('Stories covered by 3 or more of your feeds: highlight amber.')],
                ] as $key => [$icon, $title, $text])
                    <button type="button" wire:click="useTemplate('{{ $key }}')" data-test="template-{{ $key }}"
                        class="rounded-xl border border-zinc-200 p-4 text-start transition hover:border-emerald-500 hover:bg-emerald-50/50 dark:border-zinc-700 dark:hover:bg-emerald-950/30">
                        <flux:icon :name="$icon" class="text-emerald-700 dark:text-emerald-400" />
                        <div class="mt-2 font-serif text-lg font-semibold">{{ $title }}</div>
                        <div class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $text }}</div>
                    </button>
                @endforeach
            </div>
        </flux:card>
    @else
        <div class="space-y-2">
            @foreach ($this->rules as $rule)
                <div class="flex items-center gap-4 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-800/60" wire:key="rule-{{ $rule->id }}">
                    <flux:switch :checked="$rule->enabled" wire:click="toggle({{ $rule->id }})" />
                    <div @class(['min-w-0 flex-1', 'opacity-50' => ! $rule->enabled])>
                        <div class="flex items-center gap-2">
                            @if (! empty($rule->actions['highlight']))
                                <span @class(['size-2.5 shrink-0 rounded-full', 'highlight-bar-'.$rule->actions['highlight']])></span>
                            @endif
                            <span class="truncate font-medium">{{ $rule->name }}</span>
                        </div>
                        <div class="mt-0.5 truncate text-sm text-zinc-500 dark:text-zinc-400">{{ $this->describe($rule) }}</div>
                    </div>
                    <span class="shrink-0 text-xs text-zinc-500">{{ trans_choice(':count match|:count matches', $rule->matches_count) }}</span>
                    <flux:button size="sm" variant="subtle" icon="pencil" wire:click="edit({{ $rule->id }})" :tooltip="__('Edit')" />
                    <flux:button size="sm" variant="subtle" icon="trash" wire:click="delete({{ $rule->id }})"
                        wire:confirm="{{ __('Delete this rule? Stories it already changed stay as they are.') }}" :tooltip="__('Delete')" />
                </div>
            @endforeach
        </div>
    @endif

    {{-- Editor --}}
    <flux:modal name="rule-editor" class="w-full md:w-[40rem]">
        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">{{ $editingId ? __('Edit rule') : __('New rule') }}</flux:heading>

            <flux:input wire:model="name" :label="__('Name')" :placeholder="__('e.g. Fortinet or Ivanti news')" />

            <div class="space-y-3">
                <div class="flex items-center gap-2 text-sm">
                    <span>{{ __('When a story matches') }}</span>
                    <flux:select wire:model="match" size="sm" class="!w-28">
                        <flux:select.option value="all">{{ __('all') }}</flux:select.option>
                        <flux:select.option value="any">{{ __('any') }}</flux:select.option>
                    </flux:select>
                    <span>{{ __('of these conditions:') }}</span>
                </div>

                @foreach ($conditions as $i => $condition)
                    <div class="flex items-start gap-2" wire:key="condition-{{ $i }}">
                        <flux:select wire:model.live="conditions.{{ $i }}.type" size="sm" class="!w-52 shrink-0">
                            <flux:select.option value="keyword">{{ __('Text contains') }}</flux:select.option>
                            <flux:select.option value="title">{{ __('Title contains') }}</flux:select.option>
                            <flux:select.option value="not_keyword">{{ __('Text does not contain') }}</flux:select.option>
                            <flux:select.option value="regex">{{ __('Text matches regex') }}</flux:select.option>
                            <flux:select.option value="feed">{{ __('Feed is') }}</flux:select.option>
                            <flux:select.option value="folder">{{ __('Folder is') }}</flux:select.option>
                            <flux:select.option value="has_cve">{{ __('Mentions a CVE') }}</flux:select.option>
                            <flux:select.option value="cvss">{{ __('CVSS score at least') }}</flux:select.option>
                            <flux:select.option value="epss">{{ __('Exploit chance (EPSS) at least') }}</flux:select.option>
                            <flux:select.option value="kev">{{ __('Actively exploited (KEV)') }}</flux:select.option>
                            <flux:select.option value="sources">{{ __('Covered by at least') }}</flux:select.option>
                            <flux:select.option value="watchlist">{{ $this->team ? __('Concerns the team watchlist') : __('Concerns my watchlist') }}</flux:select.option>
                        </flux:select>

                        <div class="min-w-0 flex-1">
                            @switch($condition['type'] ?? 'keyword')
                                @case('feed')
                                    <flux:select wire:model="conditions.{{ $i }}.value" size="sm" :placeholder="__('Choose a feed')">
                                        @foreach ($this->feeds as $feed)
                                            <flux:select.option :value="$feed['id']">{{ $feed['title'] }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    @break
                                @case('folder')
                                    <flux:select wire:model="conditions.{{ $i }}.value" size="sm" :placeholder="__('Choose a folder')">
                                        @foreach ($this->folders as $folder)
                                            <flux:select.option :value="$folder->id">{{ $folder->name }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    @break
                                @case('cvss')
                                    <flux:input type="number" step="0.1" min="0" max="10" wire:model="conditions.{{ $i }}.value" size="sm" />
                                    @break
                                @case('epss')
                                    <flux:input type="number" step="0.1" min="0.1" max="100" wire:model="conditions.{{ $i }}.value" size="sm" suffix="%" />
                                    @break
                                @case('sources')
                                    <flux:input type="number" min="2" max="50" wire:model="conditions.{{ $i }}.value" size="sm" :suffix="__('sources')" />
                                    @break
                                @case('has_cve')
                                @case('kev')
                                @case('watchlist')
                                    <div class="py-1.5 text-sm text-zinc-500">{{ __('No value needed.') }}</div>
                                    @break
                                @default
                                    <flux:input wire:model="conditions.{{ $i }}.value" size="sm"
                                        :placeholder="($condition['type'] ?? '') === 'regex' ? 'fortinet|fortios' : __('ransomware, zero-day, “supply chain”')" />
                            @endswitch
                            <flux:error name="conditions.{{ $i }}.value" />
                        </div>

                        <flux:button size="sm" variant="subtle" icon="x-mark" wire:click="removeCondition({{ $i }})" :disabled="count($conditions) === 1" />
                    </div>
                @endforeach

                <flux:button size="sm" variant="ghost" icon="plus" wire:click="addCondition" :disabled="count($conditions) >= 10">{{ __('Add condition') }}</flux:button>
                <flux:error name="conditions" />
            </div>

            <div class="space-y-3">
                <flux:text class="font-medium text-zinc-800 dark:text-zinc-200">{{ __('Then:') }}</flux:text>
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:select wire:model="highlight" :label="$this->team ? __('Highlight for everyone') : __('Highlight')" size="sm">
                        <flux:select.option value="">{{ __('No highlight') }}</flux:select.option>
                        @foreach (\App\Models\Rule::HIGHLIGHTS as $color)
                            <flux:select.option :value="$color">{{ ucfirst($color) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="tagId" :label="$this->team ? __('Add team tag') : __('Add tag')" size="sm" data-test="rule-tag">
                        <flux:select.option value="">{{ __('No tag') }}</flux:select.option>
                        @foreach ($this->tags as $tag)
                            <flux:select.option :value="$tag->id">{{ $tag->label ?? '#'.$tag->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                @unless ($this->team)
                    <div class="grid gap-2 sm:grid-cols-2">
                        <flux:checkbox wire:model="star" :label="__('Star it')" />
                        <flux:checkbox wire:model="later" :label="__('Save for later')" />
                        <flux:checkbox wire:model="markRead" :label="__('Mark as read')" />
                        <flux:checkbox wire:model="mute" :label="__('Mute (hide from lists)')" />
                    </div>
                @endunless
                <div class="space-y-2">
                    <flux:text size="sm" class="font-medium text-zinc-700 dark:text-zinc-300">{{ __('Send alert to') }}</flux:text>
                    @forelse ($this->channels as $channel)
                        <flux:checkbox wire:model="alertChannels" :value="(string) $channel->id" :label="$channel->name.' ('.\App\Models\AlertChannel::label($channel->type).')'" data-test="rule-alert-{{ $channel->id }}" />
                    @empty
                        <flux:text size="sm"><flux:link :href="route('alerts.edit', $this->team ? ['team' => $this->team->id] : [])" wire:navigate>{{ __('Add an alert channel') }}</flux:link> {{ __('to get notified when this rule matches.') }}</flux:text>
                    @endforelse
                </div>
                <flux:error name="actions" />
            </div>

            <flux:checkbox wire:model="applyToRecent" :label="__('Also apply to stories from the last 30 days')" />

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="save-rule">{{ __('Save rule') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
