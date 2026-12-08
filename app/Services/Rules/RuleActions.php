<?php

namespace App\Services\Rules;

use App\Models\Entry;
use App\Models\Rule;
use App\Models\Tag;
use App\Models\User;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Alerts\AlertMessage;
use App\Services\Reader\EntryStates;
use App\Services\Teams\FeedAccess;

/**
 * What a matching rule does to a story: highlight, star, save, mark read or mute it for its owner, tag it, and
 * alert the owner's channels. Team rules tag with a team tag, highlight for every member and alert the team.
 */
class RuleActions
{
    public function __construct(private EntryStates $states) {}

    /** A personal rule. $notify: false while back-filling, so old news doesn't alert. */
    public function apply(User $user, Rule $rule, Entry $entry, bool $notify): void
    {
        $actions = $rule->actions;
        $now = now();

        $state = array_filter([
            'highlight' => in_array($actions['highlight'] ?? null, Rule::HIGHLIGHTS, true) ? $actions['highlight'] : null,
            'starred_at' => ! empty($actions['star']) ? $now : null,
            'read_later_at' => ! empty($actions['later']) ? $now : null,
            'read_at' => ! empty($actions['read']) || ! empty($actions['mute']) ? $now : null,
            'muted_at' => ! empty($actions['mute']) ? $now : null,
        ]);

        if ($state !== []) {
            $this->states->setColumns($user, $entry->id, $state);
        }

        // Personal rules may use the user's own tags and their teams' shared tags.
        if (! empty($actions['tag_id']) && ($tag = FeedAccess::tags($user)->whereKey((int) $actions['tag_id'])->first())) {
            $tag->entries()->syncWithoutDetaching([$entry->id => ['created_at' => $now]]);
        }

        if ($this->shouldAlert($rule, $entry, $notify)) {
            app(AlertDispatcher::class)->notifyChannels($user, $actions['alert'], $this->alertMessage($rule, $entry), 'entry:'.$entry->id);
        }
    }

    /** A team rule: a team tag, a highlight for every member, the team's alert channels. */
    public function applyForTeam(Rule $rule, Entry $entry, bool $notify): void
    {
        $actions = $rule->actions;
        $team = $rule->team;

        if (! $team) {
            return;
        }

        if (in_array($actions['highlight'] ?? null, Rule::HIGHLIGHTS, true)) {
            $members = array_values($team->members()->pluck('users.id')->map(fn ($id) => (int) $id)->all());
            $this->states->setColumnsFor($members, $entry->id, ['highlight' => $actions['highlight']]);
        }

        if (! empty($actions['tag_id']) && ($tag = Tag::query()->where('team_id', $team->id)->whereKey((int) $actions['tag_id'])->first())) {
            $tag->entries()->syncWithoutDetaching([$entry->id => ['created_at' => now()]]);
        }

        if ($this->shouldAlert($rule, $entry, $notify)) {
            app(AlertDispatcher::class)->notifyTeamChannels($team, $actions['alert'], $this->alertMessage($rule, $entry), 'entry:'.$entry->id);
        }
    }

    /** Alerts only for live, recent stories, never while back-filling a new rule. */
    private function shouldAlert(Rule $rule, Entry $entry, bool $notify): bool
    {
        $recent = $entry->published_at->greaterThanOrEqualTo(now()->subDays(config('newsstand.alerts.max_story_age_days')));

        return $notify && $recent && ! empty($rule->actions['alert']) && is_array($rule->actions['alert']);
    }

    private function alertMessage(Rule $rule, Entry $entry): AlertMessage
    {
        $level = $entry->cves->contains('in_kev', true) ? 'critical' : ($entry->cves->isNotEmpty() ? 'high' : 'info');

        return AlertMessage::forEntry($entry, 'Rule: '.$rule->name, $level);
    }
}
