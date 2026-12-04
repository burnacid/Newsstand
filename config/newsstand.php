<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Registration
    |--------------------------------------------------------------------------
    |
    | "open": anyone can create an account. "closed": only the first account
    | (your admin). "disabled": no sign-ups at all. Add users with
    | `php artisan newsstand:user`.
    |
    */

    'registration' => env('NEWSSTAND_REGISTRATION', 'open'),

    // Single source of truth for the release version: the VERSION file.
    'version' => trim((string) @file_get_contents(base_path('VERSION'))) ?: 'dev',

    /*
    |--------------------------------------------------------------------------
    | Feed fetching
    |--------------------------------------------------------------------------
    */

    'fetch' => [
        'user_agent' => env('NEWSSTAND_USER_AGENT', 'Newsstand/1.0 (+self-hosted RSS reader)'),
        'timeout' => (int) env('NEWSSTAND_FETCH_TIMEOUT', 20),
        'max_bytes' => (int) env('NEWSSTAND_FETCH_MAX_BYTES', 10 * 1024 * 1024),
        'max_redirects' => 5,

        // Refuse to fetch URLs that resolve to private / reserved IP ranges (SSRF protection).
        // Set to false on a homelab if you deliberately subscribe to feeds on your LAN.
        'block_private_hosts' => (bool) env('NEWSSTAND_BLOCK_PRIVATE_HOSTS', true),

        // Adaptive polling interval bounds, in minutes.
        'min_interval' => (int) env('NEWSSTAND_MIN_INTERVAL', 15),
        'max_interval' => (int) env('NEWSSTAND_MAX_INTERVAL', 360),

        // Upper bound for error backoff, in minutes.
        'max_backoff' => 24 * 60,

        // How many due feeds are dispatched per scheduler tick.
        'batch_size' => (int) env('NEWSSTAND_FETCH_BATCH', 50),

        // Only store this many items per fetch (newest first).
        'max_items_per_fetch' => 200,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Entries older than this many days are pruned nightly, unless someone
    | starred them or saved them for later.
    |
    */

    'retention_days' => (int) env('NEWSSTAND_RETENTION_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    |
    | A nightly `php artisan newsstand:backup` into storage/app/backups, keeping
    | the newest few. Copy them off the server too: they're on the same disk.
    |
    */

    'backup' => [
        'daily' => (bool) env('NEWSSTAND_BACKUP_DAILY', true),
        'keep' => max(1, (int) env('NEWSSTAND_BACKUP_KEEP', 7)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reader
    |--------------------------------------------------------------------------
    |
    | Entries older than this many days never count as unread, so subscribing
    | to a feed with a long history doesn't bury you in a backlog.
    |
    */

    'unread_max_age_days' => (int) env('NEWSSTAND_UNREAD_MAX_AGE_DAYS', 30),

    'reader_page_size' => 40,

    /*
    |--------------------------------------------------------------------------
    | Security signals
    |--------------------------------------------------------------------------
    |
    | KEV: CISA's Known Exploited Vulnerabilities catalog. The official copy
    | on GitHub is used because cisa.gov refuses automated PHP clients.
    | NVD: CVSS scores. Without an API key NVD allows ~5 requests per 30s;
    | with a free key (https://nvd.nist.gov/developers/request-an-api-key) ~50.
    | EPSS: FIRST's daily estimate of how likely a CVE is to be exploited.
    |
    */

    'security' => [
        'kev_url' => env('NEWSSTAND_KEV_URL', 'https://raw.githubusercontent.com/cisagov/kev-data/main/known_exploited_vulnerabilities.json'),
        'nvd_url' => env('NEWSSTAND_NVD_URL', 'https://services.nvd.nist.gov/rest/json/cves/2.0'),
        'nvd_api_key' => env('NVD_API_KEY'),
        'epss_url' => env('NEWSSTAND_EPSS_URL', 'https://api.first.org/data/v1/epss'),

        // Fetch the article of teaser-only stories once to find the CVEs it mentions.
        'scan_articles' => (bool) env('NEWSSTAND_SCAN_ARTICLES', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts
    |--------------------------------------------------------------------------
    |
    | Alert destinations (webhooks, ntfy, Gotify) are checked like feed URLs.
    | Allow private/LAN addresses for self-hosted ntfy or Gotify; admins can
    | also change this under Administration → Settings.
    |
    */

    'alerts' => [
        'allow_private' => (bool) env('NEWSSTAND_ALERTS_ALLOW_PRIVATE', false),
        // Only stories published this recently trigger alerts (no alerts for old news found later).
        'max_story_age_days' => 7,

        // Push notifications. Without keys here, a key pair is generated once and kept (encrypted) in the
        // settings table. Set both to pin them, e.g. when moving servers. Generate with `php artisan push:keys`.
        'push' => [
            'public_key' => env('NEWSSTAND_PUSH_PUBLIC_KEY'),
            'private_key' => env('NEWSSTAND_PUSH_PRIVATE_KEY'),
            // Push services contact this address if something is wrong with our notifications.
            'subject' => env('NEWSSTAND_PUSH_SUBJECT'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Story clustering
    |--------------------------------------------------------------------------
    */

    'clustering' => [
        'window_hours' => 48,
        'min_similarity' => 0.5,
        'min_shared_words' => 3,
    ],

];
