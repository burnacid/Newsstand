<?php

use App\Exceptions\InvalidFeedException;
use App\Models\Feed;
use App\Models\User;
use App\Services\Feeds\AdvisoryCatalog;
use App\Services\Feeds\CsafReader;
use App\Services\Feeds\FeedParser;
use App\Services\Feeds\FeedRefresher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const ROLIE_URL = 'https://raw.githubusercontent.com/cisagov/CSAF/develop/csaf_files/OT/white/cisa-csaf-ot-feed-tlp-white.json';
const CSAF_BASE = 'https://raw.githubusercontent.com/cisagov/CSAF/develop/csaf_files/OT/white/2026/';

/** A ROLIE feed with these [id, title, days ago] entries (in no particular order). */
function rolieFeed(array $entries): array
{
    return ['feed' => [
        'id' => 'cisa-csaf-ot-feed-tlp-white',
        'title' => 'CISA CSAF OT feed (TLP:WHITE)',
        'category' => [['scheme' => 'urn:ietf:params:rolie:category:information-type', 'term' => 'csaf']],
        'entry' => array_map(fn (array $e) => [
            'id' => $e[0],
            'title' => $e[1],
            'link' => [['rel' => 'self', 'href' => CSAF_BASE.strtolower($e[0]).'.json'], ['rel' => 'signature', 'href' => CSAF_BASE.strtolower($e[0]).'.json.asc']],
            'published' => now()->subDays($e[2])->toIso8601String(),
            'updated' => now()->subDays($e[2])->toIso8601String(),
            'content' => ['src' => CSAF_BASE.strtolower($e[0]).'.json', 'type' => 'application/json'],
            'format' => ['schema' => 'https://docs.oasis-open.org/csaf/csaf/v2.0/csaf_json_schema.json', 'version' => '2.0'],
        ], $entries),
    ]];
}

/** A CSAF advisory document. */
function csafDocument(string $id, string $title, array $cves = ['CVE-2026-80466']): array
{
    return [
        'document' => [
            'category' => 'csaf_security_advisory',
            'csaf_version' => '2.0',
            'title' => $title,
            'publisher' => ['category' => 'coordinator', 'name' => 'CISA', 'namespace' => 'https://www.cisa.gov/'],
            'tracking' => ['id' => $id, 'initial_release_date' => now()->subDay()->toIso8601String(), 'current_release_date' => now()->toIso8601String()],
            'notes' => [
                ['category' => 'other', 'title' => 'Company headquarters location', 'text' => 'Germany'],
                ['category' => 'summary', 'title' => 'Advisory Summary', 'text' => 'Successful exploitation could allow a remote attacker to inject shell commands.'],
            ],
            'references' => [
                ['category' => 'self', 'url' => CSAF_BASE.strtolower($id).'.json'],
                ['category' => 'self', 'url' => 'https://www.cisa.gov/news-events/ics-advisories/'.strtolower($id)],
                ['category' => 'external', 'url' => 'https://www.cisa.gov/resources-tools/resources/ics-recommended-practices'],
            ],
        ],
        'product_tree' => ['branches' => [['category' => 'vendor', 'name' => 'WAGO', 'branches' => [
            ['category' => 'product_name', 'name' => 'OS Linux', 'branches' => [['category' => 'product_version', 'name' => '1.0']]],
        ]]]],
        'vulnerabilities' => array_map(fn (string $cve) => [
            'cve' => $cve, 'title' => 'OS Command Injection', 'scores' => [['cvss_v3' => ['baseScore' => 8.8]]],
        ], $cves),
    ];
}

beforeEach(function () {
    $this->feed = Feed::factory()->create(['url' => ROLIE_URL, 'title' => null]);
    User::factory()->create()->subscriptions()->create(['feed_id' => $this->feed->id]);
});

it('reads CSAF ROLIE feeds, newest first', function () {
    $parsed = app(FeedParser::class)->parse(json_encode(rolieFeed([
        ['ICSA-26-300-01', 'Older advisory', 5],
        ['ICSA-26-335-01', 'WAGO OS Linux', 1],
    ])));

    expect($parsed->csaf)->toBeTrue()
        ->and($parsed->title)->toBe('CISA CSAF OT feed (TLP:WHITE)')
        ->and(array_map(fn ($i) => $i->title, $parsed->items))->toBe(['ICSA-26-335-01: WAGO OS Linux', 'ICSA-26-300-01: Older advisory'])
        ->and($parsed->items[0]->url)->toBe(CSAF_BASE.'icsa-26-335-01.json');

    // Other JSON isn't a feed.
    expect(fn () => app(FeedParser::class)->parse('{"feed": {"title": "x"}}'))->toThrow(InvalidFeedException::class);
});

it('turns new advisories into stories from their CSAF documents', function () {
    Http::fake([
        ROLIE_URL => Http::response(rolieFeed([['ICSA-26-335-01', 'WAGO OS Linux', 1], ['ICSA-25-001-01', 'Old news', 200]])),
        CSAF_BASE.'icsa-26-335-01.json' => Http::response(csafDocument('ICSA-26-335-01', 'WAGO OS Linux', ['CVE-2026-80466', 'CVE-2026-88850'])),
        // The test queue runs the NVD lookups for the new CVEs right away.
        'services.nvd.nist.gov/*' => Http::response(['vulnerabilities' => []]),
    ]);

    expect(app(FeedRefresher::class)->refresh($this->feed))->toBe(1);

    $entry = $this->feed->entries()->sole();
    expect($entry->title)->toBe('ICSA-26-335-01: WAGO OS Linux')
        ->and($entry->url)->toBe('https://www.cisa.gov/news-events/ics-advisories/icsa-26-335-01')
        ->and($entry->author)->toBe('CISA')
        ->and($entry->summary)->toBe('Successful exploitation could allow a remote attacker to inject shell commands.')
        ->and($entry->content)->toContain('CVE-2026-88850')->toContain('CVSS 8.8')->toContain('WAGO OS Linux')->toContain('CSAF document')
        // The signals pipeline found the CVEs in the advisory.
        ->and($entry->cves()->pluck('cves.cve_id')->sort()->values()->all())->toBe(['CVE-2026-80466', 'CVE-2026-88850'])
        ->and($this->feed->fresh()->title)->toBe('CISA CSAF OT feed (TLP:WHITE)');

    // The old advisory was never read.
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'icsa-25-001-01'));

    // Next fetch: a stored advisory isn't read again.
    $documents = fn () => collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/2026/'))->count();
    $before = $documents();
    app(FeedRefresher::class)->refresh($this->feed->fresh());
    expect($documents())->toBe($before);
});

it('reads a limited number of advisories per fetch and the rest next time', function () {
    $entries = array_map(fn ($n) => [sprintf('ICSA-26-%03d-01', $n), "Advisory {$n}", 2], range(1, CsafReader::PER_FETCH + 5));

    Http::fake(function (Request $request) use ($entries) {
        if ($request->url() === ROLIE_URL) {
            return Http::response(rolieFeed($entries), 200, ['ETag' => '"v1"']);
        }

        if (str_contains($request->url(), 'nvd.nist.gov')) {
            return Http::response(['vulnerabilities' => []]);
        }

        preg_match('/(icsa-26-\d+-01)\.json$/', $request->url(), $m);

        return Http::response(csafDocument(strtoupper($m[1]), 'Product'));
    });

    expect(app(FeedRefresher::class)->refresh($this->feed))->toBe(CsafReader::PER_FETCH)
        // Not keeping the ETag, so the next fetch isn't answered with "304 Not Modified".
        ->and($this->feed->fresh()->etag)->toBeNull()
        ->and(app(FeedRefresher::class)->refresh($this->feed->fresh()))->toBe(5)
        ->and($this->feed->fresh()->etag)->toBe('"v1"');
});

it('tries an advisory again when its document fails to load', function () {
    Http::fakeSequence(CSAF_BASE.'*')->pushStatus(500)->push(csafDocument('ICSA-26-335-01', 'WAGO OS Linux'));
    Http::fake([
        ROLIE_URL => Http::response(rolieFeed([['ICSA-26-335-01', 'WAGO OS Linux', 1]])),
        'services.nvd.nist.gov/*' => Http::response(['vulnerabilities' => []]),
    ]);

    expect(app(FeedRefresher::class)->refresh($this->feed))->toBe(0)
        ->and($this->feed->fresh()->error_count)->toBe(0)
        ->and(app(FeedRefresher::class)->refresh($this->feed->fresh()))->toBe(1);
});

it('lists CISA’s and Siemens’ CSAF feeds as advisories, and as the alternative to cisa.gov', function () {
    expect(AdvisoryCatalog::find('cisa-ics'))->toMatchArray(['format' => 'csaf', 'url' => ROLIE_URL])
        ->and(AdvisoryCatalog::find('siemens')['format'])->toBe('csaf')
        ->and(AdvisoryCatalog::alternativesFor('https://www.cisa.gov/cybersecurity-advisories/all.xml')->pluck('key')->all())->toBe(['cisa-ics', 'cisa-it'])
        ->and(AdvisoryCatalog::alternativesFor('https://example.com/feed'))->toBeEmpty()
        ->and(AdvisoryCatalog::has(ROLIE_URL))->toBeTrue();
});
