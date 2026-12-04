<?php

use App\Models\Cve;
use App\Models\CveProduct;
use App\Models\Feed;
use App\Models\User;
use App\Services\Watchlist\WatchlistMatcher;
use App\Support\ProductName;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->feed = Feed::factory()->create();
    $this->user->subscriptions()->create(['feed_id' => $this->feed->id]);

    // Cisco IOS and its look-alikes, as NVD lists them.
    $this->ios = Cve::create(['cve_id' => 'CVE-2026-0001']);
    CveProduct::record($this->ios->id, [['cisco', 'ios']], 'nvd');
    $this->iosXr = Cve::create(['cve_id' => 'CVE-2026-0002']);
    CveProduct::record($this->iosXr->id, [['cisco', 'ios xr']], 'nvd');
    $this->iosXe = Cve::create(['cve_id' => 'CVE-2026-0003']);
    CveProduct::record($this->iosXe->id, [['cisco', 'ios xe']], 'nvd');
});

function cpeStory(Feed $feed, string $title, Cve $cve)
{
    $entry = $feed->entries()->create(['guid' => $title, 'guid_hash' => sha1($title), 'title' => $title, 'published_at' => now()->subHour()]);
    $entry->cves()->attach($cve);

    return $entry;
}

it('reads CPEs in the forms people paste them', function () {
    expect(ProductName::cpe('cpe:2.3:a:citrix:netscaler_adc:13.1:*:*:*:*:*:*:*'))->toBe('citrix:netscaler_adc')
        ->and(ProductName::cpe('  CPE:2.3:o:Cisco:IOS_XE:*:*:*:*:*:*:*:*  '))->toBe('cisco:ios_xe')
        ->and(ProductName::cpe('cpe:/a:microsoft:exchange_server:2019'))->toBe('microsoft:exchange_server')
        ->and(ProductName::cpe('fortinet:fortios'))->toBe('fortinet:fortios')
        ->and(ProductName::cpe('palo alto networks:pan-os'))->toBe('palo_alto_networks:pan-os')
        ->and(ProductName::cpe('cpe:2.3:a:vendor\:with\:colons:product'))->toBeNull()
        ->and(ProductName::cpe('cpe:2.3:a:*:*:*'))->toBeNull()
        ->and(ProductName::cpe('just a name'))->toBeNull()
        ->and(ProductName::cpe('a:b:c'))->toBeNull();
});

it('matches look-alike product names by name, but only the picked product by CPE', function () {
    $byName = $this->user->watchlist()->create(['vendor' => 'Cisco', 'product' => 'IOS']);

    expect($byName->cveProducts()->distinct()->pluck('cve_id')->sort()->values()->all())
        ->toBe([$this->ios->id, $this->iosXr->id, $this->iosXe->id]);

    $byName->update(['cpes' => ['cisco:ios', 'cisco:ios_xe']]);

    expect($byName->fresh()->cveProducts()->distinct()->pluck('cve_id')->sort()->values()->all())
        ->toBe([$this->ios->id, $this->iosXe->id]);
});

it('matches renamed products through their old CPE, and still uses CISA KEV names', function () {
    // Ivanti Connect Secure used to be Pulse Connect Secure, by another vendor name.
    $old = Cve::create(['cve_id' => 'CVE-2019-11510']);
    CveProduct::record($old->id, [['pulsesecure', 'pulse connect secure']], 'nvd');
    $new = Cve::create(['cve_id' => 'CVE-2024-21887']);
    CveProduct::record($new->id, [['ivanti', 'connect secure']], 'nvd');
    $kev = Cve::create(['cve_id' => 'CVE-2025-0282', 'in_kev' => true]);
    CveProduct::record($kev->id, [['Ivanti', 'Connect Secure, Policy Secure, and ZTA Gateways']], 'kev');

    $item = $this->user->watchlist()->create([
        'vendor' => 'Ivanti', 'product' => 'Connect Secure', 'cpes' => ['ivanti:connect_secure', 'pulsesecure:pulse_connect_secure'],
    ]);

    $story = cpeStory($this->feed, 'Old VPN bug exploited again', $old);

    expect(app(WatchlistMatcher::class)->cveIdsFor($this->user)->sort()->values()->all())->toBe([$old->id, $new->id, $kev->id])
        ->and(app(WatchlistMatcher::class)->matchItem($item))->toBe(1)
        ->and($item->entries()->sole()->id)->toBe($story->id)
        ->and($item->entries()->sole()->pivot->reason)->toBe('cve');
});

it('stops CVE hits on look-alikes once CPEs are picked', function () {
    $item = $this->user->watchlist()->create(['vendor' => 'Cisco', 'product' => 'IOS', 'cpes' => ['cisco:ios']]);
    cpeStory($this->feed, 'Router bug', $this->iosXr);
    $hit = cpeStory($this->feed, 'Switch bug', $this->ios);

    app(WatchlistMatcher::class)->matchItem($item);

    expect($item->entries()->pluck('entries.id')->all())->toBe([$hit->id]);
});

it('picks CPEs in the edit dialog, from NVD’s products or typed in', function () {
    $item = $this->user->watchlist()->create(['vendor' => 'Cisco', 'product' => 'IOS']);
    cpeStory($this->feed, 'Router bug', $this->iosXr);

    $page = Livewire::test('pages::watchlist.index')
        ->call('edit', $item->id)
        ->assertSee('Exact NVD products (CPE)');

    expect($page->instance()->cpeSuggestions->pluck('cpe')->sort()->values()->all())->toBe(['cisco:ios', 'cisco:ios_xe', 'cisco:ios_xr']);

    $page->set('cpes', ['cisco:ios'])
        ->set('cpeInput', 'not a cpe')
        ->call('addCpe')
        ->assertHasErrors('cpeInput')
        ->set('cpeInput', 'cpe:2.3:o:cisco:ios_xe:17.9:*:*:*:*:*:*:*')
        ->call('addCpe')
        ->assertHasNoErrors()
        ->assertSet('cpes', ['cisco:ios', 'cisco:ios_xe'])
        ->assertSet('cpeInput', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('NVD products: 2 exact matches');

    expect($item->fresh()->cpes)->toBe(['cisco:ios', 'cisco:ios_xe'])
        // Re-matched with the CPEs: the IOS XR story no longer counts.
        ->and($item->entries()->count())->toBe(0);

    // A CPE NVD doesn't list (yet) still shows as picked.
    Livewire::test('pages::watchlist.index')
        ->call('edit', $item->id)
        ->set('cpeInput', 'cisco:ios_xr_future')
        ->call('addCpe')
        ->assertSee('cisco:ios_xr_future');
});

it('clears CPEs when picking again with nothing selected, and never shows them for the add form', function () {
    $item = $this->user->watchlist()->create(['vendor' => 'Cisco', 'product' => 'IOS', 'cpes' => ['cisco:ios']]);

    Livewire::test('pages::watchlist.index')
        ->set('vendor', 'Cisco')
        ->tap(fn ($page) => expect($page->instance()->cpeSuggestions)->toBeEmpty())
        ->call('edit', $item->id)
        ->assertSet('cpes', ['cisco:ios'])
        ->set('cpes', [])
        ->call('save')
        ->assertHasNoErrors();

    expect($item->fresh()->cpes)->toBeNull();
});
