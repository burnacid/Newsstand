<?php

namespace App\Services\Feeds;

use App\Models\Feed;
use App\Services\Feeds\Data\ParsedItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns the entries of a CSAF ROLIE feed into readable stories. A ROLIE entry only names an advisory and links to its
 * CSAF document, so each new advisory's document is read once: its summary, vulnerabilities (CVEs), affected
 * products and the publisher's own web page for it.
 *
 * Only advisories not stored yet and recent enough to count as unread are read, at most PER_FETCH per fetch (the
 * newest first); the rest follow on the next fetches.
 */
class CsafReader
{
    public const PER_FETCH = 40;

    public function __construct(private FeedHttp $http) {}

    /**
     * @param  list<ParsedItem>  $items  from FeedParser, newest first
     * @return list<ParsedItem> new advisories, read from their documents
     */
    public function expand(Feed $feed, array $items): array
    {
        $cutoff = now()->subDays((int) config('newsstand.unread_max_age_days'));

        $known = $feed->entries()
            ->whereIn('guid_hash', array_map(fn (ParsedItem $item) => sha1($item->guid), $items))
            ->pluck('guid_hash')
            ->flip();

        $expanded = [];

        foreach ($items as $item) {
            // Stored advisories keep what was read from their document.
            if ($known->has(sha1($item->guid)) || $item->publishedAt->lessThan($cutoff)) {
                continue;
            }

            if (count($expanded) >= self::PER_FETCH) {
                break;
            }

            try {
                $expanded[] = $item->url ? ($this->read($feed, $item) ?? $item) : $item;
            } catch (Throwable $e) {
                // Try this one again on the next fetch.
                report($e);
            }
        }

        return $expanded;
    }

    /** The story for one advisory, or null when the document isn't CSAF. */
    public function read(Feed $feed, ParsedItem $item): ?ParsedItem
    {
        $url = (string) $item->url;
        $data = $this->http->get($url, $feed->requestHeadersFor($url))->throw()->json();
        $document = is_array($data) ? ($data['document'] ?? null) : null;

        if (! is_array($document) || ! is_array($document['tracking'] ?? null)) {
            return null;
        }

        $id = $this->string($document['tracking']['id'] ?? null) ?? $item->guid;
        $title = $this->string($document['title'] ?? null);
        $notes = collect(is_array($document['notes'] ?? null) ? $document['notes'] : [])->filter(fn ($note) => is_array($note));
        $summary = $this->string($notes->firstWhere('category', 'summary')['text'] ?? null)
            ?? $this->string($notes->firstWhere('category', 'description')['text'] ?? null);

        $released = $this->string($document['tracking']['initial_release_date'] ?? null);
        $published = $released && strtotime($released) !== false ? CarbonImmutable::parse($released) : $item->publishedAt;

        $vulnerabilities = collect(is_array($data['vulnerabilities'] ?? null) ? $data['vulnerabilities'] : [])->filter(fn ($v) => is_array($v));
        $products = $this->products(is_array($data['product_tree'] ?? null) ? $data['product_tree'] : []);

        return new ParsedItem(
            guid: $item->guid,
            url: $this->webPage($document) ?? $url,
            title: $title ? (str_contains($title, $id) ? $title : "{$id}: {$title}") : $item->title,
            author: $this->string($document['publisher']['name'] ?? null),
            summary: $summary ? Str::limit((string) preg_replace('/\s+/u', ' ', $summary), 400) : $item->summary,
            content: $this->content($summary, $vulnerabilities, $products, $url),
            imageUrl: null,
            publishedAt: $published->isFuture() ? CarbonImmutable::now() : $published,
        );
    }

    /**
     * The publisher's web page for the advisory: a "self" reference that isn't the JSON document.
     *
     * @param  array<string, mixed>  $document
     */
    private function webPage(array $document): ?string
    {
        foreach (is_array($document['references'] ?? null) ? $document['references'] : [] as $reference) {
            $url = is_array($reference) ? $this->string($reference['url'] ?? null) : null;

            if ($url && ($reference['category'] ?? null) === 'self' && preg_match('#^https?://#i', $url) === 1 && ! preg_match('#\.json$#i', $url)) {
                return $url;
            }
        }

        return null;
    }

    /**
     * "Vendor Product" names from the product tree (vendor → product_name branches), at most 20.
     *
     * @param  array<string, mixed>  $tree
     * @return list<string>
     */
    private function products(array $tree): array
    {
        $names = [];

        $walk = function (array $branches, ?string $vendor) use (&$walk, &$names): void {
            foreach ($branches as $branch) {
                if (! is_array($branch) || count($names) >= 20) {
                    continue;
                }

                $name = $this->string($branch['name'] ?? null);
                $category = $branch['category'] ?? null;

                if ($category === 'product_name' && $name) {
                    $names[] = $vendor && ! Str::startsWith($name, $vendor) ? "{$vendor} {$name}" : $name;

                    continue;
                }

                $walk(is_array($branch['branches'] ?? null) ? $branch['branches'] : [], $category === 'vendor' ? $name : $vendor);
            }
        };

        $walk(is_array($tree['branches'] ?? null) ? $tree['branches'] : [], null);

        return array_values(array_unique($names));
    }

    /**
     * @param  Collection<int|string, mixed>  $vulnerabilities
     * @param  list<string>  $products
     */
    private function content(?string $summary, Collection $vulnerabilities, array $products, string $documentUrl): string
    {
        $html = $summary ? '<p>'.e($summary).'</p>' : '';

        $rows = $vulnerabilities->take(50)->map(function (array $v) {
            $cve = $this->string($v['cve'] ?? null);
            $title = $this->string($v['title'] ?? null);
            $score = collect(is_array($v['scores'] ?? null) ? $v['scores'] : [])
                ->map(fn ($s) => is_array($s) ? ($s['cvss_v3']['baseScore'] ?? $s['cvss_v4']['baseScore'] ?? null) : null)
                ->filter(fn ($s) => is_numeric($s))
                ->max();

            if (! $cve && ! $title) {
                return null;
            }

            return '<li>'.($cve ? '<strong>'.e($cve).'</strong>' : '').($cve && $title ? ': ' : '').e((string) $title)
                .($score !== null ? ' (CVSS '.e(number_format((float) $score, 1)).')' : '').'</li>';
        })->filter();

        if ($rows->isNotEmpty()) {
            $html .= '<h3>Vulnerabilities</h3><ul>'.$rows->implode('').'</ul>';
        }

        if ($products !== []) {
            $html .= '<h3>Affected products</h3><ul>'.collect($products)->map(fn ($p) => '<li>'.e($p).'</li>')->implode('').'</ul>';
        }

        return $html.'<p><a href="'.e($documentUrl).'">CSAF document</a></p>';
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
