<?php

use App\Models\Cve;
use App\Models\CveProduct;
use App\Models\Dashboard;
use App\Models\EntryNote;
use App\Models\Feed;
use App\Models\Team;
use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\Dashboards\Layout;
use App\Services\Dashboards\WidgetContent;
use App\Services\Reader\EntryQuery;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function dashStory(Feed $feed, string $title, array $attrs = [])
{
    return $feed->entries()->create([
        'guid' => $title, 'guid_hash' => sha1($feed->id.$title), 'title' => $title,
        'url' => 'https://example.com/'.md5($title), 'content' => "<p>Body of {$title}</p>", 'published_at' => now()->subHour(), ...$attrs,
    ]);
}

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Olivia Owner', 'email' => 'owner@example.com']);
    $this->viewer = User::factory()->create(['name' => 'Vic Viewer', 'email' => 'viewer@example.com']);
    $this->editor = User::factory()->create(['name' => 'Eddie Editor', 'email' => 'editor@example.com']);
    $this->stranger = User::factory()->create();

    $this->feed = Feed::factory()->create(['title' => 'Krebs']);
    $this->folder = $this->owner->folders()->create(['name' => 'Security']);
    $this->owner->subscriptions()->create(['feed_id' => $this->feed->id, 'folder_id' => $this->folder->id]);
    $this->story = dashStory($this->feed, 'Zero-day in VPN');

    $this->dashboard = $this->owner->dashboards()->create(['name' => 'Security briefing']);
    $this->widget = $this->dashboard->widgets()->create(['type' => 'feed', 'config' => ['feed_id' => $this->feed->id], 'position' => 0]);
    $this->dashboard->members()->attach($this->viewer->id, ['role' => 'viewer']);
    $this->dashboard->members()->attach($this->editor->id, ['role' => 'editor']);
});

// --- Access ---

it('lets owners and members view, and keeps strangers out', function () {
    foreach ([$this->owner, $this->viewer, $this->editor] as $user) {
        $this->actingAs($user)->get(route('dashboards.show', $this->dashboard))->assertOk()->assertSee('Zero-day in VPN');
    }

    $this->actingAs($this->stranger)->get(route('dashboards.show', $this->dashboard))->assertForbidden();
});

it('shows the owner\'s content to viewers who do not subscribe', function () {
    expect($this->viewer->subscriptions()->count())->toBe(0);

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('Krebs')
        ->assertSee('Zero-day in VPN')
        ->call('open', $this->story->id)
        ->assertSee('Body of Zero-day in VPN');
});

it('keeps read state per viewer', function () {
    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('open', $this->story->id);

    expect($this->viewer->entryStates()->find($this->story->id)?->pivot->read_at)->not->toBeNull()
        ->and($this->owner->entryStates()->find($this->story->id))->toBeNull()
        ->and(app(EntryQuery::class)->unreadCounts($this->owner)[$this->feed->id])->toBe(1);
});

it('refuses to open stories that are not part of the dashboard', function () {
    $other = dashStory(Feed::factory()->create(), 'Someone else\'s feed');

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('open', $other->id)
        ->assertSet('openEntryId', null)
        ->assertDontSee('Body of Someone');
});

it('lets editors change widgets but not share or delete', function () {
    $component = Livewire::actingAs($this->editor)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('toggleEditing')
        ->call('newWidget')
        ->set('wType', 'search')
        ->set('wQuery', 'vpn')
        ->call('saveWidget')
        ->assertHasNoErrors();

    expect($this->dashboard->widgets()->count())->toBe(2);

    $component->set('shareEmail', 'someone@example.com')->call('share')->assertForbidden();
    Livewire::actingAs($this->editor)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])->call('deleteDashboard')->assertForbidden();
    expect(Dashboard::find($this->dashboard->id))->not->toBeNull();
});

it('keeps viewers read-only', function () {
    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('toggleEditing')->assertForbidden();

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('removeWidget', $this->widget->id)->assertForbidden();

    expect($this->dashboard->widgets()->count())->toBe(1);
});

it('validates widget options against the owner\'s feeds', function () {
    $notOwners = Feed::factory()->create();

    Livewire::actingAs($this->editor)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('newWidget')
        ->set('wType', 'feed')
        ->set('wFeedId', (string) $notOwners->id)
        ->call('saveWidget')
        ->assertHasErrors('wFeedId');
});

// --- Widgets ---

it('renders every widget type', function () {
    $tag = $this->owner->tags()->create(['name' => 'must-read']);
    $tagged = dashStory($this->feed, 'Tagged story');
    $tag->entries()->attach($tagged->id);
    $starred = dashStory($this->feed, 'Starred story');
    $this->owner->entryStates()->attach($starred->id, ['starred_at' => now()]);
    $cveStory = dashStory($this->feed, 'Citrix Bleed');
    $cveStory->cves()->attach(Cve::create(['cve_id' => 'CVE-2023-4966', 'in_kev' => true, 'cvss_score' => 9.4, 'severity' => 'critical']));

    foreach ([
        ['folder', ['folder_id' => $this->folder->id]],
        ['search', ['query' => 'zero-day']],
        ['tag', ['tag_id' => $tag->id]],
        ['starred', []],
        ['top', []],
        ['cves', ['filter' => 'kev']],
    ] as $i => [$type, $config]) {
        $this->dashboard->widgets()->create(['type' => $type, 'config' => $config, 'position' => $i + 1]);
    }

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('Security')                  // folder title
        ->assertSee('Search: zero-day')
        ->assertSee('#must-read')
        ->assertSee('Tagged story')
        ->assertSee('Starred by Olivia Owner')
        ->assertSee('Starred story')
        ->assertSee('Top stories')
        ->assertSee('Actively exploited')
        ->assertSee('CVE-2023-4966');
});

it('lets viewers open the owner\'s tagged stories from unsubscribed feeds', function () {
    $outside = dashStory(Feed::factory()->create(), 'Curated from elsewhere');
    $tag = $this->owner->tags()->create(['name' => 'curated']);
    $tag->entries()->attach($outside->id);
    $this->dashboard->widgets()->create(['type' => 'tag', 'config' => ['tag_id' => $tag->id], 'position' => 1]);

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('open', $outside->id)
        ->assertSee('Body of Curated from elsewhere');
});

it('ignores leftover values of other widget types when saving', function () {
    $tag = $this->owner->tags()->create(['name' => 'curated']);

    // A stale feed id from before switching "Shows" to a tag must not block saving.
    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('newWidget')
        ->set('wFeedId', '999999')
        ->set('wType', 'tag')
        ->set('wTagId', (string) $tag->id)
        ->call('saveWidget')
        ->assertHasNoErrors();

    expect($this->dashboard->widgets()->where('type', 'tag')->first()->config)->toBe(['limit' => 8, 'tag_id' => $tag->id]);
});

// --- Layout ---

it('settles a layout: no overlaps, everything floated up, kept on the grid', function () {
    $layout = Layout::settle([
        ['id' => 1, 'x' => 0, 'y' => 4, 'w' => 6, 'h' => 3],   // floats up to the top
        ['id' => 2, 'x' => 3, 'y' => 0, 'w' => 6, 'h' => 3],   // overlaps 1 once that is up
        ['id' => 3, 'x' => 10, 'y' => 0, 'w' => 6, 'h' => 30], // too wide for its column, too tall
    ]);

    // Nothing overlaps.
    foreach ($layout as $a) {
        foreach ($layout as $b) {
            if ($a['id'] < $b['id']) {
                $overlap = $a['x'] < $b['x'] + $b['w'] && $b['x'] < $a['x'] + $a['w'] && $a['y'] < $b['y'] + $b['h'] && $b['y'] < $a['y'] + $a['h'];
                expect($overlap)->toBeFalse();
            }
        }
    }

    $byId = collect($layout)->keyBy('id');
    expect($byId[2])->toBe(['id' => 2, 'x' => 3, 'y' => 0, 'w' => 6, 'h' => 3])
        ->and($byId[1])->toBe(['id' => 1, 'x' => 0, 'y' => 3, 'w' => 6, 'h' => 3])
        ->and($byId[3])->toBe(['id' => 3, 'x' => 6, 'y' => 3, 'w' => 6, 'h' => Layout::MAX_H])
        ->and(collect($layout)->pluck('id')->all())->toBe([2, 1, 3]); // reading order
});

it('puts new widgets in the first free spot', function () {
    // The feed widget from beforeEach is at the top left, 4 wide.
    expect($this->widget->fresh()->only('x', 'y', 'w', 'h'))->toBe(['x' => 0, 'y' => 0, 'w' => 4, 'h' => 6]);

    $wide = dashWidget($this->dashboard, 'top')->fresh();
    $wide->update(['w' => 8]);
    $third = $this->dashboard->widgets()->create(['type' => 'stats', 'config' => [], 'w' => 6]);

    expect($wide->only('x', 'y'))->toBe(['x' => 4, 'y' => 0])
        ->and($third->only('x', 'y', 'h'))->toBe(['x' => 0, 'y' => 6, 'h' => 2]);
});

it('stores the layout arranged in the grid editor', function () {
    $top = dashWidget($this->dashboard, 'top');
    $elsewhere = $this->stranger->dashboards()->create(['name' => 'Not this one'])->widgets()->create(['type' => 'top', 'config' => []]);

    Livewire::actingAs($this->editor)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('saveLayout', [
            ['id' => $top->id, 'x' => 0, 'y' => 0, 'w' => 12, 'h' => 4],
            ['id' => $this->widget->id, 'x' => 2, 'y' => 1, 'w' => 5, 'h' => 8],
            ['id' => $elsewhere->id, 'x' => 5, 'y' => 5, 'w' => 1, 'h' => 2],
            ['id' => 'nonsense'],
        ])
        ->assertHasNoErrors();

    expect($top->fresh()->only('x', 'y', 'w', 'h', 'position'))->toBe(['x' => 0, 'y' => 0, 'w' => 12, 'h' => 4, 'position' => 0])
        ->and($this->widget->fresh()->only('x', 'y', 'w', 'h', 'position'))->toBe(['x' => 2, 'y' => 4, 'w' => 5, 'h' => 8, 'position' => 1]) // pushed below
        ->and($elsewhere->fresh()->only('x', 'y', 'w'))->toBe(['x' => 0, 'y' => 0, 'w' => 4]); // not this dashboard's

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('saveLayout', [['id' => $top->id, 'x' => 6, 'y' => 0, 'w' => 3, 'h' => 3]])
        ->assertForbidden();
});

it('sizes widgets from their menu and the editor', function () {
    $component = Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('resizeWidget', $this->widget->id, 12, null);
    expect($this->widget->fresh()->only('w', 'h'))->toBe(['w' => 12, 'h' => 6]);

    $component->call('resizeWidget', $this->widget->id, null, 9);
    expect($this->widget->fresh()->only('w', 'h'))->toBe(['w' => 12, 'h' => 9]);

    // Sizes the menu does not offer are ignored.
    $component->call('resizeWidget', $this->widget->id, 13, 1);
    expect($this->widget->fresh()->only('w', 'h'))->toBe(['w' => 12, 'h' => 9]);

    $component->call('editWidget', $this->widget->id)
        ->assertSet('wWidth', 12)->assertSet('wHeight', 9)
        ->set('wWidth', 6)->set('wHeight', 3)
        ->call('saveWidget')->assertHasNoErrors();
    expect($this->widget->fresh()->only('w', 'h'))->toBe(['w' => 6, 'h' => 3]);

    $component->call('editWidget', $this->widget->id)->set('wWidth', 20)->set('wHeight', 40)->call('saveWidget')->assertHasErrors(['wWidth', 'wHeight']);

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('resizeWidget', $this->widget->id, 4, null)
        ->assertForbidden();
});

it('closes the gap when a widget is removed', function () {
    $below = $this->dashboard->widgets()->create(['type' => 'top', 'config' => [], 'w' => 12]);
    expect($below->y)->toBe(6);

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('removeWidget', $this->widget->id);

    expect($below->fresh()->y)->toBe(0);
});

it('lays the grid out with CSS when viewing and with the grid editor when editing', function () {
    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSeeHtml('class="dash-grid"')
        ->assertSeeHtml('--x: 0; --y: 0; --w: 4; --h: 6')
        ->assertDontSeeHtml('x-data="dashboardGrid"')
        ->call('toggleEditing')
        ->assertSeeHtml('x-data="dashboardGrid"')
        ->assertSeeHtml('gs-id="'.$this->widget->id.'" gs-x="0" gs-y="0" gs-w="4" gs-h="6"')
        ->assertSeeHtml('data-grid-handle');
});

// --- Unread only ---

it('shows only the viewer\'s unread stories when asked', function () {
    $read = dashStory($this->feed, 'Already read story');
    $this->viewer->entryStates()->attach($read->id, ['read_at' => now()]);

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('Already read story')
        ->set('unreadOnly', true)
        ->assertDontSee('Already read story')
        ->assertSee('Zero-day in VPN');

    // Someone else's read state doesn't matter.
    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->set('unreadOnly', true)
        ->assertSee('Already read story');
});

it('keeps an opened story visible until you leave, and remembers the choice', function () {
    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->set('unreadOnly', true)
        ->call('open', $this->story->id)
        ->assertSee('Zero-day in VPN');

    // Next visit: remembered, and the story is now read so it's gone.
    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSet('unreadOnly', true)
        ->assertDontSee('Zero-day in VPN')
        ->assertSee('All caught up here.');
});

it('filters top stories by unread too', function () {
    $this->dashboard->widgets()->create(['type' => 'top', 'config' => [], 'position' => 1]);
    $this->viewer->entryStates()->attach($this->story->id, ['read_at' => now()]);

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->set('unreadOnly', true)
        ->assertDontSee('Zero-day in VPN');
});

// --- Sharing ---

it('shares with users by email and manages roles', function () {
    $new = User::factory()->create(['email' => 'new@example.com', 'name' => 'Nina New']);

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->set('shareEmail', 'NEW@example.com')
        ->set('shareRole', 'editor')
        ->call('share')
        ->assertHasNoErrors()
        ->assertSee('Nina New')
        ->set('shareEmail', 'nobody@example.com')
        ->call('share')
        ->assertHasErrors('shareEmail')
        ->call('changeRole', $new->id, 'viewer')
        ->call('removeMember', $this->viewer->id);

    expect($this->dashboard->roleOf($new))->toBe('viewer')
        ->and($this->dashboard->roleOf($this->viewer))->toBeNull();
});

it('lists own and shared dashboards', function () {
    Livewire::actingAs($this->viewer)->test('pages::dashboards.index')
        ->assertSee('Shared with you')
        ->assertSee('Security briefing')
        ->assertSee('by Olivia Owner');
});

it('creates a dashboard from the security template', function () {
    Livewire::actingAs($this->stranger)->test('pages::dashboards.index')
        ->set('name', 'My briefing')
        ->call('create')
        ->assertRedirect();

    $dashboard = $this->stranger->dashboards()->sole();
    expect($dashboard->widgets()->pluck('type')->all())->toBe(['top', 'cves', 'cves', 'search']);
});

it('lets members leave and owners delete', function () {
    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])->call('leave');
    expect($this->dashboard->roleOf($this->viewer))->toBeNull();

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])->call('deleteDashboard');
    expect(Dashboard::count())->toBe(0);
});

// --- Default dashboard ---

it('opens your default dashboard from the Dashboards link, or the overview without one', function () {
    $this->actingAs($this->owner)->get(route('dashboard'))->assertRedirect(route('dashboards.index'));

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('toggleDefault');

    expect($this->viewer->fresh()->default_dashboard_id)->toBe($this->dashboard->id);
    $this->actingAs($this->viewer->fresh())->get(route('dashboard'))->assertRedirect(route('dashboards.show', $this->dashboard));

    // Toggling again unsets it.
    Livewire::actingAs($this->viewer->fresh())->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('toggleDefault');
    expect($this->viewer->fresh()->default_dashboard_id)->toBeNull();
});

it('ignores a default dashboard you can no longer see', function () {
    $this->viewer->forceFill(['default_dashboard_id' => $this->dashboard->id])->save();
    $this->dashboard->members()->detach($this->viewer->id);

    expect($this->viewer->fresh()->defaultDashboard())->toBeNull();
    $this->actingAs($this->viewer->fresh())->get(route('dashboard'))->assertRedirect(route('dashboards.index'));
});

it('clears the default when the dashboard is deleted', function () {
    $this->owner->forceFill(['default_dashboard_id' => $this->dashboard->id])->save();
    $this->dashboard->delete();

    expect($this->owner->fresh()->default_dashboard_id)->toBeNull();
});

it('does not let strangers set a dashboard as their default', function () {
    Livewire::actingAs($this->stranger)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertForbidden();

    expect($this->stranger->fresh()->default_dashboard_id)->toBeNull();
});

// --- Sidebar ---

it('lists personal and shared dashboards in the sidebar, default first', function () {
    $other = $this->owner->dashboards()->create(['name' => 'Another board']);

    $this->actingAs($this->owner);
    Livewire::test('reader.nav')->assertSeeInOrder(['Dashboards', 'Another board', 'Security briefing']);

    $this->owner->forceFill(['default_dashboard_id' => $this->dashboard->id])->save();
    Livewire::test('reader.nav')->assertSeeInOrder(['Dashboards', 'Security briefing', 'Another board']);

    // Shared directly with you.
    $this->actingAs($this->viewer);
    Livewire::test('reader.nav')->assertSee('Security briefing')->assertDontSee('Another board');

    $this->actingAs($this->stranger);
    Livewire::test('reader.nav')->assertDontSee('Security briefing');
});

// --- Public link ---

it('publishes a read-only public link', function () {
    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])->call('togglePublicLink');
    $token = $this->dashboard->fresh()->share_token;
    expect($token)->toHaveLength(40);

    auth()->logout();
    $this->get(route('dashboards.public', $token))
        ->assertOk()
        ->assertSee('Security briefing')
        ->assertSee('Zero-day in VPN')
        ->assertSee('https://example.com/', false)
        ->assertDontSee('Body of Zero-day in VPN')
        ->assertDontSee('owner@example.com');

    $this->get(route('dashboards.public', 'wrong-token-'.str_repeat('x', 30)))->assertNotFound();

    // Turning it off revokes the link.
    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])->call('togglePublicLink');
    auth()->logout();
    $this->get(route('dashboards.public', $token))->assertNotFound();
});

it('shows only the owner\'s unread stories on a public link when asked', function () {
    $read = dashStory($this->feed, 'Story the owner read');
    $this->owner->entryStates()->attach($read->id, ['read_at' => now()]);
    $this->viewer->entryStates()->attach($this->story->id, ['read_at' => now()]); // a member's reading doesn't count
    dashWidget($this->dashboard, 'top');

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('togglePublicLink')
        ->assertSee('Only stories I haven’t read')
        ->call('togglePublicUnread');
    $dashboard = $this->dashboard->fresh();
    expect($dashboard->public_unread_user_id)->toBe($this->owner->id);

    auth()->logout();
    $this->get(route('dashboards.public', $dashboard->share_token))
        ->assertOk()
        ->assertSee('Unread stories')
        ->assertSee('Zero-day in VPN')
        ->assertDontSee('Story the owner read');

    // Off again: every story.
    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])->call('togglePublicUnread');
    expect($this->dashboard->fresh()->public_unread_user_id)->toBeNull();
    auth()->logout();
    $this->get(route('dashboards.public', $dashboard->share_token))
        ->assertSee('Story the owner read')
        ->assertDontSee('Unread stories');
});

it('uses the admin\'s read state on a team dashboard\'s public link, while they manage it', function () {
    $team = Team::query()->forceCreate(['name' => 'Blue team']);
    $team->members()->attach([$this->owner->id => ['role' => 'owner'], $this->editor->id => ['role' => 'admin']]);
    $team->subscriptions()->create(['feed_id' => $this->feed->id]);
    $board = $this->owner->dashboards()->create(['name' => 'Team board', 'team_id' => $team->id]);
    dashWidget($board, 'feed', ['feed_id' => $this->feed->id]);
    $board->forceFill(['share_token' => str_repeat('t', 40)])->save();
    $this->editor->entryStates()->attach($this->story->id, ['read_at' => now()]);

    Livewire::actingAs($this->editor)->test('pages::dashboards.show', ['dashboard' => $board])->call('togglePublicUnread');
    expect($board->fresh()->public_unread_user_id)->toBe($this->editor->id);

    // Another admin sees whose reading it follows.
    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $board])
        ->assertSee('Only stories Eddie Editor hasn’t read');

    auth()->logout();
    $this->get(route('dashboards.public', $board->share_token))->assertDontSee('Zero-day in VPN')->assertSee('All caught up here.');

    // No longer an admin: the link shows everything again.
    $team->members()->updateExistingPivot($this->editor->id, ['role' => 'member']);
    $this->get(route('dashboards.public', $board->share_token))->assertSee('Zero-day in VPN');

    // Members who don't manage the dashboard can't change it.
    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('togglePublicUnread')->assertForbidden();
});

it('only lets owners manage the public link', function () {
    Livewire::actingAs($this->editor)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('togglePublicLink')->assertForbidden();

    expect($this->dashboard->fresh()->share_token)->toBeNull();
});

// --- Widget sources and time windows ---

it('limits a widget to chosen teams and folders', function () {
    $this->widget->delete(); // the feed widget would show the folder's stories anyway
    $team = Team::query()->forceCreate(['name' => 'Red team']);
    $team->members()->attach($this->owner->id, ['role' => 'member']);
    $teamFeed = Feed::factory()->create(['title' => 'Team wire']);
    $team->subscriptions()->create(['feed_id' => $teamFeed->id]);
    dashStory($teamFeed, 'Team ransomware story');
    dashStory($this->feed, 'Folder ransomware story');

    $component = Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('newWidget')
        ->set('wType', 'search')
        ->set('wQuery', 'ransomware')
        ->set('wSources', ['team:'.$team->id])
        ->call('saveWidget')
        ->assertHasNoErrors()
        ->assertSee('Team ransomware story')
        ->assertDontSee('Folder ransomware story');

    $widget = $this->dashboard->widgets()->where('type', 'search')->first();
    expect($widget->config['sources'])->toBe(['team:'.$team->id]);

    $component->call('editWidget', $widget->id)
        ->assertSet('wSources', ['team:'.$team->id])
        ->set('wSources', ['folder:'.$this->folder->id])
        ->call('saveWidget')
        ->assertSee('Folder ransomware story')
        ->assertDontSee('Team ransomware story');

    // Both together, and none at all, show everything.
    $component->call('editWidget', $widget->id)->set('wSources', ['folder:'.$this->folder->id, 'team:'.$team->id])->call('saveWidget')
        ->assertSee('Folder ransomware story')->assertSee('Team ransomware story');
    $component->call('editWidget', $widget->id)->set('wSources', [])->call('saveWidget')
        ->assertSee('Folder ransomware story')->assertSee('Team ransomware story');
    expect($widget->fresh()->config)->not->toHaveKey('sources');
});

it('refuses sources the dashboard owner cannot use', function () {
    $otherTeam = Team::query()->forceCreate(['name' => 'Not ours']);
    $otherFolder = $this->stranger->folders()->create(['name' => 'Private']);

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('newWidget')
        ->set('wType', 'top')
        ->set('wSources', ['team:'.$otherTeam->id, 'folder:'.$otherFolder->id])
        ->call('saveWidget')
        ->assertHasErrors(['wSources.0', 'wSources.1']);
});

it('shows vulnerabilities from the chosen time window', function () {
    $this->widget->delete();
    $old = dashStory($this->feed, 'Old advisory', ['published_at' => now()->subDays(20)]);
    $old->cves()->attach(Cve::create(['cve_id' => 'CVE-2024-0001', 'in_kev' => true, 'cvss_score' => 9.8, 'severity' => 'critical']));

    $component = Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('newWidget')
        ->set('wType', 'cves')
        ->assertSet('wDays', 14)
        ->call('saveWidget')
        ->assertHasNoErrors()
        ->assertDontSee('CVE-2024-0001')
        ->assertSee('No vulnerabilities in the last 14 days.');

    $widget = $this->dashboard->widgets()->where('type', 'cves')->first();

    $component->call('editWidget', $widget->id)->set('wDays', 30)->call('saveWidget')->assertHasNoErrors()->assertSee('CVE-2024-0001');
    expect($widget->fresh()->config['days'])->toBe(30);

    $component->call('editWidget', $widget->id)->set('wDays', 5)->call('saveWidget')->assertHasErrors('wDays');
});

// --- More widgets ---

function dashWidget(Dashboard $dashboard, string $type, array $config = [])
{
    return $dashboard->widgets()->create(['type' => $type, 'config' => $config, 'position' => (int) $dashboard->widgets()->max('position') + 1]);
}

it('filters vulnerabilities likely to be exploited or used in ransomware', function () {
    $story = dashStory($this->feed, 'Patch Tuesday');
    $story->cves()->attach([
        Cve::create(['cve_id' => 'CVE-2026-1001', 'epss_score' => 0.42])->id,
        Cve::create(['cve_id' => 'CVE-2026-1002', 'epss_score' => 0.01])->id,
        Cve::create(['cve_id' => 'CVE-2026-1003', 'in_kev' => true, 'kev_ransomware' => true])->id,
        Cve::create(['cve_id' => 'CVE-2026-1004', 'in_kev' => true])->id,
    ]);
    $likely = dashWidget($this->dashboard, 'cves', ['filter' => 'likely']);
    $ransomware = dashWidget($this->dashboard, 'cves', ['filter' => 'ransomware']);
    $content = app(WidgetContent::class);

    expect($content->for($likely, $this->owner)->pluck('cve_id')->all())->toBe(['CVE-2026-1001'])
        ->and($content->for($ransomware, $this->owner)->pluck('cve_id')->all())->toBe(['CVE-2026-1003']);

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('Likely to be exploited')
        ->assertSee('Used in ransomware')
        ->assertSee('EPSS 42%');
});

it('lists the newest KEV additions, mentioned or not', function () {
    Cve::create(['cve_id' => 'CVE-2026-2001', 'in_kev' => true, 'kev_added_on' => now()->subDays(2)->toDateString(), 'kev_vendor' => 'Ivanti', 'kev_product' => 'Connect Secure']);
    Cve::create(['cve_id' => 'CVE-2026-2002', 'in_kev' => true, 'kev_added_on' => now()->subDay()->toDateString(), 'kev_ransomware' => true]);
    Cve::create(['cve_id' => 'CVE-2026-2003', 'in_kev' => true, 'kev_added_on' => now()->subDays(60)->toDateString()]);
    Cve::create(['cve_id' => 'CVE-2026-2004', 'in_kev' => false]);
    $widget = dashWidget($this->dashboard, 'kev', ['days' => 30]);

    expect(app(WidgetContent::class)->for($widget, $this->owner)->pluck('cve_id')->all())->toBe(['CVE-2026-2002', 'CVE-2026-2001']);

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('New in CISA KEV')
        ->assertSee('Ivanti Connect Secure')
        ->assertSee('Ransomware')
        ->assertDontSee('CVE-2026-2003');
});

it('shows watched products with their CVEs and stories in the window', function () {
    $fortinet = WatchlistItem::forceCreate(['user_id' => $this->owner->id, 'vendor' => 'Fortinet', 'product' => 'FortiOS']);
    $quiet = WatchlistItem::forceCreate(['user_id' => $this->owner->id, 'vendor' => 'Acme', 'product' => 'Widget']);
    WatchlistItem::forceCreate(['user_id' => $this->stranger->id, 'vendor' => 'Strangers', 'product' => 'Thing']);

    $kev = Cve::create(['cve_id' => 'CVE-2026-3001', 'in_kev' => true]);
    $plain = Cve::create(['cve_id' => 'CVE-2026-3002']);
    $old = Cve::create(['cve_id' => 'CVE-2026-3003']);
    foreach ([$kev, $plain, $old] as $cve) {
        CveProduct::record($cve->id, [['Fortinet', 'FortiOS']], 'nvd');
    }
    $story = dashStory($this->feed, 'FortiOS under attack');
    $story->cves()->attach([$kev->id, $plain->id]);
    dashStory($this->feed, 'Old FortiOS bug', ['published_at' => now()->subDays(40)])->cves()->attach($old->id);
    DB::table('watchlist_hits')->insert(['watchlist_item_id' => $fortinet->id, 'entry_id' => $story->id, 'reason' => 'cve', 'created_at' => now()]);

    $rows = app(WidgetContent::class)->for(dashWidget($this->dashboard, 'products', ['days' => 14]), $this->owner);

    expect($rows->pluck('label')->all())->toBe([$fortinet->label(), $quiet->label()])
        ->and($rows[0]->cves)->toBe(2)
        ->and($rows[0]->kev)->toBe(1)
        ->and($rows[0]->stories)->toBe(1)
        ->and($rows[1]->cves)->toBe(0);

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('Watched products')
        ->assertSee('2 CVEs')
        ->assertDontSee('Strangers');
});

it('ranks vendors by CVEs in the dashboard\'s feeds only', function () {
    $mine = dashStory($this->feed, 'Microsoft and Cisco patches');
    foreach ([['microsoft', 'windows'], ['microsoft', 'exchange'], ['cisco', 'ios']] as $i => $product) {
        $cve = Cve::create(['cve_id' => 'CVE-2026-400'.$i, 'in_kev' => $i === 2]);
        CveProduct::record($cve->id, [$product], 'nvd');
        $mine->cves()->attach($cve->id);
    }
    $elsewhere = Cve::create(['cve_id' => 'CVE-2026-4009']);
    CveProduct::record($elsewhere->id, [['oracle', 'weblogic']], 'nvd');
    dashStory(Feed::factory()->create(), 'Oracle story')->cves()->attach($elsewhere->id);

    $rows = app(WidgetContent::class)->for(dashWidget($this->dashboard, 'vendors', ['days' => 7]), $this->owner);

    expect($rows->pluck('vendor')->all())->toBe(['microsoft', 'cisco'])
        ->and($rows[0]->cves)->toBe(2)
        ->and($rows[1]->kev)->toBe(1);
});

it('counts stories, CVEs and watchlist hits at a glance', function () {
    $story = dashStory($this->feed, 'Busy day');
    $story->cves()->attach([
        Cve::create(['cve_id' => 'CVE-2026-5001', 'cvss_score' => 9.8, 'in_kev' => true])->id,
        Cve::create(['cve_id' => 'CVE-2026-5002', 'cvss_score' => 5.0])->id,
    ]);
    dashStory($this->feed, 'Last month', ['published_at' => now()->subDays(20)]);
    dashStory(Feed::factory()->create(), 'Not on this dashboard');
    $item = WatchlistItem::forceCreate(['user_id' => $this->owner->id, 'vendor' => 'Acme']);
    DB::table('watchlist_hits')->insert(['watchlist_item_id' => $item->id, 'entry_id' => $story->id, 'reason' => 'text', 'created_at' => now()]);

    $tiles = app(WidgetContent::class)->for(dashWidget($this->dashboard, 'stats', ['days' => 7]), $this->owner)->pluck('value', 'key')->all();

    expect($tiles)->toBe(['stories' => 2, 'cves' => 2, 'critical' => 1, 'exploited' => 1, 'watchlist' => 1]);

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('At a glance')
        ->assertSee('CVEs mentioned')
        ->assertSee('7d');
});

it('renders a note as safe Markdown', function () {
    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->call('newWidget')
        ->set('wType', 'note')
        ->call('saveWidget')
        ->assertHasErrors('wBody')
        ->set('wBody', "**On call:** Sam\n\n[Runbook](https://wiki.example.com/runbook) <script>alert(1)</script> [bad](javascript:alert(1))")
        ->call('saveWidget')
        ->assertHasNoErrors()
        ->assertSeeHtml('<strong>On call:</strong>')
        ->assertSeeHtml('href="https://wiki.example.com/runbook"')
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertDontSeeHtml('javascript:alert');

    $widget = $this->dashboard->widgets()->where('type', 'note')->first();
    expect($widget->config)->not->toHaveKey('limit')->not->toHaveKey('days');
});

it('shows the owner\'s read-later stories, and offers them on personal dashboards only', function () {
    $later = dashStory(Feed::factory()->create(), 'Long read');
    $this->owner->entryStates()->attach($later->id, ['read_later_at' => now()]);
    dashWidget($this->dashboard, 'later');

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('Read later')
        ->assertSee('Long read')
        ->call('open', $later->id)
        ->assertSet('openEntryId', $later->id);

    $team = Team::query()->forceCreate(['name' => 'Blue team']);
    $team->members()->attach($this->owner->id, ['role' => 'owner']);
    $teamBoard = $this->owner->dashboards()->create(['name' => 'Team board', 'team_id' => $team->id]);

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $teamBoard])
        ->call('newWidget')
        ->set('wType', 'later')
        ->call('saveWidget')
        ->assertHasErrors('wType');
});

it('shows the team\'s notes on a team dashboard and the owner\'s on a personal one', function () {
    $team = Team::query()->forceCreate(['name' => 'Blue team']);
    $team->members()->attach([$this->owner->id => ['role' => 'owner'], $this->stranger->id => ['role' => 'member']]);
    $team->subscriptions()->create(['feed_id' => $this->feed->id]);
    $teamBoard = $this->owner->dashboards()->create(['name' => 'Team board', 'team_id' => $team->id]);

    $unsubscribed = dashStory(Feed::factory()->create(), 'Story with notes');
    EntryNote::forceCreate(['entry_id' => $unsubscribed->id, 'user_id' => $this->owner->id, 'team_id' => null, 'body' => 'Owner private note']);
    EntryNote::forceCreate(['entry_id' => $this->story->id, 'user_id' => $this->stranger->id, 'team_id' => $team->id, 'body' => 'Team note from a member']);
    EntryNote::forceCreate(['entry_id' => $this->story->id, 'user_id' => $this->stranger->id, 'team_id' => null, 'body' => 'Someone else private']);

    dashWidget($this->dashboard, 'notes');
    dashWidget($teamBoard, 'notes');

    Livewire::actingAs($this->viewer)->test('pages::dashboards.show', ['dashboard' => $this->dashboard])
        ->assertSee('Recent notes')
        ->assertSee('Owner private note')
        ->assertDontSee('Team note from a member')
        ->assertDontSee('Someone else private')
        ->call('open', $unsubscribed->id)
        ->assertSet('openEntryId', $unsubscribed->id);

    Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $teamBoard])
        ->assertSee('Team note from a member')
        ->assertDontSee('Owner private note')
        ->assertDontSee('Someone else private');
});

it('leaves read-later and notes widgets off public links', function () {
    $later = dashStory($this->feed, 'Saved for later');
    $this->owner->entryStates()->attach($later->id, ['read_later_at' => now()]);
    EntryNote::forceCreate(['entry_id' => $this->story->id, 'user_id' => $this->owner->id, 'body' => 'Internal triage note']);
    dashWidget($this->dashboard, 'later', [])->update(['title' => 'My later pile']);
    dashWidget($this->dashboard, 'notes', [])->update(['title' => 'Our notes']);
    dashWidget($this->dashboard, 'note', ['body' => 'Welcome, **readers**'])->update(['title' => 'About']);
    dashWidget($this->dashboard, 'stats', ['days' => 7]);
    $this->dashboard->forceFill(['share_token' => str_repeat('a', 40)])->save();

    auth()->logout();
    $this->get(route('dashboards.public', str_repeat('a', 40)))
        ->assertOk()
        ->assertDontSee('My later pile')
        ->assertDontSee('Our notes')
        ->assertDontSee('Internal triage note')
        ->assertSee('About')
        ->assertSee('<strong>readers</strong>', false)
        ->assertSee('At a glance')
        ->assertSee('Zero-day in VPN');

    expect(app(WidgetContent::class)->for($this->dashboard->widgets()->where('type', 'notes')->first(), null))->toBeEmpty();
});

it('saves a time window only for windowed widgets', function () {
    $component = Livewire::actingAs($this->owner)->test('pages::dashboards.show', ['dashboard' => $this->dashboard]);

    foreach (['kev', 'products', 'vendors', 'stats'] as $type) {
        $component->call('newWidget')->set('wType', $type)->set('wDays', 30)->call('saveWidget')->assertHasNoErrors();
        expect($this->dashboard->widgets()->where('type', $type)->first()->config['days'])->toBe(30);
    }

    $component->call('newWidget')->set('wType', 'top')->set('wDays', 30)->call('saveWidget')->assertHasNoErrors();
    expect($this->dashboard->widgets()->where('type', 'top')->first()->config)->not->toHaveKey('days');

    $component->call('newWidget')->set('wType', 'kev')->set('wDays', 3)->call('saveWidget')->assertHasErrors('wDays');
});
