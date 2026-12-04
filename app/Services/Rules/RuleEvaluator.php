<?php

namespace App\Services\Rules;

use App\Models\Entry;
use App\Models\Rule;
use App\Models\User;
use App\Services\Reader\EntryQuery;
use App\Services\Reader\ReaderSource;
use App\Services\Teams\FeedAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Applies users' and teams' rules to stories. Each rule applies to a story at most once
 * (tracked in rule_entry), so a user can undo an action without it coming back.
 * Non-matches are not recorded: stories are re-evaluated when their CVE scores,
 * KEV status or source count change, and may match then.
 *
 * Which rules run on which stories is decided here; whether a rule matches is RuleConditions, what it then does is
 * RuleActions.
 */
class RuleEvaluator
{
    /** Whether matching rules may send alerts (off while back-filling). */
    private bool $notify = true;

    /** @var array<int, array<int, true>> entry id => rule ids already applied, for the stories being evaluated */
    private array $done = [];

    public function __construct(
        private RuleConditions $conditions,
        private RuleActions $actions,
    ) {}

    /**
     * Evaluate every subscriber's rules against these entries.
     *
     * @param  list<int>  $entryIds
     * @return int number of rule matches applied
     */
    public function evaluateEntries(array $entryIds): int
    {
        if ($entryIds === []) {
            return 0;
        }

        $entries = Entry::with(['cves', 'cluster'])->whereKey($entryIds)->get();
        $applied = 0;
        $this->preload($entries);

        try {
            foreach ($entries->groupBy('feed_id') as $feedId => $feedEntries) {
                // Personal subscribers and members of teams that follow the feed.
                $readers = FeedAccess::readersOf((int) $feedId);
                $rulesByUser = Rule::whereIn('user_id', $readers->keys())->where('enabled', true)->orderBy('position')->get()->groupBy('user_id');
                $users = User::query()->whereKey($rulesByUser->keys())->get()->keyBy('id');

                foreach ($readers as $userId => $folderId) {
                    $rules = $rulesByUser->get($userId);
                    $user = $users->get($userId);

                    if (! $rules || ! $user) {
                        continue;
                    }

                    foreach ($feedEntries as $entry) {
                        $applied += $this->evaluate($user, $rules, $entry, $folderId);
                    }
                }

                // Teams that share the feed run their team rules once per story.
                $teamFolders = DB::table('subscriptions')->where('feed_id', (int) $feedId)->whereNotNull('team_id')->pluck('folder_id', 'team_id');
                $rulesByTeam = Rule::whereIn('team_id', $teamFolders->keys())->where('enabled', true)->orderBy('position')->get()->groupBy('team_id');

                foreach ($teamFolders as $teamId => $folderId) {
                    $rules = $rulesByTeam->get($teamId);

                    foreach ($rules ? $feedEntries : [] as $entry) {
                        $applied += $this->evaluate(null, $rules, $entry, $folderId === null ? null : (int) $folderId);
                    }
                }
            }
        } finally {
            $this->forget();
        }

        return $applied;
    }

    /**
     * Run one rule over the user's stories from the last N days ("apply to existing").
     *
     * @return int number of matches
     */
    public function applyToRecent(Rule $rule, int $days = 30): int
    {
        // Back-filling: apply highlights/tags/etc., but don't send alerts about old news.
        $this->notify = false;

        try {
            return $rule->isTeamRule() ? $this->backfillTeam($rule, $days) : $this->backfill($rule, $days);
        } finally {
            $this->notify = true;
            $this->forget();
        }
    }

    /** Whether a single rule matches an entry (used by the rule editor preview, too). */
    public function matches(Rule $rule, Entry $entry, ?int $folderId): bool
    {
        return $this->conditions->matches($rule, $entry, $folderId);
    }

    /**
     * Load what evaluate() and the watchlist condition need for these stories in a
     * few queries, instead of several per story and reader.
     *
     * @param  Collection<int, Entry>  $entries
     */
    private function preload(Collection $entries): void
    {
        $ids = array_values($entries->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->done = array_fill_keys($ids, []);

        foreach (DB::table('rule_entry')->whereIn('entry_id', $ids)->get(['entry_id', 'rule_id']) as $row) {
            $this->done[(int) $row->entry_id][(int) $row->rule_id] = true;
        }

        $this->conditions->preload($ids);
    }

    private function forget(): void
    {
        $this->done = [];
        $this->conditions->forget();
    }

    private function backfill(Rule $rule, int $days): int
    {
        $user = $rule->user;

        if ($user === null) {
            return 0;
        }

        // Team folders first, so the user's own folder wins for feeds in both.
        $folders = FeedAccess::subscriptions($user)->orderByRaw('subscriptions.user_id is not null')->pluck('folder_id', 'feed_id');

        $applied = 0;

        app(EntryQuery::class)
            ->for($user, ReaderSource::all())
            ->where('entries.published_at', '>=', now()->subDays($days))
            ->with(['cves', 'cluster'])
            ->reorder()
            ->orderBy('entries.id')
            ->chunk(200, function (Collection $entries) use ($user, $rule, $folders, &$applied) {
                $this->preload($entries);

                foreach ($entries as $entry) {
                    $applied += $this->evaluate($user, collect([$rule]), $entry, $folders[$entry->feed_id] ?? null);
                }
            });

        return $applied;
    }

    /** A team rule over the team's shared feeds from the last N days. */
    private function backfillTeam(Rule $rule, int $days): int
    {
        $folders = DB::table('subscriptions')->where('team_id', $rule->team_id)->pluck('folder_id', 'feed_id');
        $applied = 0;

        Entry::query()
            ->whereIn('feed_id', $folders->keys())
            ->where('published_at', '>=', now()->subDays($days))
            ->with(['cves', 'cluster'])
            ->orderBy('id')
            ->chunk(200, function (Collection $entries) use ($rule, $folders, &$applied) {
                $this->preload($entries);

                foreach ($entries as $entry) {
                    $folderId = $folders[$entry->feed_id] ?? null;
                    $applied += $this->evaluate(null, collect([$rule]), $entry, $folderId === null ? null : (int) $folderId);
                }
            });

        return $applied;
    }

    /**
     * @param  User|null  $user  the rules' owner; null for team rules
     * @param  Collection<int, Rule>  $rules
     */
    private function evaluate(?User $user, Collection $rules, Entry $entry, ?int $folderId): int
    {
        $done = $this->done[$entry->id]
            ?? DB::table('rule_entry')->where('entry_id', $entry->id)->whereIn('rule_id', $rules->pluck('id'))->pluck('rule_id')->flip()->all();
        $applied = 0;

        foreach ($rules as $rule) {
            if (isset($done[$rule->id]) || ! $this->conditions->matches($rule, $entry, $folderId)) {
                continue;
            }

            // Claim the match first: when two jobs evaluate the same story at once,
            // only the one whose insert lands applies the rule.
            if (DB::table('rule_entry')->insertOrIgnore(['rule_id' => $rule->id, 'entry_id' => $entry->id, 'created_at' => now()]) === 0) {
                continue;
            }

            if ($rule->isTeamRule()) {
                $this->actions->applyForTeam($rule, $entry, $this->notify);
            } elseif ($user !== null) {
                $this->actions->apply($user, $rule, $entry, $this->notify);
            }

            $rule->increment('matches_count');
            $applied++;
        }

        return $applied;
    }
}
