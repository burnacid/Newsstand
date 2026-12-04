# Roadmap

What's planned for Newsstand after v1.13.0, in the order it's likely to ship. Plans change: this is a direction,
not a promise. What actually shipped is in [CHANGELOG.md](CHANGELOG.md).

## v1.14: Reading on your phone

- **Sync API for mobile RSS apps**: the Google Reader API (used by Reeder, NetNewsWire, FeedMe, Read You and
  others), so read, starred and saved state stays in step between the app and Newsstand.
  - Per-user **app passwords** under Settings → Security, separate from the login password and passkeys, each
    revocable.
  - Folders map to labels; starred and read later map to the API's starred and saved states.
  - Advisory feeds and team feeds show up like any other feed.

## v1.15: Sharper security signals

- **EPSS scores** from FIRST (the daily chance a CVE gets exploited) next to CVSS and CISA KEV: on CVE pages, the
  Vulnerabilities page and badges, in the Top stories ranking, and as a rule condition ("EPSS above 10%").
- **CVE timeline** on the CVE page: first mentioned in your feeds, vendor advisory, NVD score, added to CISA KEV,
  KEV due date.
- **Watchlist matching by CPE**: match watched products against NVD's affected-product data by CPE as well as by
  name, so renamed products and look-alike names cause fewer misses and false hits.

## Later

Ideas that are wanted but not scheduled yet.

- **Feeds out**: Atom feeds of a tag, a saved search or a public dashboard, so a curated "Critical CVEs" view can be
  followed from anywhere.
- **Webhooks from rules**: "when a story matches, POST it to this URL", for SIEMs and ticket systems, with the same
  address checks as alert channels.
- **Feed reading statistics**: how many stories of each feed you open versus skip, with a hint to unsubscribe from
  feeds you never read.
- **Undo** for "mark all as read" and for muting a story.
- **Tidier code**: split the largest pages (dashboards, team page, reader) and `RuleEvaluator` into smaller parts,
  each time a feature touches them rather than as a project of its own.

## Not planned

- **AI features** (summaries, chat, generated tags). Newsstand shows what your sources wrote.
- **Getting around sites' bot protection.** Sites that refuse automated readers (for example cisa.gov's own pages,
  Oracle's security alerts, cyber.gov.au) aren't scraped or worked around. Where an official copy exists elsewhere,
  as with CISA KEV on GitHub, Newsstand uses that instead.
