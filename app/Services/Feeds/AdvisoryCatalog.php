<?php

namespace App\Services\Feeds;

use App\Support\ProductName;
use App\Support\UrlNormalizer;
use Illuminate\Support\Collection;

/**
 * Security advisory feeds to follow with one click (Manage feeds → Security advisories).
 *
 * Every URL was checked to answer Newsstand's own fetcher with a feed it can parse. Sites that refuse
 * automated readers are left out rather than worked around. Feeds followed from here are marked as
 * advisory feeds: Top stories doesn't count them as press coverage, and CVE pages list them apart.
 *
 * "vendors" are the names a watchlist item may use for that publisher (compared with ProductName::key),
 * so the Watchlist can suggest the feed.
 *
 * "replaces" lists hosts whose own feeds refuse Newsstand, where this feed is the official alternative (CISA's
 * advisories as CSAF on GitHub instead of cisa.gov's RSS). Manage feeds points there when such a feed fails.
 *
 * "format" is "csaf" for CSAF ROLIE feeds (JSON, read by CsafReader) and null for RSS and Atom.
 *
 * @phpstan-type AdvisoryFeed array{key: string, name: string, publisher: string, type: string, url: string, site: string, language: string|null, vendors: list<string>, replaces: list<string>, format: string|null}
 */
class AdvisoryCatalog
{
    public const TYPES = [
        'vendor' => 'Vendors',
        'open-source' => 'Open source and Linux distributions',
        'government' => 'National security agencies and CERTs',
        'research' => 'Vulnerability research',
    ];

    private const FEEDS = [
        // Vendors
        ['key' => 'microsoft', 'name' => 'Security Update Guide', 'publisher' => 'Microsoft (MSRC)', 'type' => 'vendor',
            'url' => 'https://api.msrc.microsoft.com/update-guide/rss', 'site' => 'https://msrc.microsoft.com/update-guide/',
            'vendors' => ['Microsoft', 'Windows', 'Exchange', 'Azure', 'Office', 'SharePoint']],
        ['key' => 'cisco', 'name' => 'Security Advisories', 'publisher' => 'Cisco PSIRT', 'type' => 'vendor',
            'url' => 'https://sec.cloudapps.cisco.com/security/center/psirtrss20/CiscoSecurityAdvisory.xml', 'site' => 'https://sec.cloudapps.cisco.com/security/center/publicationListing.x',
            'vendors' => ['Cisco']],
        ['key' => 'fortinet', 'name' => 'PSIRT Advisories', 'publisher' => 'Fortinet (FortiGuard)', 'type' => 'vendor',
            'url' => 'https://filestore.fortinet.com/fortiguard/rss/ir.xml', 'site' => 'https://www.fortiguard.com/psirt',
            'vendors' => ['Fortinet', 'FortiOS', 'FortiGate', 'FortiProxy', 'FortiManager', 'FortiWeb']],
        ['key' => 'paloalto', 'name' => 'Security Advisories', 'publisher' => 'Palo Alto Networks', 'type' => 'vendor',
            'url' => 'https://security.paloaltonetworks.com/rss.xml', 'site' => 'https://security.paloaltonetworks.com/',
            'vendors' => ['Palo Alto Networks', 'Palo Alto', 'PAN-OS', 'GlobalProtect']],
        ['key' => 'ivanti', 'name' => 'Security Advisories', 'publisher' => 'Ivanti', 'type' => 'vendor',
            'url' => 'https://www.ivanti.com/blog/topics/security-advisory/rss', 'site' => 'https://www.ivanti.com/blog/topics/security-advisory',
            'vendors' => ['Ivanti', 'Pulse Secure', 'Connect Secure']],
        ['key' => 'chrome', 'name' => 'Chrome Releases', 'publisher' => 'Google', 'type' => 'vendor',
            'url' => 'https://chromereleases.googleblog.com/feeds/posts/default', 'site' => 'https://chromereleases.googleblog.com/',
            'vendors' => ['Google', 'Chrome', 'Chromium']],
        ['key' => 'gitlab', 'name' => 'Security Releases', 'publisher' => 'GitLab', 'type' => 'vendor',
            'url' => 'https://about.gitlab.com/security-releases.xml', 'site' => 'https://about.gitlab.com/releases/categories/releases/',
            'vendors' => ['GitLab']],
        ['key' => 'grafana', 'name' => 'Security Advisories', 'publisher' => 'Grafana Labs', 'type' => 'vendor',
            'url' => 'https://grafana.com/security/security-advisories/index.xml', 'site' => 'https://grafana.com/security/security-advisories/',
            'vendors' => ['Grafana', 'Grafana Labs', 'Loki', 'Mimir']],
        ['key' => 'siemens', 'name' => 'Security Advisories (CSAF)', 'publisher' => 'Siemens ProductCERT', 'type' => 'vendor', 'format' => 'csaf',
            'url' => 'https://cert-portal.siemens.com/productcert/csaf/ssa-feed-tlp-white.json', 'site' => 'https://cert-portal.siemens.com/productcert/',
            'vendors' => ['Siemens', 'SIMATIC', 'SCALANCE', 'SINEC', 'Mendix']],
        ['key' => 'elastic', 'name' => 'Security Announcements', 'publisher' => 'Elastic', 'type' => 'vendor',
            'url' => 'https://discuss.elastic.co/c/announcements/security-announcements/31.rss', 'site' => 'https://discuss.elastic.co/c/announcements/security-announcements/31',
            'vendors' => ['Elastic', 'Elasticsearch', 'Kibana', 'Logstash']],

        // Open source and Linux distributions
        ['key' => 'ubuntu', 'name' => 'Ubuntu Security Notices', 'publisher' => 'Canonical', 'type' => 'open-source',
            'url' => 'https://ubuntu.com/security/notices/rss.xml', 'site' => 'https://ubuntu.com/security/notices',
            'vendors' => ['Ubuntu', 'Canonical']],
        ['key' => 'debian', 'name' => 'Security Advisories', 'publisher' => 'Debian', 'type' => 'open-source',
            'url' => 'https://www.debian.org/security/dsa', 'site' => 'https://www.debian.org/security/',
            'vendors' => ['Debian']],
        ['key' => 'redhat', 'name' => 'Security Advisories', 'publisher' => 'Red Hat', 'type' => 'open-source',
            'url' => 'https://access.redhat.com/security/data/meta/v1/rhsa.rss', 'site' => 'https://access.redhat.com/security/security-updates/',
            'vendors' => ['Red Hat', 'RHEL', 'Red Hat Enterprise Linux']],
        ['key' => 'jenkins', 'name' => 'Security Advisories', 'publisher' => 'Jenkins', 'type' => 'open-source',
            'url' => 'https://www.jenkins.io/security/advisories/rss.xml', 'site' => 'https://www.jenkins.io/security/advisories/',
            'vendors' => ['Jenkins']],
        ['key' => 'nodejs', 'name' => 'Vulnerability Reports', 'publisher' => 'Node.js', 'type' => 'open-source',
            'url' => 'https://nodejs.org/en/feed/vulnerability.xml', 'site' => 'https://nodejs.org/en/blog/vulnerability',
            'vendors' => ['Node.js', 'NodeJS', 'Node']],
        ['key' => 'wordpress', 'name' => 'Security Releases', 'publisher' => 'WordPress', 'type' => 'open-source',
            'url' => 'https://wordpress.org/news/category/security/feed/', 'site' => 'https://wordpress.org/news/category/security/',
            'vendors' => ['WordPress']],
        ['key' => 'drupal', 'name' => 'Security Advisories', 'publisher' => 'Drupal', 'type' => 'open-source',
            'url' => 'https://www.drupal.org/security/rss.xml', 'site' => 'https://www.drupal.org/security',
            'vendors' => ['Drupal']],
        ['key' => 'oss-security', 'name' => 'oss-security mailing list', 'publisher' => 'Openwall', 'type' => 'open-source',
            'url' => 'https://seclists.org/rss/oss-sec.rss', 'site' => 'https://seclists.org/oss-sec/'],

        // National security agencies and CERTs
        ['key' => 'cisa-ics', 'name' => 'ICS Advisories (CSAF)', 'publisher' => 'CISA (United States)', 'type' => 'government', 'format' => 'csaf',
            'url' => 'https://raw.githubusercontent.com/cisagov/CSAF/develop/csaf_files/OT/white/cisa-csaf-ot-feed-tlp-white.json',
            'site' => 'https://www.cisa.gov/news-events/cybersecurity-advisories', 'replaces' => ['cisa.gov', 'www.cisa.gov']],
        ['key' => 'cisa-it', 'name' => 'Vulnerability Advisories (CSAF)', 'publisher' => 'CISA (United States)', 'type' => 'government', 'format' => 'csaf',
            'url' => 'https://raw.githubusercontent.com/cisagov/CSAF/develop/csaf_files/IT/white/cisa-csaf-it-feed-tlp-white.json',
            'site' => 'https://www.cisa.gov/news-events/cybersecurity-advisories', 'replaces' => ['cisa.gov', 'www.cisa.gov']],
        ['key' => 'ncsc-nl', 'name' => 'Security Advisories', 'publisher' => 'NCSC (Netherlands)', 'type' => 'government',
            'url' => 'https://advisories.ncsc.nl/rss/advisories', 'site' => 'https://advisories.ncsc.nl/', 'language' => 'nl'],
        ['key' => 'cert-eu', 'name' => 'Security Advisories', 'publisher' => 'CERT-EU', 'type' => 'government',
            'url' => 'https://cert.europa.eu/publications/security-advisories-rss', 'site' => 'https://cert.europa.eu/publications/security-advisories'],
        ['key' => 'ncsc-uk', 'name' => 'Reports and Advisories', 'publisher' => 'NCSC (United Kingdom)', 'type' => 'government',
            'url' => 'https://www.ncsc.gov.uk/api/1/services/v1/report-rss-feed.xml', 'site' => 'https://www.ncsc.gov.uk/'],
        ['key' => 'cccs', 'name' => 'Alerts and Advisories', 'publisher' => 'Canadian Centre for Cyber Security', 'type' => 'government',
            'url' => 'https://cyber.gc.ca/api/cccs/rss/v1/get?feed=alerts_advisories&lang=en', 'site' => 'https://www.cyber.gc.ca/en/alerts-advisories'],
        ['key' => 'cert-bund', 'name' => 'Sicherheitshinweise (WID)', 'publisher' => 'CERT-Bund (BSI, Germany)', 'type' => 'government',
            'url' => 'https://wid.cert-bund.de/content/public/securityAdvisory/rss', 'site' => 'https://wid.cert-bund.de/portal/wid/kurzinformationen', 'language' => 'de'],
        ['key' => 'cert-at', 'name' => 'Warnungen', 'publisher' => 'CERT.at (Austria)', 'type' => 'government',
            'url' => 'https://www.cert.at/cert-at.de.warnings.rss_2.0.xml', 'site' => 'https://www.cert.at/de/warnungen/', 'language' => 'de'],
        ['key' => 'jpcert', 'name' => 'Alerts and Advisories', 'publisher' => 'JPCERT/CC (Japan)', 'type' => 'government',
            'url' => 'https://www.jpcert.or.jp/english/rss/jpcert-en.rdf', 'site' => 'https://www.jpcert.or.jp/english/'],
        ['key' => 'cert-cc', 'name' => 'Vulnerability Notes', 'publisher' => 'CERT/CC (Carnegie Mellon)', 'type' => 'government',
            'url' => 'https://www.kb.cert.org/vuls/atomfeed/', 'site' => 'https://www.kb.cert.org/vuls/'],

        // Vulnerability research
        ['key' => 'zdi', 'name' => 'Published Advisories', 'publisher' => 'Zero Day Initiative', 'type' => 'research',
            'url' => 'https://www.zerodayinitiative.com/rss/published/', 'site' => 'https://www.zerodayinitiative.com/advisories/published/'],
        ['key' => 'tenable', 'name' => 'Research Advisories', 'publisher' => 'Tenable', 'type' => 'research',
            'url' => 'https://www.tenable.com/security/research/feed', 'site' => 'https://www.tenable.com/security/research'],
        ['key' => 'github-security-lab', 'name' => 'Security Lab', 'publisher' => 'GitHub', 'type' => 'research',
            'url' => 'https://github.blog/tag/github-security-lab/feed/', 'site' => 'https://github.blog/tag/github-security-lab/'],
        ['key' => 'sans-isc', 'name' => 'Internet Storm Center diary', 'publisher' => 'SANS', 'type' => 'research',
            'url' => 'https://isc.sans.edu/rssfeed_full.xml', 'site' => 'https://isc.sans.edu/'],
    ];

    /** @return Collection<int, AdvisoryFeed> */
    public static function all(): Collection
    {
        return collect(self::FEEDS)->map(self::complete(...))->values();
    }

    /**
     * Every field present, so callers needn't check for the optional ones.
     *
     * @param  array{key: string, name: string, publisher: string, type: string, url: string, site: string, language?: string, vendors?: list<string>, replaces?: list<string>, format?: string}  $feed
     * @return AdvisoryFeed
     */
    private static function complete(array $feed): array
    {
        return [
            'key' => $feed['key'],
            'name' => $feed['name'],
            'publisher' => $feed['publisher'],
            'type' => $feed['type'],
            'url' => $feed['url'],
            'site' => $feed['site'],
            'language' => $feed['language'] ?? null, // set when the feed isn't in English
            'vendors' => $feed['vendors'] ?? [],
            'replaces' => $feed['replaces'] ?? [],
            'format' => $feed['format'] ?? null,
        ];
    }

    /**
     * Official alternatives for a feed on a host that refuses Newsstand.
     *
     * @return Collection<int, AdvisoryFeed>
     */
    public static function alternativesFor(string $url): Collection
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === '' ? collect() : self::all()->filter(fn (array $feed) => in_array($host, $feed['replaces'], true))->values();
    }

    /** @return AdvisoryFeed|null */
    public static function find(string $key): ?array
    {
        return self::all()->firstWhere('key', $key);
    }

    /** Is this feed URL in the list? Compared the way feeds are stored (UrlNormalizer). */
    public static function has(string $url): bool
    {
        $hash = UrlNormalizer::hash($url);

        return self::all()->contains(fn (array $feed) => UrlNormalizer::hash($feed['url']) === $hash);
    }

    /**
     * Catalog feeds whose publisher the given vendor or product names refer to.
     *
     * @param  iterable<string|null>  $names  watchlist vendors, products and aliases
     * @return Collection<int, AdvisoryFeed>
     */
    public static function forNames(iterable $names): Collection
    {
        $keys = collect($names)->map(fn ($name) => ProductName::key($name))->filter()->unique();

        return self::all()->filter(fn (array $feed) => collect($feed['vendors'])
            ->contains(fn (string $vendor) => $keys->contains(ProductName::key($vendor))))->values();
    }
}
