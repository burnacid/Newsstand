<?php

use App\Actions\Feeds\SubscribeToFeed;
use App\Jobs\FetchFeed;
use App\Models\Cve;
use App\Models\Feed;
use App\Models\Team;
use App\Models\User;
use App\Services\Clustering\StoryClusterer;
use App\Services\Feeds\AdvisoryCatalog;
use App\Services\Reader\TopStories;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
});

it('keeps a well-formed list of advisory feeds', function () {
    $feeds = AdvisoryCatalog::all();

    expect($feeds)->not->toBeEmpty()
        ->and($feeds->pluck('key')->duplicates())->toBeEmpty()
        ->and($feeds->pluck('url')->duplicates())->toBeEmpty();

    foreach ($feeds as $feed) {
        expect($feed)->toHaveKeys(['key', 'name', 'publisher', 'type', 'url', 'site'])
            ->and(array_keys(AdvisoryCatalog::TYPES))->toContain($feed['type'])
            ->and($feed['url'])->toStartWith('https://')
            ->and($feed['site'])->toStartWith('https://')
            // Public host names only (fetching still goes through UrlGuard like any feed).
            ->and(filter_var(parse_url($feed['url'], PHP_URL_HOST), FILTER_VALIDATE_IP))->toBeFalse();
    }
});

it('suggests advisory feeds for vendors on the watchlist', function () {
    expect(AdvisoryCatalog::forNames(['Fortinet', 'pan-os'])->pluck('key')->all())->toBe(['fortinet', 'paloalto'])
        ->and(AdvisoryCatalog::forNames(['Acme'])->all())->toBe([]);
});

it('follows and unfollows an advisory feed into an Advisories folder', function () {
    $component = Livewire::actingAs($this->user)->test('feeds.advisories')
        ->call('follow', 'fortinet')
        ->assertDispatched('advisories-changed');

    $subscription = $this->user->subscriptions()->with('feed', 'folder')->sole();
    expect($subscription->feed->url)->toBe('https://filestore.fortinet.com/fortiguard/rss/ir.xml')
        ->and($subscription->feed->isAdvisory())->toBeTrue()
        ->and($subscription->folder->name)->toBe('Advisories');
    Queue::assertPushed(FetchFeed::class);

    // A second one joins the same folder.
    $component->call('follow', 'cisco');
    expect($this->user->folders()->where('name', 'Advisories')->count())->toBe(1)
        ->and($this->user->subscriptions()->whereNotNull('folder_id')->count())->toBe(2);

    $component->assertSee('Following')->call('unfollow', 'fortinet');
    expect($this->user->subscriptions()->with('feed')->get()->pluck('feed.url')->all())
        ->toBe(['https://sec.cloudapps.cisco.com/security/center/psirtrss20/CiscoSecurityAdvisory.xml']);
});

it('can follow into another folder or none', function () {
    $folder = $this->user->folders()->create(['name' => 'Vendors', 'position' => 0]);

    Livewire::actingAs($this->user)->test('feeds.advisories')
        ->set('folderChoice', (string) $folder->id)->call('follow', 'cisco')
        ->set('folderChoice', '')->call('follow', 'debian');

    expect($this->user->subscriptions()->pluck('folder_id')->all())->toBe([$folder->id, null]);
});

it('marks a pasted advisory feed URL as an advisory feed too', function () {
    $subscription = app(SubscribeToFeed::class)->handle($this->user, 'https://security.paloaltonetworks.com/rss.xml');

    expect($subscription->feed->fresh()->kind)->toBe('advisory');

    $news = app(SubscribeToFeed::class)->handle($this->user, 'https://news.example.com/feed');
    expect($news->feed->fresh()->kind)->toBe('news');
});

it('shows watchlist suggestions until the feed is followed', function () {
    $this->user->watchlist()->create(['vendor' => 'Fortinet']);

    Livewire::actingAs($this->user)->test('feeds.advisories')
        ->assertSeeHtml('data-test="advisory-suggestions"')
        ->call('follow', 'fortinet')
        ->assertDontSeeHtml('data-test="advisory-suggestions"');

    // The Watchlist page points at the list while there is something to follow.
    $this->user->watchlist()->create(['vendor' => 'Cisco']);
    Livewire::actingAs($this->user)->test('pages::watchlist.index')
        ->assertSeeHtml('data-test="watchlist-advisories"')
        ->assertSee('Cisco PSIRT');
});

it('filters the list by search', function () {
    Livewire::actingAs($this->user)->test('feeds.advisories')
        ->set('search', 'debian')
        ->assertSeeHtml('data-test="advisory-debian"')
        ->assertDontSeeHtml('data-test="advisory-cisco"');
});

it('lets team admins follow advisories for the team, and nobody else', function () {
    $team = Team::query()->forceCreate(['name' => 'Blue team']);
    $member = User::factory()->create();
    $team->members()->attach([$this->user->id => ['role' => 'admin'], $member->id => ['role' => 'member']]);

    Livewire::actingAs($this->user)->test('feeds.advisories', ['teamId' => $team->id])->call('follow', 'ncsc-nl');

    $subscription = $team->subscriptions()->with('folder')->sole();
    expect($subscription->folder->team_id)->toBe($team->id)
        ->and($subscription->folder->name)->toBe('Advisories')
        ->and($this->user->subscriptions()->count())->toBe(0);

    Livewire::actingAs($member)->test('feeds.advisories', ['teamId' => $team->id])->assertForbidden();
});

it('keeps advisories out of story groups and Top stories, and lists them apart on CVE pages', function () {
    $news = Feed::factory()->create(['title' => 'Security Weekly']);
    $vendor = Feed::factory()->create(['title' => 'Fortinet PSIRT']);
    $vendor->forceFill(['kind' => 'advisory'])->save();
    $this->user->subscriptions()->create(['feed_id' => $news->id]);
    $this->user->subscriptions()->create(['feed_id' => $vendor->id]);

    $title = 'FortiOS SSL-VPN heap overflow CVE-2026-24242 exploited';
    $story = $news->entries()->create(['guid' => 'n', 'guid_hash' => sha1('n'), 'title' => $title, 'url' => 'https://news.example.com/n', 'published_at' => now()->subHour()]);
    $advisory = $vendor->entries()->create(['guid' => 'a', 'guid_hash' => sha1('a'), 'title' => $title, 'url' => 'https://fortiguard.example.com/a', 'published_at' => now()->subHours(2)]);

    $clusterer = app(StoryClusterer::class);
    expect($clusterer->cluster($advisory))->toBeNull()
        ->and($clusterer->cluster($story))->toBeNull(); // the only look-alike is the advisory

    expect(app(TopStories::class)->for($this->user)->pluck('id')->all())->toBe([$story->id]);

    $cve = Cve::create(['cve_id' => 'CVE-2026-24242']);
    $cve->entries()->attach([$story->id, $advisory->id]);

    Livewire::actingAs($this->user)->test('pages::security.cve', ['cveId' => 'CVE-2026-24242'])
        ->assertSeeHtml('data-test="cve-advisories"')
        ->assertSee('Open the advisory')
        ->assertSee('1 story in your feeds');
});

it('marks feeds people already follow when migrating', function () {
    $feed = Feed::factory()->create(['url' => 'https://www.debian.org/security/dsa']);

    expect($feed->fresh()->kind)->toBe('news'); // created after the migration ran

    $migration = require database_path('migrations/2026_12_04_000003_add_kind_to_feeds.php');
    $migration->down();
    $migration->up();

    expect($feed->fresh()->kind)->toBe('advisory');
});
