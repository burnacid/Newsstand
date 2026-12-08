<?php

use App\Models\Dashboard;
use App\Models\Feed;
use App\Models\Setting;
use App\Models\User;
use App\Services\Maintenance\BackupSchema;
use App\Services\Maintenance\DatabaseBackup;
use App\Services\Maintenance\DatabaseRestore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

// Backups are written to a temporary folder and restored into a separate, temporary SQLite database
// ("restore_test"), never into the test database or a real one.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/newsstand-backup-test-'.uniqid();
    File::ensureDirectoryExists($this->dir);
    $this->target = $this->dir.'/restore-test.sqlite';
    touch($this->target);

    config(['database.connections.restore_test' => [
        'driver' => 'sqlite', 'database' => $this->target, 'prefix' => '', 'foreign_key_constraints' => true,
    ]]);
});

afterEach(function () {
    DB::purge('restore_test');
    File::deleteDirectory($this->dir);
});

function sampleData(): array
{
    $user = User::factory()->create(['name' => 'Ada']);
    $other = User::factory()->create();
    $feed = Feed::factory()->create(['title' => 'Krebs on Security']);
    $folder = $user->folders()->create(['name' => 'Security', 'position' => 0]);
    $user->subscriptions()->create(['feed_id' => $feed->id, 'folder_id' => $folder->id]);
    $entry = $feed->entries()->create(['guid' => 'a', 'guid_hash' => sha1('a'), 'title' => 'Zero-day in FortiOS', 'published_at' => now()]);
    $user->entryStates()->attach($entry->id, ['starred_at' => now()]);

    // users.default_dashboard_id → dashboards and dashboards.owner_id → users point at each other.
    $dashboard = Dashboard::query()->forceCreate(['owner_id' => $user->id, 'name' => 'Morning']);
    $user->forceFill(['default_dashboard_id' => $dashboard->id])->save();

    Setting::set('registration', 'closed');

    return compact('user', 'other', 'feed', 'entry', 'dashboard');
}

it('orders tables so foreign keys hold, deferring a column where tables point at each other', function () {
    $plan = BackupSchema::for()->plan();

    expect($plan['order'])->not->toContain('migrations')->not->toContain('sessions')
        ->and(array_search('users', $plan['order']))->toBeLessThan(array_search('subscriptions', $plan['order']))
        ->and(array_search('feeds', $plan['order']))->toBeLessThan(array_search('entries', $plan['order']))
        ->and(array_search('entries', $plan['order']))->toBeLessThan(array_search('entry_user', $plan['order']))
        // One side of users ↔ dashboards waits until both tables are back.
        ->and(array_intersect(collect($plan['deferred'])->flatten()->all(), ['default_dashboard_id', 'owner_id']))->not->toBeEmpty();
});

it('backs up and restores every row into an empty database', function () {
    $data = sampleData();

    $backup = app(DatabaseBackup::class)->write($this->dir);
    expect($backup['path'])->toEndWith('.ndjson.gz')
        ->and($backup['counts']['users'])->toBe(2)
        ->and(Setting::get('backup.last')['rows'])->toBe($backup['rows']);

    $restore = app(DatabaseRestore::class);
    $header = $restore->header($backup['path']);
    expect($header['version'])->toBe(config('newsstand.version'))
        ->and($restore->problems($header, 'restore_test'))->toBe([]);

    $counts = $restore->restore($backup['path'], 'restore_test');
    expect($counts)->toBe($backup['counts']);

    $target = DB::connection('restore_test');
    expect($target->table('users')->where('id', $data['user']->id)->value('default_dashboard_id'))->toBe($data['dashboard']->id)
        ->and($target->table('dashboards')->where('id', $data['dashboard']->id)->value('owner_id'))->toBe($data['user']->id)
        ->and($target->table('entry_user')->where('entry_id', $data['entry']->id)->whereNotNull('starred_at')->count())->toBe(1)
        ->and($target->table('settings')->where('key', 'registration')->value('value'))->toBe('"closed"')
        ->and($target->table('migrations')->count())->toBe(DB::table('migrations')->count());

    // New rows don't collide with restored ids.
    $id = $target->table('feeds')->insertGetId(['url' => 'https://new.example.com/feed', 'url_hash' => sha1('x'), 'created_at' => now(), 'updated_at' => now()]);
    expect($id)->toBeGreaterThan($data['feed']->id);
});

it('refuses a database that already has data', function () {
    sampleData();
    $backup = app(DatabaseBackup::class)->write($this->dir);
    $restore = app(DatabaseRestore::class);

    $restore->restore($backup['path'], 'restore_test');

    $problems = $restore->problems($restore->header($backup['path']), 'restore_test');
    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toContain('isn’t empty')
        ->and(fn () => $restore->restore($backup['path'], 'restore_test'))->toThrow(RuntimeException::class, 'isn’t empty');
});

it('refuses a backup from a newer Newsstand', function () {
    $backup = app(DatabaseBackup::class)->write($this->dir);
    $restore = app(DatabaseRestore::class);

    $header = $restore->header($backup['path']);
    $header['migrations'][] = '2099_01_01_000000_from_the_future';
    $header['version'] = '9.0.0';

    expect($restore->problems($header, 'restore_test')[0])->toContain('made by a newer Newsstand (9.0.0)');
});

it('restores nothing from an incomplete file', function () {
    sampleData();
    $backup = app(DatabaseBackup::class)->write($this->dir);

    // Drop the end marker, as if the copy was cut short.
    $lines = gzfile($backup['path']);
    array_pop($lines);
    $cut = $this->dir.'/cut.ndjson.gz';
    file_put_contents($cut, gzencode(implode('', $lines)));

    expect(fn () => app(DatabaseRestore::class)->restore($cut, 'restore_test'))->toThrow(RuntimeException::class, 'incomplete');
    expect(DB::connection('restore_test')->table('users')->count())->toBe(0);
});

it('restores a backup from an older Newsstand, leaving newer migrations to run afterwards', function () {
    sampleData();
    $backup = app(DatabaseBackup::class)->write($this->dir);

    // Pretend the backup predates the migration that added feeds.kind.
    $lines = gzfile($backup['path']);
    $header = json_decode($lines[0], true);
    $header['migrations'] = array_values(array_diff($header['migrations'], ['2026_12_04_000003_add_kind_to_feeds']));
    $lines[0] = json_encode($header)."\n";
    $old = $this->dir.'/old.ndjson.gz';
    file_put_contents($old, gzencode(implode('', $lines)));

    app(DatabaseRestore::class)->restore($old, 'restore_test');

    $target = DB::connection('restore_test');
    expect($target->getSchemaBuilder()->hasColumn('feeds', 'kind'))->toBeFalse()
        ->and($target->table('feeds')->count())->toBe(1);

    $this->artisan('migrate', ['--database' => 'restore_test', '--force' => true])->assertSuccessful();
    expect($target->getSchemaBuilder()->hasColumn('feeds', 'kind'))->toBeTrue();
});

it('rejects files that are not backups', function () {
    $file = $this->dir.'/notes.gz';
    file_put_contents($file, gzencode("hello\n"));

    expect(fn () => app(DatabaseRestore::class)->header($file))->toThrow(RuntimeException::class, 'not a Newsstand backup');
});

it('keeps the newest backups when pruning', function () {
    foreach (['2026-12-01-023000', '2026-12-02-023000', '2026-12-03-023000'] as $stamp) {
        touch("{$this->dir}/newsstand-{$stamp}.ndjson.gz");
    }
    touch("{$this->dir}/something-else.txt");

    $deleted = DatabaseBackup::prune(2, $this->dir);

    expect(array_map('basename', $deleted))->toBe(['newsstand-2026-12-01-023000.ndjson.gz'])
        ->and(File::exists("{$this->dir}/something-else.txt"))->toBeTrue();
});

it('backs up from the command line and shows it on the health page', function () {
    $this->artisan('newsstand:backup', ['path' => $this->dir])
        ->expectsOutputToContain('Backed up')
        ->assertSuccessful();

    expect(File::glob($this->dir.'/newsstand-*.ndjson.gz'))->toHaveCount(1);

    $page = Livewire::actingAs(User::factory()->admin()->create())->test('pages::admin.health')
        ->assertSee('Backups');

    // The backup is a second old if the clock ticked over in between.
    expect($page->html())->toMatch('/last [01] seconds? ago/');
});

it('won’t restore over data without --wipe', function () {
    sampleData();
    $backup = app(DatabaseBackup::class)->write($this->dir);

    // The test database has rows: the command stops before touching anything.
    $this->artisan('newsstand:restore', ['file' => $backup['path'], '--force' => true])
        ->expectsOutputToContain('isn’t empty')
        ->assertFailed();

    expect(User::count())->toBe(2);
});
