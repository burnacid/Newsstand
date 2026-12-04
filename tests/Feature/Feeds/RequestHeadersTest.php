<?php

use App\Models\Entry;
use App\Models\Feed;
use App\Models\User;
use App\Services\Feeds\FeedRefresher;
use App\Services\Feeds\FullTextExtractor;
use App\Support\RequestHeaders;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('reads headers as an admin types them, and refuses the ones Newsstand sets itself', function () {
    expect(RequestHeaders::parse("User-Agent: MyReader/1.0\n\n  Accept-Language :  nl, en \r\nCookie: consent=yes"))
        ->toBe(['User-Agent' => 'MyReader/1.0', 'Accept-Language' => 'nl, en', 'Cookie' => 'consent=yes'])
        ->and(RequestHeaders::format(['User-Agent' => 'A', 'Cookie' => 'b=c']))->toBe("User-Agent: A\nCookie: b=c");

    foreach ([
        'no colon here' => 'needs a name and a value',
        'Bad Name: x' => 'isn’t a valid header name',
        'Host: evil.example' => 'sets the Host header itself',
        'If-None-Match: "x"' => 'sets the If-None-Match header itself',
        'Proxy-Authorization: x' => 'sets the Proxy-Authorization header itself',
        'X-Empty:' => 'is empty',
    ] as $input => $message) {
        expect(fn () => RequestHeaders::parse($input))->toThrow(InvalidArgumentException::class, $message);
    }

    expect(fn () => RequestHeaders::parse(implode("\n", array_map(fn ($n) => "X-H{$n}: v", range(1, 21)))))
        ->toThrow(InvalidArgumentException::class, 'At most 20');
});

it('sends credentials only to the feed’s own host', function () {
    $headers = ['User-Agent' => 'MyReader/1.0', 'Cookie' => 'session=secret', 'Authorization' => 'Bearer x'];

    expect(RequestHeaders::for($headers, 'https://news.example.com/feed', 'https://NEWS.example.com/story/1'))->toBe($headers)
        ->and(RequestHeaders::for($headers, 'https://news.example.com/feed', 'https://other.example.org/story'))->toBe(['User-Agent' => 'MyReader/1.0']);
});

it('fetches a feed and its articles with the feed’s headers, stored encrypted', function () {
    $feed = Feed::factory()->create(['url' => 'https://news.example.com/feed.xml']);
    $feed->forceFill(['request_headers' => ['User-Agent' => 'MyReader/1.0', 'Cookie' => 'consent=yes']])->save();
    User::factory()->create()->subscriptions()->create(['feed_id' => $feed->id]);

    expect(DB::table('feeds')->where('id', $feed->id)->value('request_headers'))->not->toContain('consent');

    Http::fake(['*' => Http::response(feedFixture('rss.xml'))]);
    app(FeedRefresher::class)->refresh($feed->fresh());

    Http::assertSent(fn (Request $r) => $r->url() === 'https://news.example.com/feed.xml'
        && $r->header('User-Agent') === ['MyReader/1.0'] && $r->header('Cookie') === ['consent=yes']);

    // An article on another host gets the User-Agent, not the cookie.
    $entry = Entry::create(['feed_id' => $feed->id, 'guid' => 'x', 'guid_hash' => sha1('x'), 'title' => 'x', 'url' => 'https://elsewhere.example.org/a', 'published_at' => now()]);
    app(FullTextExtractor::class)->extract($entry);

    Http::assertSent(fn (Request $r) => $r->url() === 'https://elsewhere.example.org/a'
        && $r->header('User-Agent') === ['MyReader/1.0'] && $r->header('Cookie') === []);
});

it('lets admins set a feed’s headers when editing it, and nobody else', function () {
    $admin = User::factory()->admin()->create();
    $feed = Feed::factory()->create(['url' => 'https://news.example.com/feed.xml']);
    $subscription = $admin->subscriptions()->create(['feed_id' => $feed->id]);

    Livewire::actingAs($admin)->test('pages::feeds.index')
        ->call('edit', $subscription->id)
        ->assertSee('Request headers')
        ->set('editHeaders', 'Host: nope')
        ->call('saveEdit')
        ->assertHasErrors('editHeaders')
        ->set('editHeaders', "User-Agent: MyReader/1.0\nAccept-Language: nl")
        ->call('saveEdit')
        ->assertHasNoErrors();

    expect($feed->fresh()->request_headers)->toBe(['User-Agent' => 'MyReader/1.0', 'Accept-Language' => 'nl']);

    Livewire::actingAs($admin)->test('pages::feeds.index')
        ->call('edit', $subscription->id)
        ->assertSet('editHeaders', "User-Agent: MyReader/1.0\nAccept-Language: nl")
        ->set('editHeaders', '')
        ->call('saveEdit');
    expect($feed->fresh()->request_headers)->toBeNull();

    // A regular user doesn't see the field, and setting it anyway changes nothing.
    $feed->forceFill(['request_headers' => ['User-Agent' => 'Kept/1.0']])->save();
    $user = User::factory()->create();
    $theirs = $user->subscriptions()->create(['feed_id' => $feed->id]);

    Livewire::actingAs($user)->test('pages::feeds.index')
        ->call('edit', $theirs->id)
        ->assertDontSee('Request headers')
        ->assertSet('editHeaders', '')
        ->set('editHeaders', 'User-Agent: Mine/1.0')
        ->call('saveEdit')
        ->assertHasNoErrors();

    expect($feed->fresh()->request_headers)->toBe(['User-Agent' => 'Kept/1.0']);
});

it('subscribes with headers when a site needs them for the first request', function () {
    $admin = User::factory()->admin()->create();
    Http::fake(fn (Request $r) => $r->header('User-Agent') === ['MyReader/1.0']
        ? Http::response(feedFixture('rss.xml'))
        : Http::response('Forbidden', 403));

    Livewire::actingAs($admin)->test('pages::feeds.index')
        ->set('url', 'https://picky.example.com/feed.xml')
        ->call('discover')
        ->assertHasErrors('url')
        ->set('headers', 'User-Agent: MyReader/1.0')
        ->call('discover')
        ->assertHasNoErrors()
        ->assertSet('headers', '');

    expect(Feed::sole()->request_headers)->toBe(['User-Agent' => 'MyReader/1.0']);
});

it('points at the official alternative when cisa.gov refuses a feed', function () {
    $user = User::factory()->create();
    $feed = Feed::factory()->create(['url' => 'https://www.cisa.gov/cybersecurity-advisories/all.xml']);
    $feed->forceFill(['last_fetched_at' => now(), 'error_count' => 3, 'last_error' => 'The site refused the request (HTTP 403).'])->save();
    $folder = $user->folders()->create(['name' => 'Security', 'position' => 0]);
    $subscription = $user->subscriptions()->create(['feed_id' => $feed->id, 'folder_id' => $folder->id]);
    Http::fake(['*' => Http::response('{}')]);

    Livewire::actingAs($user)->test('pages::feeds.index')
        ->assertSeeHtml('data-test="follow-alternative-cisa-ics"')
        ->assertSee('Follow ICS Advisories (CSAF) instead')
        ->call('followAlternative', $subscription->id, 'cisa-ics')
        ->call('followAlternative', $subscription->id, 'not-a-feed')
        ->assertNotFound();

    $new = $user->subscriptions()->whereKeyNot($subscription->id)->sole();
    expect($new->feed->url)->toContain('cisa-csaf-ot-feed')
        ->and($new->folder_id)->toBe($folder->id)
        ->and($new->feed->isAdvisory())->toBeTrue();
});
