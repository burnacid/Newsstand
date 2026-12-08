<?php

use App\Models\Entry;
use App\Models\Feed;
use App\Models\Setting;
use App\Models\StorageSnapshot;
use App\Models\User;
use App\Services\Maintenance\DatabaseStats;
use App\Services\Maintenance\EntryPruner;
use Livewire\Livewire;

function storyIn(Feed $feed, string $guid, $publishedAt): Entry
{
    return $feed->entries()->create(['guid' => $guid, 'guid_hash' => sha1($guid), 'title' => $guid, 'published_at' => $publishedAt]);
}

it('records a daily snapshot of the database size', function () {
    $feed = Feed::factory()->create();
    storyIn($feed, 'a', now());
    storyIn($feed, 'b', now());

    $this->artisan('storage:snapshot')->assertSuccessful();
    $this->artisan('storage:snapshot')->assertSuccessful(); // a second run updates today's row

    $snapshot = StorageSnapshot::sole();
    expect($snapshot->date->isToday())->toBeTrue()
        ->and($snapshot->entries)->toBe(2)
        ->and($snapshot->database_bytes)->toBeGreaterThan(0); // SQLite reports page_count × page_size
});

it('works out the growth per day from the snapshots', function () {
    StorageSnapshot::create(['date' => now()->subDays(10)->toDateString(), 'database_bytes' => 1_000_000, 'entries' => 100, 'entry_states' => 0]);
    StorageSnapshot::create(['date' => now()->toDateString(), 'database_bytes' => 2_000_000, 'entries' => 300, 'entry_states' => 0]);

    $stats = app(DatabaseStats::class);
    $growth = $stats->growthPerDay($stats->history());

    expect($growth['bytes'])->toEqual(100_000)
        ->and($growth['entries'])->toEqual(20);
});

it('lists the tables and the feeds with the most stories', function () {
    $big = Feed::factory()->create(['title' => 'Noisy feed']);
    $small = Feed::factory()->create(['title' => 'Quiet feed']);
    foreach (range(1, 3) as $i) {
        storyIn($big, "big-{$i}", now());
    }
    storyIn($small, 'small', now());

    $stats = app(DatabaseStats::class);

    expect($stats->biggestFeeds()->pluck('stories_count', 'title')->all())->toBe(['Noisy feed' => 3, 'Quiet feed' => 1])
        ->and($stats->tables(50)->pluck('name'))->toContain('entries');
});

it('uses the retention set by an admin and remembers the last cleanup', function () {
    $feed = Feed::factory()->create();
    storyIn($feed, 'forty-days', now()->subDays(40));
    storyIn($feed, 'ten-days', now()->subDays(10));
    $starred = storyIn($feed, 'starred', now()->subDays(40));
    User::factory()->create()->entryStates()->attach($starred->id, ['starred_at' => now()]);

    expect(EntryPruner::retentionDays())->toBe(90);
    Setting::set('retention_days', 30);
    expect(app(EntryPruner::class)->prunable()->pluck('guid')->all())->toBe(['forty-days']);

    $this->artisan('entries:prune')->assertSuccessful();

    expect(Entry::pluck('guid')->sort()->values()->all())->toBe(['starred', 'ten-days'])
        ->and(EntryPruner::lastRun())->toMatchArray(['days' => 30, 'deleted' => 1, 'kept' => 1]);
});

it('lets admins change how long stories are kept', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)->test('pages::admin.settings')
        ->assertSet('retentionDays', 90)
        ->set('retentionDays', 3)->call('save')->assertHasErrors('retentionDays')
        ->set('retentionDays', 180)->call('save')->assertHasNoErrors();
    expect(Setting::get('retention_days'))->toBe(180);

    // Saving the server default again drops the override, so .env stays in charge.
    Livewire::actingAs($admin)->test('pages::admin.settings')->set('retentionDays', 90)->call('save');
    expect(Setting::get('retention_days'))->toBeNull();
});

it('shows database size, growth, tables and cleanup on the health page', function () {
    $admin = User::factory()->admin()->create();
    $feed = Feed::factory()->create(['title' => 'Noisy feed']);
    storyIn($feed, 'old', now()->subDays(200));
    StorageSnapshot::create(['date' => now()->subDays(2)->toDateString(), 'database_bytes' => 5_000_000, 'entries' => 10, 'entry_states' => 0]);
    StorageSnapshot::create(['date' => now()->toDateString(), 'database_bytes' => 7_000_000, 'entries' => 30, 'entry_states' => 0]);
    Setting::set('prune.last_run', ['at' => now()->subHours(5)->toIso8601String(), 'days' => 90, 'deleted' => 1234, 'kept' => 7, 'clusters' => 0]);

    Livewire::actingAs($admin)->test('pages::admin.health')
        ->assertSeeHtml('data-test="storage-chart"')
        ->assertSee('6.7 MB')     // last point of the chart
        ->assertSee('+1.0 MB')    // per day: 1,000,000 bytes
        ->assertSee('Noisy feed')
        ->assertSee('1,234')
        ->assertSee('Tonight: about 1 story to delete.');
});

it('explains the empty chart before there are two snapshots', function () {
    Livewire::actingAs(User::factory()->admin()->create())->test('pages::admin.health')
        ->assertSee('The growth chart fills in')
        ->assertSee('The nightly cleanup hasn’t run yet.');
});
