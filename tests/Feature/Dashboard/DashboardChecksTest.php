<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Ranetrace\Laravel\Dashboard\Checks\ApiKeyCheck;
use Ranetrace\Laravel\Dashboard\Checks\CacheDriverCheck;
use Ranetrace\Laravel\Dashboard\Checks\Check;
use Ranetrace\Laravel\Dashboard\Checks\CheckLevel;
use Ranetrace\Laravel\Dashboard\Checks\CheckResult;
use Ranetrace\Laravel\Dashboard\Checks\DrainStalledCheck;
use Ranetrace\Laravel\Dashboard\DashboardData;
use Ranetrace\Laravel\Jobs\BaseRanetraceJob;
use Ranetrace\Laravel\Jobs\HandleErrorJob;
use Ranetrace\Laravel\Jobs\HandleEventJob;
use Ranetrace\Laravel\Jobs\HandleJavaScriptErrorJob;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Jobs\HandlePageVisitJob;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;

/**
 * Index the check results by their stable name for easy assertions.
 *
 * @return array<string, CheckResult>
 */
function runChecks(): array
{
    $data = app(DashboardData::class);
    $results = $data->runChecks($data->collectStatus());

    return collect($results)->keyBy(fn ($r) => $r->name)->all();
}

test('the default registry runs every seed check', function (): void {
    $checks = runChecks();

    expect(array_keys($checks))->toEqualCanonicalizing([
        'api_key', 'cache_driver', 'drain_stalled', 'buffer_capacity', 'queue_worker', 'internal_logging',
    ]);
});

test('api key check fails when the key is missing', function (): void {
    Config::set('ranetrace.key', null);

    expect(runChecks()['api_key']->level)->toBe(CheckLevel::Fail);
});

test('api key check says that nothing is captured or sent without the key', function (): void {
    Config::set('ranetrace.key', null);

    expect(runChecks()['api_key']->remediation)->toBe(
        'Set RANETRACE_KEY in the environment that reports to Ranetrace (on a server, in its .env). Without it, nothing is captured or sent. '
            .'This is the ingest key; the MCP tools use an OAuth connection, held by your MCP client.'
    );
});

test('api key check passes when the key is configured', function (): void {
    expect(runChecks()['api_key']->level)->toBe(CheckLevel::Pass); // TestCase sets a test key
});

test('cache driver check warns on a volatile driver outside production', function (): void {
    // The test environment is "testing"; array is volatile -> warn, not fail.
    expect(runChecks()['cache_driver']->level)->toBe(CheckLevel::Warn);
});

test('cache driver check fails on a volatile driver in production', function (): void {
    $this->app['env'] = 'production';

    expect(runChecks()['cache_driver']->level)->toBe(CheckLevel::Fail);
});

test('cache driver check warns on a custom-named store on the array driver outside production', function (): void {
    Config::set('cache.stores.fast', ['driver' => 'array']);
    Config::set('ranetrace.batch.cache_driver', 'fast');

    $result = runChecks()['cache_driver'];

    expect($result->level)->toBe(CheckLevel::Warn)
        ->and($result->title)->toBe('Volatile cache driver "fast" on the "array" driver');
});

test('cache driver check fails on a custom-named store on the array driver in production', function (): void {
    Config::set('cache.stores.fast', ['driver' => 'array']);
    Config::set('ranetrace.batch.cache_driver', 'fast');
    $this->app['env'] = 'production';

    $result = runChecks()['cache_driver'];

    expect($result->level)->toBe(CheckLevel::Fail)
        ->and($result->title)->toBe('Volatile cache driver "fast" on the "array" driver in production');
});

test('cache driver check passes a custom-named store on a durable driver', function (): void {
    Config::set('cache.stores.durable', ['driver' => 'file', 'path' => storage_path('framework/cache/data')]);
    Config::set('ranetrace.batch.cache_driver', 'durable');

    $result = runChecks()['cache_driver'];

    expect($result->level)->toBe(CheckLevel::Pass)
        ->and($result->title)->toBe('Cache driver "durable" on the "file" driver persists between requests');
});

test('cache driver check fails on a store that is not configured, in any environment', function (): void {
    $check = new CacheDriverCheck;
    $status = ['config' => ['cache_driver' => 'missing', 'cache_driver_is_app_default' => false]];

    $result = $check->run($status);

    expect($result->level)->toBe(CheckLevel::Fail)
        ->and($result->title)->toBe('Cache driver "missing" is not a configured cache store')
        ->and($result->remediation)->toContain('config/cache.php')
        ->not->toContain("\u{2014}");
});

test('drain stalled check fails when buffered items wait past the drain window with no drain', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    // Age the item past the stale window so it is genuinely overdue.
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();

    $result = runChecks()['drain_stalled'];

    // The page cannot read the schedule, so it sends the reader to the
    // command that can.
    expect($result->level)->toBe(CheckLevel::Fail)
        ->and($result->remediation)->toContain('`php artisan ranetrace:status`');
});

test('drain stalled check fails for features paused and not sending, pointing at the Pauses panel', function (): void {
    $check = new DrainStalledCheck;

    $result = $check->run(['drain' => ['stalled' => [], 'paused_stalled' => ['errors', 'logs']]]);

    expect($result->level)->toBe(CheckLevel::Fail)
        ->and($result->title)->toBe('Paused and not sending: errors, logs')
        ->and($result->remediation)->toBe('Buffered items have waited longer than one pause explains. The Pauses panel shows the reason for each feature.');
});

test('drain stalled check keeps the stalled title and adds the paused features when both lists hold features', function (): void {
    $check = new DrainStalledCheck;

    $result = $check->run(['drain' => ['stalled' => ['events'], 'paused_stalled' => ['errors']]]);

    expect($result->level)->toBe(CheckLevel::Fail)
        ->and($result->title)->toBe('Drain stalled for: events')
        ->and($result->remediation)->toBe('Buffered items are not being sent. Run `php artisan ranetrace:status` to see why: it reads your schedule, which this page cannot. Also paused and not sending: errors.');
});

test('drain stalled check keeps its stalled detail alone when no paused feature waits too long', function (): void {
    $result = (new DrainStalledCheck)->run(['drain' => ['stalled' => ['events'], 'paused_stalled' => []]]);

    expect($result->remediation)->toBe('Buffered items are not being sent. Run `php artisan ranetrace:status` to see why: it reads your schedule, which this page cannot.');
});

test('drain stalled check passes when neither list holds a feature, or the status has no paused list', function (array $drain): void {
    expect((new DrainStalledCheck)->run(['drain' => $drain])->level)->toBe(CheckLevel::Pass);
})->with([
    'both lists empty' => [['stalled' => [], 'paused_stalled' => []]],
    'no paused list' => [['stalled' => []]],
]);

test('drain stalled check fails through the real status for a paused feature its pause no longer excuses', function (): void {
    $this->freezeTime();
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    app(RanetracePauseManager::class)->setFeaturePause('events', 900, 'network');

    $result = runChecks()['drain_stalled'];

    expect($result->level)->toBe(CheckLevel::Fail)
        ->and($result->title)->toBe('Paused and not sending: events');
});

test('drain stalled check passes for a freshly buffered item awaiting its first drain', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    // A just-buffered item is waiting for the next ranetrace:work run, not
    // stalled, even though no successful drain has been recorded yet.
    expect(runChecks()['drain_stalled']->level)->toBe(CheckLevel::Pass);
});

test('buffer capacity check flags an active overflow as a failure', function (): void {
    Cache::store('array')->put('ranetrace:buffer:events:overflow', true, 60);

    expect(runChecks()['buffer_capacity']->level)->toBe(CheckLevel::Fail);
});

test('buffer capacity check warns about a buffer near either of its limits', function (Closure $fill): void {
    $fill();

    $result = runChecks()['buffer_capacity'];

    expect($result->level)->toBe(CheckLevel::Warn)
        ->and($result->title)->toBe('Buffers near capacity: events');
})->with([
    'items' => [fillTheEventsBufferNearCapacity(...)],
    'bytes' => [fillTheEventsBufferNearItsByteLimit(...)],
]);

test('queue worker check warns when a non-default queue is configured', function (): void {
    Config::set('ranetrace.batch.queue_name', 'ranetrace');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Warn);
});

test('queue worker check passes when no queue name is configured', function (): void {
    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);
});

test('queue worker check passes when a set queue name is the connection default queue', function (): void {
    Config::set('queue.default', 'database');
    Config::set('queue.connections.database.queue', 'jobs');
    Config::set('ranetrace.batch.queue_name', 'jobs');
    Config::set('ranetrace.errors.queue_name', 'jobs');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);
});

test('queue worker check warns about a queue literally named default on a connection whose default queue is another', function (): void {
    Config::set('queue.default', 'database');
    Config::set('queue.connections.database.queue', 'jobs');
    Config::set('ranetrace.events.queue_name', 'default');

    $result = runChecks()['queue_worker'];

    expect($result->level)->toBe(CheckLevel::Warn)
        ->and($result->title)->toContain('default');
});

test('queue worker check judges a queue name against the default connection, not another connection', function (): void {
    Config::set('queue.default', 'redis');
    Config::set('queue.connections.redis.queue', 'high');
    Config::set('queue.connections.database.queue', 'jobs');
    Config::set('ranetrace.batch.queue_name', 'jobs');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Warn);
});

test('queue worker check names a non-default queue on the default connection without a connection', function (): void {
    Config::set('ranetrace.batch.queue_name', 'ranetrace');

    $result = runChecks()['queue_worker'];

    expect($result->level)->toBe(CheckLevel::Warn)
        ->and($result->title)->toBe('Non-default queue(s): ranetrace')
        ->and($result->remediation)->toBe('Make sure a worker processes these queues, e.g. `queue:work --queue=ranetrace`.');
});

test('queue worker check passes a queue name equal to the default queue of the connection the job is routed to', function (): void {
    useTwoQueueConnections();
    Config::set('ranetrace.events.queue_name', 'high');
    Queue::route(HandleEventJob::class, connection: 'redis');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);
})->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('queue worker check warns about the default connection\'s queue on a job routed to a connection whose default queue is another', function (): void {
    useTwoQueueConnections();
    Config::set('ranetrace.events.queue_name', 'jobs');
    Queue::route(HandleEventJob::class, connection: 'redis');

    $result = runChecks()['queue_worker'];

    expect($result->level)->toBe(CheckLevel::Warn)
        ->and($result->title)->toBe('Non-default queue(s): jobs on redis')
        ->and($result->remediation)->toBe('Make sure a worker processes these queues, e.g. `queue:work redis --queue=jobs`.');
})->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('queue worker check warns about a queue a route names when the feature names none', function (): void {
    useTwoQueueConnections();
    Queue::route(HandleEventJob::class, 'ranetrace');

    $result = runChecks()['queue_worker'];

    expect($result->level)->toBe(CheckLevel::Warn)
        ->and($result->title)->toBe('Non-default queue(s): ranetrace')
        ->and($result->remediation)->toBe('Make sure a worker processes these queues, e.g. `queue:work --queue=ranetrace`.');
})->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('queue worker check passes a job routed to another connection with no queue named', function (): void {
    useTwoQueueConnections();
    Queue::route(HandleEventJob::class, connection: 'redis');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);
})->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('queue worker check lets a feature queue name win over the queue a route names', function (): void {
    useTwoQueueConnections();
    Config::set('ranetrace.events.queue_name', 'jobs');
    Queue::route(HandleEventJob::class, 'ranetrace');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);
})->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('queue worker check follows a route registered on a parent class or an interface of the jobs', function (string $routedClass): void {
    useTwoQueueConnections();
    Queue::route($routedClass, 'high', 'redis');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);

    Queue::route($routedClass, 'ranetrace', 'redis');

    $result = runChecks()['queue_worker'];

    expect($result->level)->toBe(CheckLevel::Warn)
        ->and($result->title)->toBe('Non-default queue(s): ranetrace on redis');
})->with([
    'parent class' => [BaseRanetraceJob::class],
    'interface' => [ShouldQueue::class],
])->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('queue worker check reads each feature queue name for the job that feature dispatches', function (string $routedJob, string $configPath): void {
    useTwoQueueConnections();
    Config::set("{$configPath}.queue_name", 'high');
    Queue::route($routedJob, connection: 'redis');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);
})->with([
    'batch' => [SendBatchToRanetraceJob::class, 'ranetrace.batch'],
    'errors' => [HandleErrorJob::class, 'ranetrace.errors'],
    'events' => [HandleEventJob::class, 'ranetrace.events'],
    'logging' => [HandleLogJob::class, 'ranetrace.logging'],
    'javascript errors' => [HandleJavaScriptErrorJob::class, 'ranetrace.javascript_errors'],
    'website analytics' => [HandlePageVisitJob::class, 'ranetrace.website_analytics'],
])->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('queue worker check groups the queues to drain by connection', function (): void {
    useTwoQueueConnections();
    Config::set('ranetrace.batch.queue_name', 'ranetrace');
    Config::set('ranetrace.events.queue_name', 'ranetrace');
    Queue::route(HandleEventJob::class, connection: 'redis');

    $result = runChecks()['queue_worker'];

    expect($result->title)->toBe('Non-default queue(s): ranetrace, ranetrace on redis')
        ->and($result->remediation)->toBe('Make sure a worker processes these queues, e.g. `queue:work --queue=ranetrace` and `queue:work redis --queue=ranetrace`.');
})->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('queue worker check passes a queue name forwarded to the connection default queue', function (): void {
    useTwoQueueConnections();
    Config::set('ranetrace.events.queue_name', 'ranetrace');
    Queue::forward('ranetrace', 'jobs');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);
})->skip(withoutQueueForwards(...), QUEUE_FORWARDS_SKIP_REASON);

test('queue worker check follows a queue name forwarded to another connection', function (): void {
    useTwoQueueConnections();
    Config::set('ranetrace.events.queue_name', 'ranetrace');
    Queue::forward('ranetrace', 'high', 'redis');

    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);
})->skip(withoutQueueForwards(...), QUEUE_FORWARDS_SKIP_REASON);

test('queue worker check judges the default connection when queue routes are not bound', function (): void {
    useTwoQueueConnections();
    app()->offsetUnset('queue.routes');

    Config::set('ranetrace.events.queue_name', 'jobs');
    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Pass);

    Config::set('ranetrace.events.queue_name', 'high');
    expect(runChecks()['queue_worker']->level)->toBe(CheckLevel::Warn);
});

test('internal logging check warns when internal logging is disabled', function (): void {
    Config::set('ranetrace.internal_logging.enabled', false);

    expect(runChecks()['internal_logging']->level)->toBe(CheckLevel::Warn);
});

test('a check that throws is skipped, never breaking the set', function (): void {
    Config::set('ranetrace.dashboard.checks', [
        ThrowingCheck::class,
        ApiKeyCheck::class,
    ]);

    $data = app(DashboardData::class);
    $results = $data->runChecks($data->collectStatus());

    // The throwing check is dropped; the healthy one survives.
    expect($results)->toHaveCount(1)
        ->and($results[0]->name)->toBe('api_key');
});

test('the volatile cache driver advice speaks in two sentences, with no em-dash', function (): void {
    // The house writing rule keeps the dash out of anything the package says,
    // and this remediation line is rendered verbatim on the dashboard.
    $remediation = runChecks()['cache_driver']->remediation;

    expect($remediation)
        ->toBe('Fine locally, but buffers/pauses will not survive in production. Use a durable store there.')
        ->not->toContain("\u{2014}");
});

class ThrowingCheck implements Check
{
    public function run(array $status): CheckResult
    {
        throw new RuntimeException('boom');
    }
}

test('api key check fails on a key of nothing but whitespace', function (): void {
    Config::set('ranetrace.key', '   ');

    expect(runChecks()['api_key']->level)->toBe(CheckLevel::Fail);
});

test('api key check only warns about a missing key while Ranetrace is disabled', function (): void {
    Config::set('ranetrace.enabled', false);
    Config::set('ranetrace.key', null);

    $check = runChecks()['api_key'];

    expect($check->level)->toBe(CheckLevel::Warn)
        ->and($check->remediation)->toContain('Ranetrace is disabled')
        ->and($check->remediation)->toContain('RANETRACE_KEY');
});

test('the api key check fails exactly when the missing key makes the installation unhealthy', function (bool $enabled, ?string $key): void {
    Config::set('ranetrace.enabled', $enabled);
    Config::set('ranetrace.key', $key);

    $data = app(DashboardData::class);
    $status = $data->collectStatus();
    $check = collect($data->runChecks($status))->firstWhere('name', 'api_key');

    expect($check->level === CheckLevel::Fail)->toBe(! $status['healthy']);
})->with([
    'enabled with a key' => [true, 'ingest-key'],
    'enabled without a key' => [true, null],
    'disabled with a key' => [false, 'ingest-key'],
    'disabled without a key' => [false, null],
]);
