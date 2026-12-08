<?php

use App\Models\Entry;
use App\Models\Feed;
use App\Models\User;
use App\Services\Reader\EntryQuery;
use App\Services\Reader\EntryStates;
use App\Services\Reader\ReaderSource;
use App\Support\UrlNormalizer;
use Livewire\Livewire;

// The same article in two feeds of one publisher (e.g. NOS "Algemeen" and "Binnenland").
function copyOf(Feed $feed, string $title, string $url, array $attrs = []): Entry
{
    return $feed->entries()->create([
        'guid' => $url, 'guid_hash' => sha1($url), 'title' => $title,
        'url' => $url, 'url_hash' => UrlNormalizer::hash($url),
        'published_at' => now()->subHour(), ...$attrs,
    ]);
}

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->folder = $this->user->folders()->create(['name' => 'NOS']);
    $this->general = Feed::factory()->create(['title' => 'NOS Algemeen']);
    $this->domestic = Feed::factory()->create(['title' => 'NOS Binnenland']);
    $this->user->subscriptions()->create(['feed_id' => $this->general->id, 'folder_id' => $this->folder->id]);
    $this->user->subscriptions()->create(['feed_id' => $this->domestic->id, 'folder_id' => $this->folder->id]);

    $this->first = copyOf($this->general, 'Storm op komst', 'https://nos.nl/l/100');
    // Tracking parameters don't make it a different article.
    $this->second = copyOf($this->domestic, 'Storm op komst', 'https://nos.nl/l/100?utm_source=rss');
    $this->only = copyOf($this->domestic, 'Alleen binnenland', 'https://nos.nl/l/200');
});

function listed(User $user, ReaderSource $source, bool $unreadOnly = false): array
{
    $query = app(EntryQuery::class);

    return $query->withoutDuplicates($query->for($user, $source, $unreadOnly), $user, $source)->pluck('entries.id')->sort()->values()->all();
}

it('shows an article that two feeds carry once, as the first stored copy', function () {
    expect(listed($this->user, ReaderSource::all()))->toBe([$this->first->id, $this->only->id])
        ->and(listed($this->user, ReaderSource::folder($this->folder->id)))->toBe([$this->first->id, $this->only->id]);
});

it('still shows each feed on its own in full', function () {
    expect(listed($this->user, ReaderSource::feed($this->domestic->id)))->toBe([$this->second->id, $this->only->id])
        ->and(listed($this->user, ReaderSource::feed($this->general->id)))->toBe([$this->first->id]);
});

it('keeps the copy when the earlier one is in a feed you do not follow', function () {
    $this->user->subscriptions()->where('feed_id', $this->general->id)->delete();

    expect(listed($this->user, ReaderSource::all()))->toBe([$this->second->id, $this->only->id]);
});

it('keeps the copy when you muted the earlier one', function () {
    app(EntryStates::class)->setColumns($this->user, $this->first->id, ['muted_at' => now()]);

    expect(listed($this->user, ReaderSource::all()))->toBe([$this->second->id, $this->only->id]);
});

it('does not merge stories without a link', function () {
    $a = $this->general->entries()->create(['guid' => 'x', 'guid_hash' => sha1('x'), 'title' => 'No link', 'published_at' => now()]);
    $b = $this->domestic->entries()->create(['guid' => 'y', 'guid_hash' => sha1('y'), 'title' => 'No link', 'published_at' => now()]);

    expect(listed($this->user, ReaderSource::all()))->toContain($a->id, $b->id);
});

it('reads and unreads every copy together', function () {
    $states = app(EntryStates::class);

    $states->markRead($this->user, [$this->first->id]);
    expect(listed($this->user, ReaderSource::feed($this->domestic->id), unreadOnly: true))->toBe([$this->only->id]);

    $states->markRead($this->user, [$this->first->id], false);
    expect(listed($this->user, ReaderSource::feed($this->domestic->id), unreadOnly: true))->toBe([$this->second->id, $this->only->id]);
});

it('does not touch read state for other users', function () {
    $other = User::factory()->create();
    $other->subscriptions()->create(['feed_id' => $this->domestic->id]);

    app(EntryStates::class)->markRead($this->user, [$this->first->id]);

    expect(listed($other, ReaderSource::all(), unreadOnly: true))->toBe([$this->second->id, $this->only->id]);
});

it('counts a shared article once in the unread totals', function () {
    $query = app(EntryQuery::class);
    $counts = $query->unreadCounts($this->user);
    $duplicates = $query->unreadDuplicates($this->user);

    expect($counts->sum())->toBe(3)
        ->and($query->unreadTotal($counts, $duplicates, [$this->general->id, $this->domestic->id]))->toBe(2)
        ->and($query->unreadTotal($counts, $duplicates, [$this->domestic->id]))->toBe(2)
        ->and($query->unreadTotal($counts, $duplicates, [$this->general->id]))->toBe(1);

    app(EntryStates::class)->markRead($this->user, [$this->second->id]);

    expect($query->unreadTotal($query->unreadCounts($this->user), $query->unreadDuplicates($this->user), [$this->general->id, $this->domestic->id]))->toBe(1);
});

it('lists the article once in the reader', function () {
    $html = Livewire::test('pages::reader.index')->html();

    expect(substr_count($html, 'data-entry-id="'.$this->first->id.'"'))->toBeGreaterThan(0)
        ->and(substr_count($html, 'data-entry-id="'.$this->second->id.'"'))->toBe(0);
});

it('marking all read in the folder also clears the hidden copy', function () {
    Livewire::withQueryParams(['s' => 'folder:'.$this->folder->id])
        ->test('pages::reader.index')
        ->call('markAllRead');

    expect(listed($this->user, ReaderSource::feed($this->domestic->id), unreadOnly: true))->toBe([]);
});
