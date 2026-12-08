<?php

use App\Jobs\EvaluateRules;
use App\Models\Cve;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Rule;
use App\Models\Setting;
use App\Models\User;
use App\Services\Reader\TopStories;
use App\Services\Rules\RuleEvaluator;
use App\Services\Security\EpssSync;
use App\Services\Security\NvdClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/** FIRST's API answer for these CVE => score pairs. */
function epssResponse(array $scores): array
{
    return [
        'status' => 'OK', 'status-code' => 200, 'total' => count($scores), 'offset' => 0, 'limit' => 100,
        'data' => collect($scores)->map(fn ($score, $id) => [
            'cve' => $id, 'epss' => sprintf('%.9f', $score), 'percentile' => sprintf('%.9f', min(1, $score + 0.4)), 'date' => '2026-12-04',
        ])->values()->all(),
    ];
}

function epssStory(Feed $feed, string $title, array $attrs = []): Entry
{
    return $feed->entries()->create([
        'guid' => $title, 'guid_hash' => sha1($feed->id.$title), 'title' => $title, 'published_at' => now()->subHour(), ...$attrs,
    ]);
}

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->feed = Feed::factory()->create(['title' => 'BleepingComputer']);
    $this->user->subscriptions()->create(['feed_id' => $this->feed->id]);
});

// --- Fetching ---

it('stores EPSS scores from FIRST, 100 CVEs per request', function () {
    Http::fake(['api.first.org/*' => function (Request $request) {
        $ids = explode(',', $request->data()['cve']);

        // Every CVE but one is known to FIRST.
        return Http::response(epssResponse(collect($ids)->reject(fn ($id) => $id === 'CVE-2026-0001')->mapWithKeys(fn ($id) => [$id => 0.01])->all()));
    }]);

    foreach (range(1, 150) as $n) {
        Cve::create(['cve_id' => sprintf('CVE-2026-%04d', $n)]);
    }

    $result = app(EpssSync::class)->sync();

    expect($result)->toBe(['checked' => 150, 'scored' => 149, 'raised' => 149])
        ->and(Http::recorded())->toHaveCount(2);

    $cve = Cve::where('cve_id', 'CVE-2026-0002')->first();
    expect($cve->epss_score)->toBe(0.01)
        ->and($cve->epss_percentile)->toBe(0.41)
        ->and($cve->epss_date->toDateString())->toBe('2026-12-04')
        ->and($cve->epss_checked_at)->not->toBeNull();

    // Unknown to FIRST: checked, no score, and not asked again today.
    $unknown = Cve::where('cve_id', 'CVE-2026-0001')->first();
    expect($unknown->epss_score)->toBeNull()->and($unknown->epss_checked_at)->not->toBeNull()
        ->and(app(EpssSync::class)->sync()['checked'])->toBe(0);

    $this->travel(21)->hours();
    expect(app(EpssSync::class)->sync()['checked'])->toBe(150);
});

it('runs from the command line', function () {
    Http::fake(['api.first.org/*' => Http::response(epssResponse(['CVE-2024-3400' => 0.97]))]);
    Cve::create(['cve_id' => 'CVE-2024-3400']);

    $this->artisan('security:sync-epss')->expectsOutputToContain('checked 1 CVE(s), 1 scored')->assertSuccessful();

    expect(Cve::sole()->epss_score)->toBe(0.97)
        ->and(Setting::get('epss.last_synced_at'))->not->toBeNull();

    // --all checks again right away.
    $this->artisan('security:sync-epss', ['--all' => true])->expectsOutputToContain('checked 1 CVE(s)')->assertSuccessful();
});

it('ignores malformed rows from FIRST', function () {
    Http::fake(['api.first.org/*' => Http::response(['data' => [
        ['cve' => 'CVE-2024-3400', 'epss' => 'lots'],
        ['cve' => 'CVE-2024-3401', 'epss' => '7', 'percentile' => '0.5', 'date' => 'yesterday'],
        'nonsense',
    ]])]);
    Cve::create(['cve_id' => 'CVE-2024-3400']);
    Cve::create(['cve_id' => 'CVE-2024-3401']);

    app(EpssSync::class)->sync();

    expect(Cve::where('cve_id', 'CVE-2024-3400')->value('epss_score'))->toBeNull()
        ->and(Cve::where('cve_id', 'CVE-2024-3401')->first()->only('epss_score', 'epss_date'))->toBe(['epss_score' => 1.0, 'epss_date' => null]);
});

it('re-runs EPSS rules for recent stories when a score goes up', function () {
    Queue::fake();
    $cve = Cve::create(['cve_id' => 'CVE-2024-3400', 'epss_score' => 0.02]);
    $recent = epssStory($this->feed, 'PAN-OS bug');
    $recent->cves()->attach($cve);
    epssStory($this->feed, 'Old PAN-OS story', ['published_at' => now()->subMonth()])->cves()->attach($cve);

    $score = 0.4;
    Http::fake(['api.first.org/*' => function () use (&$score) {
        return Http::response(epssResponse(['CVE-2024-3400' => $score]));
    }]);

    // Nobody has an EPSS rule: nothing to re-run.
    app(EpssSync::class)->sync();
    Queue::assertNotPushed(EvaluateRules::class);

    // Same score again: nothing new can match.
    $this->user->rules()->create(['name' => 'Likely', 'match' => 'all', 'conditions' => [['type' => 'epss', 'value' => 10]], 'actions' => ['star' => true]]);
    app(EpssSync::class)->sync(all: true);
    Queue::assertNotPushed(EvaluateRules::class);

    $score = 0.6;
    app(EpssSync::class)->sync(all: true);

    Queue::assertPushed(EvaluateRules::class, fn (EvaluateRules $job) => $job->entryIds === [$recent->id]);
});

it('formats EPSS as a percentage', function () {
    expect(Cve::formatEpss(null))->toBeNull()
        ->and(Cve::formatEpss(0.0004))->toBe('<0.1%')
        ->and(Cve::formatEpss(0.05))->toBe('5%')
        ->and(Cve::formatEpss(0.12345))->toBe('12.3%')
        ->and(Cve::formatEpss(0.99999))->toBe('>99.9%')
        ->and(Cve::formatEpss(0.9994))->toBe('99.9%');
});

// --- Using the score ---

it('matches an "EPSS at least" rule condition', function () {
    $entry = epssStory($this->feed, 'Exploit published');
    $entry->cves()->attach(Cve::create(['cve_id' => 'CVE-2024-3400', 'epss_score' => 0.29]));
    $entry->load('cves', 'cluster');

    $rule = fn ($value) => new Rule(['match' => 'all', 'conditions' => [['type' => 'epss', 'value' => $value]], 'actions' => ['star' => true]]);
    $evaluator = app(RuleEvaluator::class);

    // 0.29 × 100 is 28.999… in floating point; it still counts as 29%.
    expect($evaluator->matches($rule(29), $entry, null))->toBeTrue()
        ->and($evaluator->matches($rule(10), $entry, null))->toBeTrue()
        ->and($evaluator->matches($rule(30), $entry, null))->toBeFalse()
        ->and((new Rule(['conditions' => [['type' => 'epss', 'value' => 10]]]))->dependsOnSignals())->toBeTrue();
});

it('edits EPSS rules and offers an EPSS preset', function () {
    Livewire::test('pages::rules.index')
        ->call('useTemplate', 'likely')
        ->assertSee('Likely to be exploited (EPSS 10%+)')
        ->assertSee('EPSS ≥ 10%');

    expect($this->user->rules()->sole()->conditions)->toBe([['type' => 'epss', 'value' => 10]]);

    Livewire::test('pages::rules.index')
        ->call('create')
        ->set('name', 'Too likely')
        ->set('star', true)
        ->set('conditions.0.type', 'epss')
        ->assertSet('conditions.0.value', 10)
        ->set('conditions.0.value', 150)
        ->call('save')
        ->assertHasErrors('conditions.0.value')
        ->set('conditions.0.value', '2.5')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->user->rules()->where('name', 'Too likely')->sole()->conditions)->toBe([['type' => 'epss', 'value' => 2.5]]);
});

it('ranks stories about likely-exploited CVEs higher', function () {
    $plain = epssStory($this->feed, 'Bug fixed');
    $plain->cves()->attach(Cve::create(['cve_id' => 'CVE-2026-1000', 'cvss_score' => 7.5, 'epss_score' => 0.001]));
    $likely = epssStory($this->feed, 'Bug with public exploit');
    $likely->cves()->attach(Cve::create(['cve_id' => 'CVE-2026-2000', 'cvss_score' => 7.5, 'epss_score' => 0.62]));

    $top = app(TopStories::class)->for($this->user);

    expect($top->pluck('title')->all())->toBe(['Bug with public exploit', 'Bug fixed'])
        ->and($top->first()->top_score)->toBeGreaterThan($top->last()->top_score);
});

it('shows EPSS in the reader, the Vulnerabilities page and on the CVE page', function () {
    $likely = Cve::create(['cve_id' => 'CVE-2026-2000', 'cvss_score' => 7.5, 'severity' => 'high', 'epss_score' => 0.3456, 'epss_percentile' => 0.98]);
    $unlikely = Cve::create(['cve_id' => 'CVE-2026-1000', 'cvss_score' => 9.8, 'severity' => 'critical', 'epss_score' => 0.004]);
    epssStory($this->feed, 'Bug with public exploit')->cves()->attach($likely);
    epssStory($this->feed, 'Bug fixed')->cves()->attach($unlikely);

    Livewire::test('pages::reader.index')
        ->assertSeeHtml('data-test="epss-badge"')
        ->assertSee('EPSS 34.6%');

    Livewire::test('pages::security.index')
        ->assertSee('EPSS 34.6%')
        ->assertSee('EPSS 0.4%')
        ->set('filter', 'likely')
        ->assertSee('CVE-2026-2000')
        ->assertDontSee('CVE-2026-1000');

    $this->get(route('security.cve', 'CVE-2026-2000'))
        ->assertOk()
        ->assertSee('Likely to be exploited')
        ->assertSee('chance of exploitation in the next 30 days')
        ->assertSee('higher than 98% of CVEs');
});

it('does not repeat EPSS in lists when CISA already lists the CVE as exploited', function () {
    $cve = Cve::create(['cve_id' => 'CVE-2024-3400', 'in_kev' => true, 'epss_score' => 0.97]);
    epssStory($this->feed, 'PAN-OS zero-day')->cves()->attach($cve);

    Livewire::test('pages::reader.index')->assertSee('Exploited')->assertDontSeeHtml('data-test="epss-badge"');
});

// --- Timeline ---

it('records when NVD first scored a CVE', function () {
    Http::fake(['services.nvd.nist.gov/*' => Http::response(file_get_contents(base_path('tests/Fixtures/security/nvd-CVE-2024-3400.json')))]);
    $cve = Cve::create(['cve_id' => 'CVE-2024-3400']);

    app(NvdClient::class)->enrich($cve);
    $first = $cve->fresh()->scored_at;
    expect($first)->not->toBeNull();

    $this->travel(2)->days();
    app(NvdClient::class)->enrich($cve->fresh());
    expect($cve->fresh()->scored_at->equalTo($first))->toBeTrue();
});

it('shows a timeline on the CVE page, oldest first', function () {
    $this->freezeTime();
    $cve = Cve::create([
        'cve_id' => 'CVE-2026-3400', 'cvss_score' => 10.0, 'severity' => 'critical',
        'published_at' => now()->subDays(10), 'scored_at' => now()->subDays(8),
        'in_kev' => true, 'kev_added_on' => now()->subDays(7)->toDateString(), 'kev_due_on' => now()->addDays(14)->toDateString(),
    ]);

    $advisories = Feed::factory()->create(['title' => 'Palo Alto Networks advisories', 'kind' => Feed::KIND_ADVISORY]);
    $this->user->subscriptions()->create(['feed_id' => $advisories->id]);
    epssStory($advisories, 'PAN-OS: OS command injection', ['published_at' => now()->subDays(9)])->cves()->attach($cve);
    epssStory($this->feed, 'Zero-day in PAN-OS firewalls', ['published_at' => now()->subDays(9)->addHours(3)])->cves()->attach($cve);
    epssStory($this->feed, 'Later coverage', ['published_at' => now()->subDays(2)])->cves()->attach($cve);
    epssStory(Feed::factory()->create(), 'Earlier story in a feed you do not read', ['published_at' => now()->subDays(10)])->cves()->attach($cve);

    $timeline = Livewire::test('pages::security.cve', ['cveId' => 'CVE-2026-3400'])->instance()->timeline;

    expect($timeline->pluck('key')->all())->toBe(['published', 'advisory', 'story', 'scored', 'kev', 'due'])
        ->and($timeline->firstWhere('key', 'story')['detail'])->toBe('Zero-day in PAN-OS firewalls')
        ->and($timeline->firstWhere('key', 'kev')['detail'])->toBe('3 days after it was published')
        ->and($timeline->firstWhere('key', 'due')['future'])->toBeTrue();

    $this->get(route('security.cve', 'CVE-2026-3400'))
        ->assertOk()
        ->assertSeeHtml('data-test="cve-timeline"')
        ->assertSee('Advisory from Palo Alto Networks advisories')
        ->assertSee('First in your feeds: BleepingComputer')
        ->assertSee('Scored by NVD: Critical 10.0')
        ->assertSee('upcoming')
        ->assertDontSee('Earlier story in a feed you do not read');
});
