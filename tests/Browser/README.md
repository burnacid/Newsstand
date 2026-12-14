# Browser checks

Playwright scripts that drive the real UI against a running dev server and fail on
JavaScript errors. They catch problems the PHP tests can't, like a page whose Alpine/Livewire
initialization breaks and leaves buttons dead.

They log in as a throwaway user. Create it once (it never touches your own data):

```bash
php artisan tinker --execute='$u = App\Models\User::updateOrCreate(["email" => "playwright@example.test"], ["name" => "Playwright", "password" => bcrypt("playwright-pass")]); $u->forceFill(["email_verified_at" => now()])->save();'
```

Then, with `php artisan serve` running:

```bash
node tests/Browser/page-errors.mjs        # every page + reader modes: no JS errors
node tests/Browser/feeds-page-check.mjs   # delete/rename tag, unsubscribe (needs tags pw-delete-me, pw-rename-me and one subscription)
node tests/Browser/river-check.mjs        # river marks scrolled-past stories read
node tests/Browser/river-link-check.mjs CVE-2026-1234  # river layout: a story link on a vulnerability opens the story, Back returns (a CVE with stories)
node tests/Browser/teams-check.mjs        # create a team, folder, invite link, team watchlist, a note; deletes it all again
node tests/Browser/dashboard-sort-check.mjs  # team dashboard in the sidebar; grid: edit/view line up, drag, resize, menu sizes, narrow screens; deletes it all again
node tests/Browser/team-tags-check.mjs     # team tag from the reader, tag widget on a team dashboard, a team rule; deletes it all again
node tests/Browser/pwa-check.mjs           # manifest, service worker, Install app, update notice, share link, offline page
node tests/Browser/push-check.mjs          # push on/off for this device, a push channel (server needs OPENSSL_CONF on Windows)
node tests/Browser/tag-menu-check.mjs      # tag menu: toggle + Escape closes only the menu; Escape then closes the story
node tests/Browser/reader-teardown-check.mjs  # leave the reader mid-load many times: no JS errors; new-stories bar works
node tests/Browser/reader-rows-check.mjs     # story rows, keyboard focus, sort, mark-read menu, saved searches, river tag menu
node tests/Browser/request-headers-check.mjs  # request headers under the subscribe form and in a feed's edit dialog, a refused header (admin; saves nothing)
node tests/Browser/advisories-badge-check.mjs  # tab unread count + setting, follow/unfollow an advisory feed, Health database chart (admin)
```

They use the installed Microsoft Edge. To use Playwright's own Chromium instead:
`npx playwright install chromium` and set `PW_CHANNEL=chromium`.

`screenshots.mjs` takes the README screenshots; run it only against the sample data (see the main README,
"Sample data").
