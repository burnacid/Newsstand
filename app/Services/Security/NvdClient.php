<?php

namespace App\Services\Security;

use App\Exceptions\NvdRateLimited;
use App\Models\Cve;
use App\Models\CveProduct;
use App\Support\ProductName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/** Looks up CVSS score, severity and description in the NVD API (v2). */
class NvdClient
{
    /** Preferred CVSS versions, newest first. */
    private const METRICS = ['cvssMetricV40', 'cvssMetricV31', 'cvssMetricV30', 'cvssMetricV2'];

    /** Cache key set while NVD rejects the configured API key; holds NVD's reason. */
    public const KEY_REJECTED = 'nvd.api_key_rejected';

    /** How long to go without a rejected key before trying it again (e.g. after it was fixed or activated). */
    private const REJECTED_FOR_HOURS = 6;

    /** The API key to send: the configured one, unless NVD rejected it recently. */
    public static function apiKey(): ?string
    {
        $key = config('newsstand.security.nvd_api_key');

        return is_string($key) && $key !== '' && ! Cache::has(self::KEY_REJECTED) ? $key : null;
    }

    /** NVD's reason for rejecting the configured API key, while lookups run without it. */
    public static function keyRejected(): ?string
    {
        $reason = Cache::get(self::KEY_REJECTED);

        return is_string($reason) ? $reason : null;
    }

    /** @return bool whether NVD knows the CVE */
    public function enrich(Cve $cve): bool
    {
        $key = self::apiKey();

        $response = Http::withUserAgent(config('newsstand.fetch.user_agent'))
            ->timeout(30)
            ->withHeaders(array_filter(['apiKey' => $key]))
            ->get(config('newsstand.security.nvd_url'), ['cveId' => $cve->cve_id]);

        if ($response->status() === 403 || $response->status() === 429) {
            throw new NvdRateLimited("NVD rate limit reached (HTTP {$response->status()}).");
        }

        // NVD answers 404 for bad input and explains why in a "message" header.
        $message = $response->status() === 404 ? $response->header('message') : '';

        if (stripos($message, 'apiKey') !== false) {
            if ($key === null) {
                throw new RuntimeException("NVD rejected the request ({$message}).");
            }

            // A bad key would fail every lookup. Look up without it (at the keyless rate) and say so once,
            // not once per CVE; the key is tried again after a while, so fixing or activating it is picked up.
            if (Cache::add(self::KEY_REJECTED, $message, now()->addHours(self::REJECTED_FOR_HOURS))) {
                Log::warning("NVD rejected the API key ({$message}); looking up CVEs without it for the next "
                    .self::REJECTED_FOR_HOURS.' hours. Check NVD_API_KEY: a new key only works once it is activated from NVD\'s email.');
            }

            // The keyless limit is stricter: go back through the rate limiter rather than retrying right away.
            throw new NvdRateLimited("NVD rejected the API key ({$message}); retrying without it.");
        }

        $invalidId = stripos($message, 'cveId') !== false;

        if (! $invalidId) {
            $response->throw();
        }

        $data = $invalidId ? null : $response->json('vulnerabilities.0.cve');
        $cve->nvd_checked_at = now();

        if (! is_array($data)) {
            $cve->save();

            return false;
        }

        [$score, $vector] = $this->score(is_array($data['metrics'] ?? null) ? $data['metrics'] : []);

        $descriptions = is_array($data['descriptions'] ?? null) ? $data['descriptions'] : [];
        $description = collect($descriptions)->firstWhere('lang', 'en')['value'] ?? null;

        $cve->fill([
            'cvss_score' => $score,
            'severity' => Cve::severityFor($score),
            'cvss_vector' => $vector ? Str::limit($vector, 250, '') : null,
            'description' => $description ?? $cve->description,
            'published_at' => $data['published'] ?? null,
        ]);

        // First time NVD has a score for it: a step on the CVE's timeline.
        if ($score !== null && $cve->scored_at === null) {
            $cve->scored_at = now();
        }

        $cve->save();

        CveProduct::record($cve->id, $this->products(is_array($data['configurations'] ?? null) ? $data['configurations'] : []), 'nvd');

        return true;
    }

    /**
     * Affected vendor/product pairs from the CPE entries in NVD's configurations.
     *
     * @param  array<int|string, mixed>  $configurations
     * @return list<array{0: string, 1: string}>
     */
    private function products(array $configurations): array
    {
        $pairs = [];

        array_walk_recursive($configurations, function ($value, $key) use (&$pairs) {
            if ($key === 'criteria' && is_string($value) && ($pair = ProductName::fromCpe($value))) {
                $pairs[ProductName::key($pair[0]).':'.ProductName::key($pair[1])] = $pair;
            }
        });

        // A handful of CVEs list hundreds of products; keep it bounded.
        return array_slice(array_values($pairs), 0, 100);
    }

    /**
     * Highest-version CVSS metric; prefer NVD's own ("Primary") score.
     *
     * @param  array<string, mixed>  $metrics
     * @return array{0: float|null, 1: string|null}
     */
    private function score(array $metrics): array
    {
        foreach (self::METRICS as $key) {
            $entries = collect(is_array($metrics[$key] ?? null) ? $metrics[$key] : [])->filter(fn ($m) => isset($m['cvssData']['baseScore']));

            if ($entries->isEmpty()) {
                continue;
            }

            $metric = $entries->firstWhere('type', 'Primary') ?? $entries->first();

            return [(float) $metric['cvssData']['baseScore'], $metric['cvssData']['vectorString'] ?? null];
        }

        return [null, null];
    }
}
