<?php

namespace App\Services\Security;

use App\Jobs\EvaluateRules;
use App\Models\Cve;
use App\Models\Rule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * EPSS scores from FIRST (https://www.first.org/epss/): the chance a CVE is exploited in the next 30 days.
 * FIRST publishes new scores once a day; each CVE is checked at most about once a day, 100 per request.
 */
class EpssSync
{
    public const BATCH = 100;

    /** Checks per run, so a big backlog spreads over several runs instead of one long burst. */
    public const MAX_PER_RUN = 5000;

    /** @return array{checked: int, scored: int, raised: int} */
    public function sync(?int $limit = null, bool $all = false): array
    {
        $cves = Cve::query()
            ->when(! $all, fn ($q) => $q->where(fn ($q) => $q
                ->whereNull('epss_checked_at')
                ->orWhere('epss_checked_at', '<', now()->subHours(20))))
            ->orderByRaw('epss_checked_at is not null')
            ->orderBy('epss_checked_at')
            ->orderByDesc('id')
            ->limit($limit ?? self::MAX_PER_RUN)
            ->get(['id', 'cve_id', 'epss_score']);

        $scored = 0;
        $raised = [];

        foreach ($cves->chunk(self::BATCH) as $batch) {
            $result = $this->update($batch);
            $scored += $result['scored'];
            array_push($raised, ...$result['raised']);
        }

        $this->reevaluate($raised);

        return ['checked' => $cves->count(), 'scored' => $scored, 'raised' => count($raised)];
    }

    /**
     * Fetch and store scores for up to 100 CVEs.
     *
     * @param  Collection<int, Cve>  $cves
     * @return array{scored: int, raised: list<int>} raised: ids of CVEs whose score went up
     */
    public function update(Collection $cves): array
    {
        $scores = $this->fetch(array_values($cves->map(fn (Cve $cve): string => $cve->cve_id)->all()));
        $now = now();
        $raised = [];

        DB::transaction(function () use ($cves, $scores, $now, &$raised) {
            foreach ($cves as $cve) {
                $score = $scores[$cve->cve_id] ?? null;

                // Not (yet) scored by FIRST: brand-new or rejected CVEs. Try again tomorrow.
                if ($score === null) {
                    Cve::whereKey($cve->id)->update(['epss_checked_at' => $now]);

                    continue;
                }

                if ($cve->epss_score === null || $score['epss'] > $cve->epss_score) {
                    $raised[] = $cve->id;
                }

                Cve::whereKey($cve->id)->update([
                    'epss_score' => $score['epss'],
                    'epss_percentile' => $score['percentile'],
                    'epss_date' => $score['date'],
                    'epss_checked_at' => $now,
                ]);
            }
        });

        return ['scored' => count($scores), 'raised' => $raised];
    }

    /**
     * @param  list<string>  $cveIds
     * @return array<string, array{epss: float, percentile: float, date: string|null}>
     */
    private function fetch(array $cveIds): array
    {
        if ($cveIds === []) {
            return [];
        }

        $data = Http::withUserAgent(config('newsstand.fetch.user_agent'))
            ->timeout(30)
            ->retry(2, 2000, throw: false)
            ->get(config('newsstand.security.epss_url'), ['cve' => implode(',', $cveIds)])
            ->throw()
            ->json('data');

        $scores = [];

        foreach (is_array($data) ? $data : [] as $row) {
            if (! is_array($row) || ! is_string($row['cve'] ?? null) || ! is_numeric($row['epss'] ?? null)) {
                continue;
            }

            $date = is_string($row['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $row['date']) === 1 ? $row['date'] : null;

            $scores[strtoupper($row['cve'])] = [
                'epss' => min(1.0, max(0.0, round((float) $row['epss'], 5))),
                'percentile' => min(1.0, max(0.0, round((float) ($row['percentile'] ?? 0), 5))),
                'date' => $date,
            ];
        }

        return $scores;
    }

    /**
     * A higher score can make recent stories match "EPSS at least" rules. Only when someone has such a rule,
     * and only for stories recent enough to still alert about.
     *
     * @param  list<int>  $cveIds
     */
    private function reevaluate(array $cveIds): void
    {
        if ($cveIds === [] || ! Rule::query()->where('enabled', true)->where('conditions', 'like', '%"epss"%')->exists()) {
            return;
        }

        $entryIds = DB::table('cve_entry')
            ->join('entries', 'entries.id', '=', 'cve_entry.entry_id')
            ->whereIn('cve_entry.cve_id', $cveIds)
            ->where('entries.published_at', '>=', now()->subDays(config('newsstand.alerts.max_story_age_days')))
            ->distinct()
            ->pluck('cve_entry.entry_id')
            ->map(fn ($id) => (int) $id);

        foreach ($entryIds->chunk(500) as $chunk) {
            EvaluateRules::dispatch(array_values($chunk->all()));
        }
    }
}
