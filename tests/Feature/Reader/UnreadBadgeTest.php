<?php

use App\Models\Entry;
use App\Models\Feed;
use App\Models\User;
use App\Services\Reader\UnreadBadge;
use App\Support\UrlNormalizer;
use Livewire\Livewire;

function badgeStory(Feed $feed, string $url, array $attrs = []): Entry
{
    return $feed->entries()->create([
        'guid' => $url, 'guid_hash' => sha1($url), 'title' => $url,
        'url' => $url, 'url_hash' => UrlNormalizer::hash($url),
        'published_at' => now()->subHour(), ...$attrs,
    ]);
}

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->first = Feed::factory()->create();
    $this->second = Feed::factory()->create();
    $this->user->subscriptions()->create(['feed_id' => $this->first->id]);
    $this->user->subscriptions()->create(['feed_id' => $this->second->id]);

    $this->shared = badgeStory($this->first, 'https://news.example.com/shared');
    badgeStory($this->second, 'https://news.example.com/shared?utm_source=rss'); // same article, other feed
    $this->plain = badgeStory($this->first, 'https://news.example.com/plain');
    $this->read = badgeStory($this->first, 'https://news.example.com/read');
    badgeStory($this->first, 'https://news.example.com/ancient', ['published_at' => now()->subDays(60)]); // past the unread age
    badgeStory(Feed::factory()->create(), 'https://news.example.com/not-subscribed');

    $this->user->entryStates()->attach($this->read->id, ['read_at' => now()]);
});

it('counts every unread story once, like All stories in the sidebar', function () {
    expect(app(UnreadBadge::class)->count($this->user))->toBe(2);

    $this->actingAs($this->user)->getJson(route('reader.unread-count'))
        ->assertOk()
        ->assertExactJson(['count' => 2])
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('counts only highlighted and watchlist stories when asked', function () {
    $this->user->forceFill(['badge_count' => 'important'])->save();
    expect(app(UnreadBadge::class)->count($this->user))->toBe(0);

    // A rule highlighted one story...
    $this->user->entryStates()->attach($this->plain->id, ['highlight' => 'red']);
    // ...and the watchlist matched the article both feeds carry: it counts once.
    $item = $this->user->watchlist()->create(['vendor' => 'Fortinet']);
    $item->entries()->attach(Entry::where('url_hash', $this->shared->url_hash)->pluck('id'), ['reason' => 'text']);

    expect(app(UnreadBadge::class)->count($this->user))->toBe(2);

    // Read or muted stories drop out.
    $this->user->entryStates()->updateExistingPivot($this->plain->id, ['read_at' => now()]);
    $this->user->entryStates()->attach($this->shared->id, ['muted_at' => now()]);

    expect(app(UnreadBadge::class)->count($this->user->fresh()))->toBe(1); // the other copy is still unread
});

it('answers null when the count is turned off', function () {
    $this->user->forceFill(['badge_count' => 'off'])->save();

    $this->actingAs($this->user)->getJson(route('reader.unread-count'))->assertExactJson(['count' => null]);
});

it('keeps the count to signed-in people', function () {
    $this->getJson(route('reader.unread-count'))->assertUnauthorized();
});

it('saves the choice under Settings → Appearance', function () {
    Livewire::actingAs($this->user)->test('pages::settings.appearance')
        ->assertSet('badgeCount', 'all')
        ->set('badgeCount', 'important')
        ->assertDispatched('unread-changed');
    expect($this->user->fresh()->badge_count)->toBe('important');

    Livewire::actingAs($this->user)->test('pages::settings.appearance')
        ->set('badgeCount', 'everything')
        ->assertHasErrors('badgeCount');
    expect($this->user->fresh()->badge_count)->toBe('important');
});

it('points signed-in pages at the count', function () {
    $this->actingAs($this->user)->get(route('reader'))->assertSee('name="newsstand-unread"', false);
});
