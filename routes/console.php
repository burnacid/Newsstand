<?php

use App\Actions\Users\CreateUser;
use App\Jobs\EnrichCve;
use App\Jobs\FetchFeed;
use App\Jobs\FlushAlerts;
use App\Jobs\ProcessEntrySignals;
use App\Jobs\ScanArticleForCves;
use App\Mail\DailyDigest;
use App\Models\Alert;
use App\Models\Cve;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Setting;
use App\Models\User;
use App\Services\Alerts\PushService;
use App\Services\Digest\DigestBuilder;
use App\Services\Feeds\FeedRefresher;
use App\Services\Maintenance\BackupSchema;
use App\Services\Maintenance\DatabaseBackup;
use App\Services\Maintenance\DatabaseRestore;
use App\Services\Maintenance\DatabaseStats;
use App\Services\Maintenance\EntryPruner;
use App\Services\Security\ArticleScanner;
use App\Services\Security\EpssSync;
use App\Services\Security\KevSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Minishlink\WebPush\VAPID;

Artisan::command('push:keys', function () {
    if (! PushService::supported()) {
        $this->error('PHP’s OpenSSL cannot create the keys (on Windows, set OPENSSL_CONF to PHP’s extras/ssl/openssl.cnf).');

        return 1;
    }

    $keys = VAPID::createVapidKeys();
    $this->line('Add these to .env to pin the push notification keys (devices must turn push on again after a change):');
    $this->newLine();
    $this->line('NEWSSTAND_PUSH_PUBLIC_KEY='.$keys['publicKey']);
    $this->line('NEWSSTAND_PUSH_PRIVATE_KEY='.$keys['privateKey']);

    return 0;
})->purpose('Print a new key pair for push notifications');

Artisan::command('feeds:dispatch-due', function () {
    $feeds = Feed::due()->limit(config('newsstand.fetch.batch_size'))->get();

    $feeds->each(fn (Feed $feed) => FetchFeed::dispatch($feed));

    // A lease: with a queue backlog the fetch may not run within the minute, and the
    // feed must not be queued again meanwhile. The fetch sets the real next time;
    // if the job gets lost, the feed comes up again after the lease.
    Feed::whereKey($feeds->modelKeys())->update(['next_fetch_at' => now()->addMinutes(15)]);

    $this->info("Dispatched {$feeds->count()} feed(s).");
})->purpose('Queue a fetch for every feed that is due');

Artisan::command('feeds:refresh {feed? : Feed ID} {--all : Refresh every subscribed feed}', function (FeedRefresher $refresher) {
    $query = Feed::query()->whereHas('subscriptions');

    if ($id = $this->argument('feed')) {
        $query->whereKey($id);
    } elseif (! $this->option('all')) {
        $query->due();
    }

    foreach ($query->get() as $feed) {
        $new = $refresher->refresh($feed);
        $status = $feed->last_error ? "<error>{$feed->last_error}</error>" : "<info>{$new} new</info>";
        $this->line("#{$feed->id} {$feed->displayTitle()}: {$status}");
    }
})->purpose('Fetch feeds synchronously (due feeds by default)');

Artisan::command('entries:prune', function (EntryPruner $pruner) {
    $result = $pruner->prune();

    $this->info("Pruned {$result['deleted']} entries older than {$result['days']} days and {$result['clusters']} empty story groups; kept {$result['kept']} that someone starred, saved, tagged or annotated.");
})->purpose('Delete old entries that nobody starred, saved, tagged or annotated');

Artisan::command('newsstand:backup {path? : File or folder to write to (default: storage/app/backups)} {--keep= : Then keep only this many backups in storage/app/backups}', function (DatabaseBackup $backup) {
    $result = $backup->write(is_string($path = $this->argument('path')) ? $path : null);
    $this->info('Backed up '.number_format($result['rows']).' rows from '.count($result['counts']).' tables to '.$result['path'].' ('.Number::fileSize($result['bytes'], 1).').');

    if (($keep = $this->option('keep')) !== null) {
        $deleted = DatabaseBackup::prune((int) $keep);
        if ($deleted !== []) {
            $this->line('Deleted '.count($deleted).' older backup(s).');
        }
    }

    $this->comment('Keep APP_KEY with your backups: without it, push keys and two-factor secrets in the backup can’t be read.');

    return 0;
})->purpose('Back up the database to one compressed file (any supported database can restore it)');

Artisan::command('newsstand:restore {file : A file made by newsstand:backup} {--wipe : Drop every table in the database first} {--force : Don’t ask for confirmation}', function (DatabaseRestore $restore) {
    $file = $this->argument('file');
    if (! is_string($file)) {
        return 1;
    }

    try {
        $header = $restore->header($file);
    } catch (RuntimeException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    $database = DB::connection()->getDatabaseName();
    $this->line("Backup from Newsstand {$header['version']} ({$header['driver']}), made ".Carbon::parse($header['created_at'])->toDayDateTimeString().'.');
    $this->line('Restore into: '.DB::getDriverName()." database {$database}".($this->option('wipe') ? ', after dropping every table in it.' : '.'));

    if ($header['key_check'] !== BackupSchema::keyCheck()) {
        $this->warn('This server’s APP_KEY differs from the one the backup was made with: encrypted settings (push keys) and two-factor secrets won’t be readable. Set the original APP_KEY first if you have it.');
    }

    if (! $this->option('force') && ! $this->confirm('Continue?')) {
        return 1;
    }

    if ($this->option('wipe')) {
        Schema::dropAllTables();
        $this->line('Dropped every table.');
    }

    if ($problems = $restore->problems($header)) {
        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return 1;
    }

    try {
        $counts = $restore->restore($file, progress: fn (string $table, int $rows) => $this->line("  {$table}: ".number_format($rows)));
    } catch (Throwable $e) {
        $this->error('Restore failed, nothing was restored: '.$e->getMessage());

        return 1;
    }

    $this->info('Restored '.number_format(array_sum($counts)).' rows.');

    // A backup from an older Newsstand: bring the schema (and data migrations) up to this version.
    $this->call('migrate', ['--force' => true]);

    return 0;
})->purpose('Restore a newsstand:backup file into an empty database');

Artisan::command('storage:snapshot', function (DatabaseStats $stats) {
    $snapshot = $stats->snapshot();
    $size = $snapshot->database_bytes === null ? 'unknown size' : Number::fileSize($snapshot->database_bytes, 1);

    $this->info("Database: {$size}, {$snapshot->entries} stories.");
})->purpose('Record the database size for the growth chart under Administration → Health');

Artisan::command('security:sync-kev', function (KevSync $kev) {
    $result = $kev->sync();
    Setting::set('kev.last_synced_at', now()->toIso8601String());
    $this->info("KEV catalog: {$result['total']} known exploited vulnerabilities ({$result['new']} new).");
})->purpose('Import CISA\'s Known Exploited Vulnerabilities catalog');

Artisan::command('security:sync-epss {--all : Check every CVE now, also those checked today}', function (EpssSync $epss) {
    $result = $epss->sync(all: (bool) $this->option('all'));
    Setting::set('epss.last_synced_at', now()->toIso8601String());
    $this->info("EPSS: checked {$result['checked']} CVE(s), {$result['scored']} scored by FIRST, {$result['raised']} went up.");
})->purpose('Fetch EPSS exploit-likelihood scores from FIRST for CVEs not checked today');

Artisan::command('security:enrich {--all : Re-check every CVE mentioned in the last 30 days, now}', function () {
    $cves = Cve::query()
        ->whereHas('entries', fn ($q) => $q->where('published_at', '>=', now()->subDays(30)))
        ->when(! $this->option('all'), fn ($q) => $q->where(fn ($q) => $q
            // New CVEs often have no score yet; NVD adds one within days. Check daily.
            ->where(fn ($q) => $q->whereNull('cvss_score')
                ->where(fn ($q) => $q->whereNull('nvd_checked_at')->orWhere('nvd_checked_at', '<', now()->subHours(20))))
            // Affected-product data (for watchlists) often arrives later. Check weekly.
            ->orWhere(fn ($q) => $q->whereDoesntHave('products', fn ($q) => $q->where('source', 'nvd'))
                ->where(fn ($q) => $q->whereNull('nvd_checked_at')->orWhere('nvd_checked_at', '<', now()->subWeek())))))
        ->get();

    $cves->each(fn (Cve $cve) => EnrichCve::dispatch($cve));
    $this->info("Queued {$cves->count()} CVE lookup(s).");
})->purpose('Queue NVD lookups for CVEs without a score or product data');

Artisan::command('scheduler:check {--minutes=3 : How old the last run may be}', function () {
    $last = Setting::get('scheduler.last_run_at');
    $at = is_string($last) ? Carbon::parse($last) : null;

    if ($at === null || $at->lessThan(now()->subMinutes((int) $this->option('minutes')))) {
        $this->error('The scheduler has not run recently'.($at ? " (last run {$at->diffForHumans()})." : '.'));

        return 1;
    }

    $this->info("The scheduler last ran {$at->diffForHumans()}.");

    return 0;
})->purpose('Exit with an error when the scheduler has not run in the last few minutes (container health check)');

Artisan::command('alerts:retry-pending', function () {
    // A worker crash or timeout can leave alerts pending with no flush queued.
    $channels = Alert::where('status', 'pending')
        ->where('created_at', '<', now()->subMinutes(15))
        ->distinct()
        ->pluck('alert_channel_id');

    $channels->each(fn (int $id) => FlushAlerts::dispatch($id));
    $this->info("Queued delivery for {$channels->count()} channel(s) with stuck alerts.");
})->purpose('Queue delivery again for alerts that have been pending too long');

Artisan::command('signals:process{--days=7 : How far back}', function () {
    $ids = Entry::where('signals_processed', false)->where('published_at', '>=', now()->subDays((int) $this->option('days')))->pluck('id');

    $ids->chunk(200)->each(fn ($chunk) => ProcessEntrySignals::dispatch($chunk->values()->all()));
    $this->info("Queued {$ids->count()} stories for CVE extraction, clustering and rules.");
})->purpose('Find CVEs, group stories and run rules for stories not processed yet');

Artisan::command('newsstand:user {email} {--name= : Display name} {--password= : Leave empty to generate one} {--admin : Make them an administrator}', function (CreateUser $create) {
    $email = $this->argument('email');
    $name = $this->option('name');
    $given = $this->option('password');

    try {
        [$user, $password] = $create->handle(
            is_string($email) ? $email : '',
            is_string($name) ? $name : null,
            is_string($given) ? $given : null,
            (bool) $this->option('admin'),
        );
    } catch (InvalidArgumentException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    $this->info("Created {$user->name} <{$user->email}>".($user->isAdmin() ? ' (admin)' : '').'.');
    if (! $given) {
        $this->line("Password: {$password}");
        $this->comment('Ask them to change it under Settings → Security.');
    }

    return 0;
})->purpose('Create a user (for when registration is closed)');

Artisan::command('newsstand:admin {email} {--revoke : Remove admin rights instead}', function () {
    $email = is_string($arg = $this->argument('email')) ? Str::lower(trim($arg)) : '';
    $user = User::whereRaw('lower(email) = ?', [$email])->first();

    if (! $user) {
        $this->error("No user with {$email}.");

        return 1;
    }

    if ($this->option('revoke') && $user->isAdmin() && User::activeAdminCount() <= 1) {
        $this->error('That is the last administrator. Make someone else admin first.');

        return 1;
    }

    $user->forceFill(['is_admin' => ! $this->option('revoke')])->save();
    $this->info($user->isAdmin() ? "{$user->name} is now an administrator." : "{$user->name} is no longer an administrator.");

    return 0;
})->purpose('Grant or revoke administrator rights');

Artisan::command('digest:send {--user= : Only this user (email)} {--force : Ignore the hour and the once-a-day limit}', function (DigestBuilder $builder) {
    $users = User::query()
        ->whereNotNull('email_verified_at')
        ->when($email = $this->option('user'), fn ($q) => $q->where('email', $email))
        ->when(! $this->option('force'), fn ($q) => $q
            ->where('digest_enabled', true)
            ->where('digest_hour', now()->hour)
            ->where(fn ($q) => $q->whereNull('digest_sent_on')->orWhere('digest_sent_on', '<', now()->toDateString())))
        ->get();

    $sent = 0;
    foreach ($users as $user) {
        if ($digest = $builder->for($user)) {
            Mail::to($user)->queue(new DailyDigest($user, $digest));
            $sent++;
        }

        $user->forceFill(['digest_sent_on' => now()->toDateString()])->save();
    }

    $this->info("Queued {$sent} digest(s) for {$users->count()} user(s).");
})->purpose('Send daily digests that are due this hour');

Artisan::command('signals:scan-articles {--days=7 : How far back}', function () {
    $entries = Entry::with('feed')
        ->where('article_scanned', false)
        ->whereNotNull('url')
        ->where('published_at', '>=', now()->subDays((int) $this->option('days')))
        ->get()
        ->filter(fn (Entry $entry) => ArticleScanner::shouldScan($entry));

    $entries->each(fn (Entry $entry) => ScanArticleForCves::dispatch($entry));
    $this->info("Queued {$entries->count()} teaser stories to scan for CVEs.");
})->purpose('Fetch articles of teaser-only stories once to find the CVEs they mention');

Schedule::command('feeds:dispatch-due')->everyMinute()->withoutOverlapping();
// Heartbeat for Admin → Health: shows whether the scheduler is running.
Schedule::call(fn () => Setting::set('scheduler.last_run_at', now()->toIso8601String()))->everyMinute()->name('scheduler-heartbeat');
Schedule::command('digest:send')->hourlyAt(0);
Schedule::command('security:sync-kev')->dailyAt('06:15');
Schedule::command('security:enrich')->hourly();
Schedule::command('security:sync-epss')->hourlyAt(40)->withoutOverlapping();
Schedule::command('entries:prune')->dailyAt('03:30');
Schedule::command('storage:snapshot')->dailyAt('04:00');
Schedule::command('newsstand:backup', ['--keep' => config('newsstand.backup.keep')])->dailyAt('02:30')
    ->when(fn () => config('newsstand.backup.daily'))->withoutOverlapping();
// Safety nets: stories whose processing job failed, alerts left pending by a crash.
Schedule::command('signals:process', ['--days' => 2])->hourlyAt(20)->withoutOverlapping();
Schedule::command('alerts:retry-pending')->everyFifteenMinutes()->withoutOverlapping();
// Housekeeping: expired team invite links, failed jobs older than 30 days.
Schedule::command('model:prune')->dailyAt('03:45');
Schedule::command('queue:prune-failed', ['--hours' => 24 * 30])->dailyAt('03:50');
Schedule::command('horizon:snapshot')->everyFiveMinutes()->when(fn () => config('queue.default') === 'redis');
