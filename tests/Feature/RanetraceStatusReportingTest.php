<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Ranetrace\Laravel\Services\RanetraceApiClient;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\WorkerMarks;
use Ranetrace\Laravel\Support\WorkerSchedule;
use Ranetrace\Php\Http\Heartbeat;

/*
 * What `ranetrace:status` says about the scheduler, the queue worker and the
 * key. The evidence is made the way an application makes it: the scheduler's
 * own event, the real command and the real job, with the queue faked so that
 * a test decides whether a worker runs.
 */
beforeEach(function (): void {
    $this->freezeTime();
    $this->travelTo('2026-12-22 12:00:10');

    Bus::fake([SendHeartbeatToRanetraceJob::class, SendBatchToRanetraceJob::class]);

    // Not the array driver: that one forgets between processes, which the
    // status says instead of the reason under test.
    Cache::extend('ranetrace-shared', fn () => Cache::repository(new ArrayStore));
    Config::set('cache.stores.shared', ['driver' => 'ranetrace-shared']);
    Config::set('ranetrace.batch.cache_driver', 'shared');

    Config::set('queue.default', 'database');
    Config::set('ranetrace.key', 'reporting-test-key');

    reportingApiAnswers();
});

/**
 * Fake the API: every heartbeat is accepted, and the key check gets $status,
 * with the header every answer of the real API carries unless $isFromApi is
 * false.
 *
 * @param  array<string, string>  $headers
 */
function reportingApiAnswers(int $status = 200, bool $isFromApi = true, array $headers = []): void
{
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake(fn (Request $request) => str_ends_with($request->url(), Heartbeat::PATH)
        ? Http::response(['success' => true])
        : Http::response('', $status, $headers + ($isFromApi ? ['Ranetrace-API-Version' => '1.0'] : [])));
}

function scheduleTheReportingWorker(): Event
{
    return app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->runInBackground();
}

/**
 * Let the scheduler start `ranetrace:work` once a minute for $minutes, and
 * once more at the end.
 */
function runReportingScheduler(Event $event, int $minutes = 0, bool $withWorker = false): void
{
    for ($minute = 0; $minute <= $minutes; $minute++) {
        if ($minute > 0) {
            test()->travel(1)->minutes();
        }

        event(new ScheduledTaskStarting($event));
        test()->artisan('ranetrace:work')->run();

        if ($withWorker) {
            runReportingHeartbeat();
        }
    }
}

function runReportingHeartbeat(): void
{
    (new SendHeartbeatToRanetraceJob)->handle(app(RanetraceApiClient::class));
}

/**
 * The state of each part, and the causes.
 *
 * @return array{scheduler: string, queue_worker: string, key: string, causes: list<string>}
 */
function reportingStates(): array
{
    $reporting = statusJson()['reporting'];

    return [
        'scheduler' => $reporting['scheduler']['state'],
        'queue_worker' => $reporting['queue_worker']['state'],
        'key' => $reporting['key']['state'],
        'causes' => $reporting['causes'],
    ];
}

/**
 * The last line of the text output, which is the answer.
 */
function reportingLastLine(string $output): string
{
    $lines = explode("\n", mb_trim($output));

    return end($lines);
}

test('an application that reports ends with all three fine', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 7, withWorker: true);

    $output = statusOutput();

    expect($output)->toContain("Reporting\n─────────────────────────────────────────────────────────────\n✓ Scheduler: started ranetrace:work just now\n✓ Queue worker: ran a Ranetrace job just now\n✓ Key: accepted by https://api.ranetrace.com/v1\n")
        ->not->toContain('→')
        ->and(reportingLastLine($output))->toBe('All three are fine: the scheduler, the queue worker and the key.')
        ->and(statusJson()['reporting'])->toMatchArray([
            'answer' => 'All three are fine: the scheduler, the queue worker and the key.',
            'causes' => [],
            'unknown' => [],
        ]);
});

test('the --json output carries the evidence of each part', function (): void {
    runReportingScheduler(scheduleTheReportingWorker());
    $queuedAt = now()->getTimestamp();
    $this->travel(30)->seconds();

    $reporting = statusJson()['reporting'];

    expect($reporting['scheduler'])->toBe([
        'state' => 'ok',
        'detail' => 'started ranetrace:work 30s ago',
        'advice' => null,
        'last_started' => $queuedAt,
        'last_run' => $queuedAt,
    ])
        ->and($reporting['queue_worker'])->toBe([
            'state' => 'unknown',
            'detail' => 'the first job was queued 30s ago and has not run yet',
            'advice' => 'Run this command again in a few minutes',
            'last_run' => null,
            'waiting_since' => $queuedAt,
        ])
        ->and($reporting['key'])->toBe([
            'state' => 'ok',
            'detail' => 'accepted by https://api.ranetrace.com/v1',
            'advice' => null,
            'result' => 'accepted',
        ]);
});

// --- the scheduler ---

test('Laravel\'s own scheduler leaves the mark, and only for ranetrace:work', function (string $command, bool $isRecorded): void {
    app(Schedule::class)->exec($command)->everyMinute();

    $this->artisan('schedule:run')->run();

    expect(WorkerMarks::read()['scheduler_started'])->toBe($isRecorded ? now()->getTimestamp() : null);
})->with([
    'the worker' => ['true # ranetrace:work', true],
    'another command' => ['true # ranetrace:work-other', false],
]);

test('a scheduler that stopped is the cause, and the queue worker behind it can\'t be told', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), withWorker: true);
    $this->travel(20)->minutes();

    $output = statusOutput();

    expect(reportingStates())->toBe(['scheduler' => 'fail', 'queue_worker' => 'unknown', 'key' => 'ok', 'causes' => ['scheduler']])
        ->and($output)->toContain("✗ Scheduler: the scheduler last started ranetrace:work 20m 0s ago\n  → Check that the server's cron runs php artisan schedule:run every minute\n")
        ->and(reportingLastLine($output))->toBe('The cause is the scheduler. Can\'t tell about the queue worker yet: nothing was queued for it since ranetrace:work last ran, 20m 0s ago.');
});

test('a run by hand does not make a stopped scheduler look alive', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), withWorker: true);
    $this->travel(20)->minutes();

    $this->artisan('ranetrace:work')->run();
    runReportingHeartbeat();

    expect(reportingStates())->toBe(['scheduler' => 'fail', 'queue_worker' => 'ok', 'key' => 'ok', 'causes' => ['scheduler']]);
});

test('a scheduler held back by the overlap lock names the lock', function (): void {
    $event = scheduleTheReportingWorker();
    runReportingScheduler($event, withWorker: true);
    $event->mutex->create($event);
    $this->travel(20)->minutes();
    $event->mutex->create($event);

    expect(statusJson()['reporting']['scheduler'])->toMatchArray([
        'state' => 'fail',
        'advice' => 'Its overlap lock is still held, which skips every run. Release it with php artisan schedule:clear-cache',
    ]);
});

test('a schedule line with a condition of its own can\'t be told, and is no reason to blame cron', function (string $method, array $arguments): void {
    $event = scheduleTheReportingWorker()->{$method}(...$arguments);
    runReportingScheduler($event, withWorker: true);
    $this->travel(20)->minutes();

    $reporting = statusJson()['reporting'];

    expect($reporting['scheduler'])->toMatchArray([
        'state' => 'unknown',
        'detail' => 'the scheduler last started ranetrace:work 20m 0s ago, and a condition on its schedule line may hold it back',
        'advice' => 'Check that condition in the schedule. If it lets ranetrace:work run now, check that the server\'s cron runs php artisan schedule:run every minute',
    ])
        ->and($reporting['queue_worker'])->toMatchArray([
            'state' => 'unknown',
            'advice' => 'Run this command again once ranetrace:work has run',
        ])
        ->and($reporting['causes'])->toBe([])
        ->and($reporting['answer'])->toStartWith('No cause found so far. Can\'t tell about the scheduler yet: ');
})->with([
    'when' => ['when', [false]],
    'skip' => ['skip', [true]],
    'between' => ['between', ['01:00', '02:00']],
    'unlessBetween' => ['unlessBetween', ['11:00', '14:00']],
]);

test('the condition of a schedule line is never run', function (): void {
    $runs = 0;
    $condition = function () use (&$runs): bool {
        $runs++;

        return false;
    };
    $event = scheduleTheReportingWorker()->when($condition)->skip($condition);
    runReportingScheduler($event, withWorker: true);
    $this->travel(20)->minutes();

    statusOutput();

    expect($runs)->toBe(0);
});

test('a conditional worker that never ran is told to wait for its condition', function (): void {
    scheduleTheReportingWorker()->when(false);

    $reporting = statusJson()['reporting'];
    $advice = 'Run this command again once the condition on its schedule line lets ranetrace:work run. ';

    expect($reporting['scheduler'])->toMatchArray([
        'state' => 'unknown',
        'detail' => 'the scheduler has not started ranetrace:work yet, as far as this package recorded, and a condition on its schedule line may hold it back',
    ])
        ->and($reporting['scheduler']['advice'])->toStartWith($advice)
        ->and($reporting['queue_worker']['advice'])->toStartWith($advice);
});

test('an overlap lock set on a group and on the line itself is no condition', function (): void {
    app(Schedule::class)->withoutOverlapping(5)->group(function () use (&$event): void {
        $event = scheduleTheReportingWorker();
    });
    runReportingScheduler($event, withWorker: true);
    $this->travel(20)->minutes();

    expect(reportingStates()['causes'])->toBe(['scheduler']);
});

test('a held overlap lock is named on a line with a condition too', function (): void {
    $event = scheduleTheReportingWorker()->when(true);
    runReportingScheduler($event, withWorker: true);
    $this->travel(20)->minutes();
    $event->mutex->create($event);

    expect(statusJson()['reporting']['scheduler'])->toMatchArray([
        'state' => 'fail',
        'advice' => 'Its overlap lock is still held, which skips every run. Release it with php artisan schedule:clear-cache',
    ]);
});

test('beside a line with a condition, a line without one is still held to its due times', function (int $minutesAfterRun, string $state): void {
    $this->travelTo('2026-12-22 12:30:05');
    scheduleTheReportingWorker()->when(false);
    runReportingScheduler(app(Schedule::class)->command('ranetrace:work')->everyThirtyMinutes(), withWorker: true);

    $this->travel($minutesAfterRun)->minutes();

    expect(reportingStates()['scheduler'])->toBe($state);
})->with([
    'before its next run is due' => [20, 'unknown'],
    'after it missed one' => [40, 'fail'],
]);

test('maintenance mode is named on a line with a condition too', function (): void {
    // In the array cache, so the shared Testbench skeleton gets no down file.
    Config::set('app.maintenance', ['driver' => 'cache', 'store' => 'array']);
    runReportingScheduler(scheduleTheReportingWorker()->when(true), withWorker: true);
    $this->travel(20)->minutes();
    $this->artisan('down')->run();

    expect(statusJson()['reporting']['scheduler']['detail'])->toContain('the application is in maintenance mode');
});

test('a scheduled command that is started but never gets to run is a scheduler failure of its own', function (): void {
    $event = scheduleTheReportingWorker();
    runReportingScheduler($event, withWorker: true);
    $this->travel(20)->minutes();
    event(new ScheduledTaskStarting($event));

    expect(statusJson()['reporting']['scheduler'])->toMatchArray([
        'state' => 'fail',
        'detail' => 'the scheduler starts ranetrace:work, but it last ran 20m 0s ago',
    ]);
});

test('a first start with no run recorded yet is no failure', function (): void {
    event(new ScheduledTaskStarting(scheduleTheReportingWorker()));

    expect(reportingStates()['scheduler'])->toBe('unknown');
});

test('a schedule that runs the worker every half hour is judged by its own due times', function (int $minutesAfterRun, string $scheduler, string $worker): void {
    $this->travelTo('2026-12-22 12:30:05');
    $event = app(Schedule::class)->command('ranetrace:work')->everyThirtyMinutes();
    runReportingScheduler($event, withWorker: true);

    $this->travel($minutesAfterRun)->minutes();

    expect(reportingStates())->toMatchArray(['scheduler' => $scheduler, 'queue_worker' => $worker]);
})->with([
    'between two runs' => [25, 'ok', 'ok'],
    'just after the next one was due' => [32, 'ok', 'ok'],
    'after a missed run' => [40, 'fail', 'unknown'],
]);

test('due times follow the timezone of the schedule entry', function (): void {
    // 09:00 in New York is 14:00 UTC, so at 13:00 UTC nothing was missed.
    $event = app(Schedule::class)->command('ranetrace:work')->dailyAt('09:00')->timezone('America/New_York');
    $this->travelTo('2026-12-21 14:00:05');
    runReportingScheduler($event);

    $this->travelTo('2026-12-22 13:00:00');
    $before = reportingStates()['scheduler'];

    $this->travelTo('2026-12-22 14:10:00');

    expect($before)->toBe('ok')
        ->and(reportingStates()['scheduler'])->toBe('fail');
});

test('a worker that is not in the schedule is the cause, with the line to add', function (): void {
    $scheduler = statusJson()['reporting']['scheduler'];

    expect($scheduler['state'])->toBe('fail')
        ->and($scheduler['advice'])->toContain(WorkerSchedule::DOCUMENTED_LINE);
});

test('a worker that is not in the schedule but ran lately can\'t be told', function (): void {
    $this->artisan('ranetrace:work')->run();
    $this->travel(2)->minutes();

    expect(reportingStates()['scheduler'])->toBe('unknown');
});

test('a schedule limited to another environment names this one', function (): void {
    scheduleTheReportingWorker()->environments('production');

    expect(statusJson()['reporting']['scheduler'])->toMatchArray([
        'state' => 'fail',
        'detail' => 'the schedule does not run ranetrace:work in the testing environment',
    ]);
});

test('a paused scheduler is the cause, with the command that resumes it', function (bool $runsWhenPaused, ?string $detail): void {
    $event = scheduleTheReportingWorker();
    if ($runsWhenPaused) {
        $event->evenWhenPaused();
    }
    runReportingScheduler($event, withWorker: true);
    $this->artisan('schedule:pause')->run();

    expect(statusJson()['reporting']['scheduler']['detail'])->toBe($detail);
})->with([
    'an ordinary entry' => [false, 'the scheduler is paused'],
    'an entry that runs when paused' => [true, 'started ranetrace:work just now'],
])->skip(! property_exists(Schedule::class, 'pausable'), 'This Laravel version cannot pause its schedule.');

test('an application where ranetrace:work never ran can\'t be told yet, with the reason', function (): void {
    scheduleTheReportingWorker();

    $output = statusOutput();

    expect(reportingStates())->toBe(['scheduler' => 'unknown', 'queue_worker' => 'unknown', 'key' => 'ok', 'causes' => []])
        ->and($output)->toContain('? Scheduler: the scheduler has not started ranetrace:work yet')
        ->toContain('schedule:run every minute')
        ->not->toContain('→')
        ->and(reportingLastLine($output))->toStartWith('No cause found so far. Can\'t tell about the scheduler yet: the scheduler has not started ranetrace:work yet');
});

test('the array cache store is named as the reason nothing is recorded', function (): void {
    Config::set('ranetrace.batch.cache_driver', 'array');
    scheduleTheReportingWorker();

    expect(statusJson()['reporting']['scheduler']['detail'])->toBe('nothing can be recorded in the array cache store, which forgets everything when a process ends');
});

// --- the queue worker ---

test('a queue worker that stopped is the cause, while the scheduler still runs', function (): void {
    $event = scheduleTheReportingWorker();
    runReportingScheduler($event, withWorker: true);
    runReportingScheduler($event, minutes: 20);

    $output = statusOutput();

    // The first heartbeat no worker ran was queued at the fifth minute, and
    // the later ones do not move that moment.
    expect(reportingStates())->toBe(['scheduler' => 'ok', 'queue_worker' => 'fail', 'key' => 'ok', 'causes' => ['queue_worker']])
        ->and($output)->toContain("✗ Queue worker: a job has waited 15m 0s and no worker ran it\n  → Check that php artisan queue:work or Horizon runs, and that it listens on this queue: the connection's default queue\n")
        ->and(reportingLastLine($output))->toBe('The cause is the queue worker.');
});

test('a queue worker that never ran is the cause once the first job has waited', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 11);

    expect(reportingStates()['causes'])->toBe(['queue_worker']);
});

test('a job that waits a few minutes can\'t be told from a busy queue', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 5);

    expect(statusJson()['reporting']['queue_worker'])->toMatchArray([
        'state' => 'unknown',
        'detail' => 'a job has waited 5m 0s, so the queue is busy or no worker runs',
    ]);
});

test('a queue that is only behind is no failure while batches still go out', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 20);
    Cache::store('shared')->forever(SendBatchToRanetraceJob::LAST_BATCH_PREFIX.'events', now()->subMinute()->getTimestamp());

    expect(statusJson()['reporting']['queue_worker'])->toMatchArray([
        'state' => 'ok',
        'detail' => 'sent a batch 1m 0s ago, but it is behind: a job has waited 20m 0s',
    ]);
});

test('a worker that comes back clears the wait with its first job', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 20);
    runReportingHeartbeat();

    expect(reportingStates()['queue_worker'])->toBe('ok')
        ->and(statusJson()['reporting']['queue_worker']['waiting_since'])->toBeNull();
});

test('a worker that runs is fine when the API does not answer its heartbeat', function (): void {
    $event = scheduleTheReportingWorker();
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    runReportingScheduler($event, minutes: 6, withWorker: true);

    expect(reportingStates())->toBe(['scheduler' => 'ok', 'queue_worker' => 'ok', 'key' => 'unknown', 'causes' => []]);
});

test('a worker started before the update counts by the heartbeats the API accepted', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 20);
    Cache::store('shared')->forever(SendHeartbeatToRanetraceJob::LAST_SENT_KEY, now()->getTimestamp());

    expect(reportingStates()['queue_worker'])->toBe('ok');
});

test('a connection that runs jobs itself needs no worker', function (string $connection): void {
    Config::set('queue.default', $connection);
    Config::set("queue.connections.{$connection}", ['driver' => 'sync']);

    expect(statusJson()['reporting']['queue_worker'])->toMatchArray([
        'state' => 'ok',
        'detail' => "none needed, the {$connection} queue connection runs jobs itself",
    ]);
})->with(['sync', 'inline']);

test('the advice names the queue the jobs land on', function (): void {
    Config::set('ranetrace.batch.queue_name', 'ranetrace');
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 11);

    expect(statusJson()['reporting']['queue_worker']['advice'])->toEndWith('listens on this queue: ranetrace');
});

test('the advice names the connection a queue route sends the jobs to', function (): void {
    useTwoQueueConnections();
    Queue::route(SendBatchToRanetraceJob::class, 'ranetrace', 'redis');
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 11);

    expect(statusJson()['reporting']['queue_worker']['advice'])->toEndWith('listens on this queue: ranetrace on redis');
})->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('a heartbeat that could not be queued points at the internal log', function (): void {
    $event = scheduleTheReportingWorker();
    runReportingScheduler($event, withWorker: true);
    $this->travel(20)->minutes();
    Cache::store('shared')->forever(SendHeartbeatToRanetraceJob::DISPATCH_CLAIM_KEY, 1);
    event(new ScheduledTaskStarting($event));
    $this->artisan('ranetrace:work')->run();

    expect(statusJson()['reporting']['queue_worker'])->toMatchArray([
        'state' => 'unknown',
        'detail' => 'ranetrace:work runs, but no job of it was queued lately',
    ]);
});

// --- the key ---

test('a refused key is the cause', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), withWorker: true);
    reportingApiAnswers(401);

    $output = statusOutput();

    expect(reportingStates())->toBe(['scheduler' => 'ok', 'queue_worker' => 'ok', 'key' => 'fail', 'causes' => ['key']])
        ->and($output)->toContain('✗ Key: https://api.ranetrace.com/v1 refused it')
        ->not->toContain('reporting-test-key')
        ->and(reportingLastLine($output))->toBe('The cause is the key.');
});

test('a missing key is the cause, and nothing is asked', function (): void {
    Config::set('ranetrace.key', null);
    runReportingScheduler(scheduleTheReportingWorker());

    expect(reportingStates())->toBe(['scheduler' => 'ok', 'queue_worker' => 'unknown', 'key' => 'fail', 'causes' => ['key']])
        ->and(statusJson()['reporting']['key']['result'])->toBe('missing');
    Http::assertNothingSent();
});

test('an answer that says nothing about the key is told apart from a refusal', function (int $status, bool $isFromApi, array $headers, string $result, string $detail): void {
    reportingApiAnswers($status, $isFromApi, $headers);

    expect(statusJson()['reporting']['key'])->toMatchArray([
        'state' => 'unknown',
        'result' => $result,
        'detail' => $detail,
    ]);
})->with([
    'throttled' => [429, true, ['Retry-After' => '42'], 'throttled', 'https://api.ranetrace.com/v1 was asked too often to answer, which says nothing about the key'],
    'a server error' => [500, true, [], 'unexpected', 'https://api.ranetrace.com/v1 answered 500, which says nothing about the key'],
    'a login page in between' => [200, false, [], 'unexpected', 'https://api.ranetrace.com/v1 answered 200, which says nothing about the key'],
    'a proxy that wants its own password' => [401, false, [], 'unexpected', 'https://api.ranetrace.com/v1 answered 401, which says nothing about the key'],
]);

test('a throttled key check says when to try again', function (array $headers, string $advice): void {
    reportingApiAnswers(429, headers: $headers);

    expect(statusJson()['reporting']['key']['advice'])->toBe($advice);
})->with([
    'with a number of seconds' => [['Retry-After' => '42'], 'Run this command again in 42s'],
    'with a date' => [['Retry-After' => 'Tue, 22 Dec 2026 12:01:00 GMT'], 'Run this command again in a minute'],
    'without the header' => [[], 'Run this command again in a minute'],
]);

test('an API that can\'t be reached leaves the key unknown and the rest of the output in place', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), withWorker: true);
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to api.ranetrace.com port 443 for https://api.ranetrace.com/v1/data-center-ranges'));

    $output = statusOutput();

    expect($output)->toContain('Overall status: healthy')
        ->toContain('✓ Scheduler:')
        ->toContain('? Key: could not reach https://api.ranetrace.com/v1: Failed to connect to api.ranetrace.com port 443')
        ->and(reportingLastLine($output))->toBe('This server can\'t reach Ranetrace right now, so nothing arrives. Can\'t tell about the key yet: could not reach https://api.ranetrace.com/v1: Failed to connect to api.ranetrace.com port 443.')
        ->and(reportingStates()['causes'])->toBe([]);
});

test('a key the HTTP client refuses to send is not printed with the reason', function (): void {
    Config::set('ranetrace.key', "reporting-test-key\nsecond-line");
    Http::swap(new Illuminate\Http\Client\Factory);

    $output = statusOutput().statusOutput(['--json' => true]);

    expect($output)->toContain('could not reach')
        ->not->toContain('reporting-test-key')
        ->not->toContain('second-line');
});

test('the key check is one request that stores nothing', function (): void {
    statusOutput();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD'
        && $request->url() === 'https://api.ranetrace.com/v1'.DataCenterRanges::PATH
        && $request->body() === ''
        && $request->hasHeader('Authorization', 'Bearer reporting-test-key'));
});

test('a key accepted here while no heartbeat of the worker is points at a worker with an older key', function (): void {
    $event = scheduleTheReportingWorker();
    runReportingScheduler($event);
    WorkerMarks::record(WorkerMarks::HEARTBEAT_RAN_KEY);
    $this->travel(30)->seconds();

    $key = statusJson()['reporting']['key'];

    expect($key['state'])->toBe('unknown')
        ->and($key['result'])->toBe('accepted')
        ->and($key['advice'])->toContain('php artisan queue:restart');
});

test('a heartbeat that is still on its way is not held against the key', function (): void {
    runReportingScheduler(scheduleTheReportingWorker());
    WorkerMarks::record(WorkerMarks::HEARTBEAT_RAN_KEY);

    expect(reportingStates()['key'])->toBe('ok');
});

// --- the application as a whole ---

test('a switched off package asks the API nothing and says that is why', function (): void {
    Config::set('ranetrace.enabled', false);
    runReportingScheduler(scheduleTheReportingWorker());

    expect(reportingLastLine(statusOutput()))->toBe('Ranetrace is switched off here, so nothing new is captured. Items already buffered are still sent.')
        ->and(statusJson()['reporting']['key']['result'])->toBe('not_checked')
        ->and(statusJson()['reporting']['queue_worker']['detail'])->toBe('no heartbeat is queued for it while Ranetrace is switched off')
        ->and(reportingStates()['causes'])->toBe([]);
    Http::assertNothingSent();
});

test('a global pause is part of the answer', function (): void {
    runReportingScheduler(scheduleTheReportingWorker(), withWorker: true);
    app(RanetracePauseManager::class)->setGlobalPause(900, '401');

    expect(reportingLastLine(statusOutput()))->toStartWith('All three are fine')
        ->toContain('everything is paused (reason: 401)')
        ->toContain('php artisan ranetrace:pause-clear --global');
});

test('maintenance mode is no failure of the scheduler or the queue worker', function (): void {
    // In the array cache, so the shared Testbench skeleton gets no down file.
    Config::set('app.maintenance', ['driver' => 'cache', 'store' => 'array']);
    runReportingScheduler(scheduleTheReportingWorker(), minutes: 1);
    $this->travel(20)->minutes();
    $this->artisan('down')->run();

    $reporting = statusJson()['reporting'];

    expect($reporting['causes'])->toBe([])
        ->and($reporting['scheduler']['detail'])->toContain('maintenance mode')
        ->and($reporting['queue_worker']['detail'])->toContain('maintenance mode');
});

test('several causes are named together', function (): void {
    runReportingScheduler(scheduleTheReportingWorker());
    $this->travel(20)->minutes();
    reportingApiAnswers(401);

    expect(reportingLastLine(statusOutput()))->toBe('The causes are the scheduler, the queue worker and the key.');
});

test('a cache store that is down is the reason nothing can be told, and costs the host\'s scheduler nothing', function (): void {
    useBatchCacheStoreThatThrows();
    $event = scheduleTheReportingWorker();

    expectNoThrow(fn () => event(new ScheduledTaskStarting($event)));

    expect(statusJson()['reporting'])
        ->scheduler->toMatchArray(['state' => 'unknown', 'detail' => 'the throws cache store could not be read'])
        ->queue_worker->toMatchArray(['state' => 'unknown', 'detail' => 'the throws cache store could not be read']);
});

test('marks read as numeric strings or from a clock set back still count', function (int|string $stamp): void {
    runReportingScheduler(scheduleTheReportingWorker(), withWorker: true);

    foreach ([WorkerMarks::SCHEDULER_STARTED_KEY, WorkerMarks::WORK_RAN_KEY, WorkerMarks::HEARTBEAT_RAN_KEY] as $key) {
        Cache::store('shared')->forever($key, $stamp);
    }

    expect(reportingStates()['causes'])->toBe([])
        ->and(statusJson()['reporting']['scheduler'])->toMatchArray(['state' => 'ok', 'detail' => 'started ranetrace:work just now']);
})->with([
    'a numeric string' => [fn (): string => (string) now()->getTimestamp()],
    'a minute ahead' => [fn (): int => now()->addMinute()->getTimestamp()],
]);

test('the reporting section is the last one and uses no all-caps words', function (): void {
    scheduleTheReportingWorker();

    $output = statusOutput();

    expect($output)->toMatch('/^Failed jobs \(last 24h\)\n.*^Last checked: .*^Reporting\n/ms')
        ->and(allCapsWordsBesidesAcronyms($output))->toBe([]);
});
