# Roadmap

What's planned for Newsstand after v1.15.0, in the order it's likely to ship. Plans change: this is a direction,
not a promise. What actually shipped is in [CHANGELOG.md](CHANGELOG.md).

## v1.16: Reading on your phone

- **Sync API for mobile RSS apps**: the Google Reader API (used by Reeder, NetNewsWire, FeedMe, Read You and
  others), so read, starred and saved state stays in step between the app and Newsstand.
  - Per-user **app passwords** under Settings → Security, separate from the login password and passkeys, each
    revocable.
  - Folders map to labels; starred and read later map to the API's starred and saved states.
  - Advisory feeds and team feeds show up like any other feed.

## Later

Ideas that are wanted but not scheduled yet.

- **Feeds out**: Atom feeds of a tag, a saved search or a public dashboard, so a curated "Critical CVEs" view can be
  followed from anywhere.
- **Webhooks from rules**: "when a story matches, POST it to this URL", for SIEMs and ticket systems, with the same
  address checks as alert channels.
- **Feed reading statistics**: how many stories of each feed you open versus skip, with a hint to unsubscribe from
  feeds you never read.
- **Undo** for "mark all as read" and for muting a story.

## Not planned

- **AI features** (summaries, chat, generated tags). Newsstand shows what your sources wrote.
- **Getting around sites' bot protection.** Sites that refuse automated readers (for example cisa.gov's own pages,
  Oracle's security alerts, cyber.gov.au) aren't scraped, and challenges aren't solved or browsers imitated. Where an
  official copy exists elsewhere, Newsstand uses that instead (CISA KEV and CISA's CSAF advisories on GitHub), and
  admins can set a feed's request headers for sites that ask for a particular User-Agent or a key.
