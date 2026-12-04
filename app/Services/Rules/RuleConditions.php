<?php

namespace App\Services\Rules;

use App\Models\Entry;
use App\Models\Rule;
use Illuminate\Support\Facades\DB;

/**
 * Whether a rule's conditions match a story. See Rule for the condition types.
 *
 * Before evaluating a batch of stories, preload() fetches their watchlist hits in one query; without it (the rule
 * editor's preview) the watchlist condition asks the database per story.
 */
class RuleConditions
{
    /** @var array<int, list<array{user_id: int|null, team_id: int|null}>> entry id => owners of the watchlist items it hit */
    private array $watchlistHits = [];

    /** @var array<int, list<int>> user id => team ids */
    private array $teamIds = [];

    /** @param list<int> $entryIds */
    public function preload(array $entryIds): void
    {
        $this->watchlistHits = array_fill_keys($entryIds, []);

        $hits = DB::table('watchlist_hits')
            ->join('watchlist_items', 'watchlist_items.id', '=', 'watchlist_hits.watchlist_item_id')
            ->whereIn('watchlist_hits.entry_id', $entryIds)
            ->get(['watchlist_hits.entry_id', 'watchlist_items.user_id', 'watchlist_items.team_id']);

        foreach ($hits as $hit) {
            $this->watchlistHits[(int) $hit->entry_id][] = [
                'user_id' => $hit->user_id === null ? null : (int) $hit->user_id,
                'team_id' => $hit->team_id === null ? null : (int) $hit->team_id,
            ];
        }
    }

    public function forget(): void
    {
        $this->watchlistHits = $this->teamIds = [];
    }

    public function matches(Rule $rule, Entry $entry, ?int $folderId): bool
    {
        $conditions = collect($rule->conditions)->filter(fn ($c) => in_array($c['type'] ?? null, Rule::CONDITION_TYPES, true));

        if ($conditions->isEmpty()) {
            return false;
        }

        $text = mb_strtolower(implode("\n", [$entry->title, $entry->summary, strip_tags((string) $entry->content)]));
        $title = mb_strtolower((string) $entry->title);

        $check = fn (array $c) => $this->condition($c, $entry, $text, $title, $folderId, $rule);

        return $rule->match === 'any' ? $conditions->contains($check) : $conditions->every($check);
    }

    /** @param array{type?: string, value?: mixed} $c */
    private function condition(array $c, Entry $entry, string $text, string $title, ?int $folderId, Rule $rule): bool
    {
        $value = $c['value'] ?? null;

        return match ($c['type'] ?? null) {
            'keyword' => self::containsAny($text, $value),
            'not_keyword' => ! self::containsAny($text, $value),
            'title' => self::containsAny($title, $value),
            'regex' => self::regexMatches((string) $value, $text),
            'feed' => (int) $value === $entry->feed_id,
            'folder' => $folderId !== null && (int) $value === $folderId,
            'has_cve' => $entry->cves->isNotEmpty(),
            'cvss' => $entry->cves->contains(fn ($cve) => $cve->cvss_score !== null && $cve->cvss_score >= (float) $value),
            'epss' => $entry->cves->contains(fn ($cve) => $cve->epss_score !== null && round($cve->epss_score * 100, 3) >= (float) $value),
            'kev' => $entry->cves->contains('in_kev', true),
            'watchlist' => $this->onWatchlist($entry, $rule),
            'sources' => ($entry->cluster->size ?? 1) >= max(2, (int) $value),
            default => false,
        };
    }

    /** Whether the story hit a watchlist item of the rule's team, or of the rule's owner or their teams. */
    private function onWatchlist(Entry $entry, Rule $rule): bool
    {
        $userId = $rule->user_id;

        if (isset($this->watchlistHits[$entry->id])) {
            $teams = $rule->isTeamRule()
                ? [(int) $rule->team_id]
                : ($this->teamIds[(int) $userId] ??= array_values(DB::table('team_user')->where('user_id', $userId)->pluck('team_id')->map(fn ($id) => (int) $id)->all()));

            foreach ($this->watchlistHits[$entry->id] as $hit) {
                if (in_array($hit['team_id'], $teams, true) || (! $rule->isTeamRule() && $hit['user_id'] === $userId)) {
                    return true;
                }
            }

            return false;
        }

        // Not preloaded (e.g. the rule editor's preview).
        return DB::table('watchlist_hits')
            ->join('watchlist_items', 'watchlist_items.id', '=', 'watchlist_hits.watchlist_item_id')
            ->where(fn ($q) => $rule->isTeamRule()
                ? $q->where('watchlist_items.team_id', $rule->team_id)
                : $q->where('watchlist_items.user_id', $userId)
                    ->orWhereIn('watchlist_items.team_id', DB::table('team_user')->select('team_id')->where('user_id', $userId)))
            ->where('watchlist_hits.entry_id', $entry->id)
            ->exists();
    }

    /** Comma-separated words or phrases; any match counts. */
    public static function containsAny(string $haystack, mixed $value): bool
    {
        foreach (explode(',', mb_strtolower((string) $value)) as $needle) {
            $needle = trim($needle);

            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** Case-insensitive; an invalid pattern never matches. */
    public static function regexMatches(string $pattern, string $subject): bool
    {
        if ($pattern === '') {
            return false;
        }

        return @preg_match(self::delimit($pattern), $subject) === 1;
    }

    public static function isValidRegex(string $pattern): bool
    {
        return $pattern !== '' && @preg_match(self::delimit($pattern), '') !== false;
    }

    private static function delimit(string $pattern): string
    {
        return '~'.str_replace('~', '\~', $pattern).'~iu';
    }
}
