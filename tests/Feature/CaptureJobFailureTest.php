<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Ranetrace\Laravel\Facades\Ranetrace;
use Ranetrace\Laravel\Jobs\HandleErrorJob;
use Ranetrace\Laravel\Jobs\HandleEventJob;
use Ranetrace\Laravel\Jobs\HandleJavaScriptErrorJob;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Jobs\HandlePageVisitJob;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Tests\DatabaseTables;

/*
 * The queue worker reports every exception that leaves a job through the
 * application's exception handler, which Ranetrace listens to and which writes
 * to the application's log, where the `ranetrace` channel may be in the stack.
 * A capture job that fails because the cache store is broken would so make new
 * capture jobs, which fail for the same reason.
 */

beforeEach(function (): void {
    $this->freezeTime();
    DatabaseTables::useConnection();
    DatabaseTables::useQueue();

    // Wired as an application wires it, with the channel in its log stack.
    Ranetrace::handles(new Exceptions(app(ExceptionHandler::class)));
    Config::set('logging.channels.host', ['driver' => 'single', 'path' => storage_path('logs/host.log')]);
    Config::set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['host', 'ranetrace']]);
    Config::set('logging.default', 'stack');
});

/**
 * Run the queue worker until the queue is empty or $passes jobs have run, and
 * return how many jobs of each class {@see recordQueuedJobs()} counted by then.
 *
 * @param  ArrayObject<int, class-string>|null  $queued
 * @return array<class-string, int>
 */
function drainQueue(?ArrayObject $queued = null, int $passes = 40): array
{
    for ($pass = 0; $pass < $passes && Queue::connection('database')->size() > 0; $pass++) {
        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
        test()->travel(1)->minutes();
    }

    return array_count_values($queued?->getArrayCopy() ?? []);
}

/**
 * @return ArrayObject<int, class-string>
 */
function recordQueuedJobs(): ArrayObject
{
    $queued = new ArrayObject;
    Event::listen(JobQueued::class, function (JobQueued $event) use ($queued): void {
        $queued[] = $event->job::class;
    });

    return $queued;
}

/**
 * A job of a queue driver of the application's own, which runs $run.
 */
class QueueJobWithBody extends Job implements QueueJob
{
    public function __construct(private readonly string $body, private readonly Closure $run) {}

    public function getJobId(): string
    {
        return 'id';
    }

    public function getRawBody(): string
    {
        return $this->body;
    }

    public function attempts(): int
    {
        return 1;
    }

    public function fire(): void
    {
        ($this->run)();
    }
}

test('without a locks table a reported error queues one job, not a job per failure', function (): void {
    DatabaseTables::useCacheStore(hasLocksTable: false);
    Config::set('logging.default', 'host');
    $queued = recordQueuedJobs();

    report(new RuntimeException('the application broke'));

    expect(drainQueue($queued))->toBe([HandleErrorJob::class => 1])
        ->and(Queue::connection('database')->size())->toBe(0);
});

test('without a locks table a log line queues one job, not a job per failure', function (): void {
    DatabaseTables::useCacheStore(hasLocksTable: false);
    Config::set('ranetrace.errors.enabled', false);
    $queued = recordQueuedJobs();

    Log::error('the application logged');

    expect(drainQueue($queued))->toBe([HandleLogJob::class => 1])
        ->and(Queue::connection('database')->size())->toBe(0);
});

test('a capture job of any type that fails is not captured, as an error or as a log', function (string $jobClass, array $data): void {
    DatabaseTables::useCacheStore(hasLocksTable: false);
    $queued = recordQueuedJobs();

    $jobClass::dispatch($data);

    expect(drainQueue($queued))->toBe([$jobClass => 1])
        ->and(internalLogText())->toContain('Ranetrace job failed after all retries');
})->with([
    'error' => [HandleErrorJob::class, ['message' => 'boom']],
    'event' => [HandleEventJob::class, ['event_name' => 'signed_up']],
    'log' => [HandleLogJob::class, ['message' => 'line']],
    'JavaScript error' => [HandleJavaScriptErrorJob::class, ['message' => 'boom']],
    'page visit' => [HandlePageVisitJob::class, ['path' => '/', 'view_token' => 'token']],
]);

test('a batch job that fails is not captured, as an error or as a log', function (): void {
    useBatchCacheStoreThatThrows();
    $queued = recordQueuedJobs();

    SendBatchToRanetraceJob::dispatch('errors');

    expect(drainQueue($queued))->toBe([SendBatchToRanetraceJob::class => 1]);
});

test('a capture job the worker gives up on, because it was attempted too often, is not captured', function (): void {
    $queued = recordQueuedJobs();
    HandleErrorJob::dispatch(['message' => 'boom']);
    // A worker that is killed during a job leaves its attempt counted.
    DB::table('jobs')->update(['attempts' => 3]);

    expect(drainQueue($queued))->toBe([HandleErrorJob::class => 1]);
});

test('a capture job that cannot go back on the queue either is not captured', function (): void {
    useBatchCacheStoreThatThrows();
    $queued = recordQueuedJobs();
    $queueJob = Mockery::mock(QueueJob::class);
    $queueJob->shouldReceive('attempts')->andReturn(1);
    $queueJob->shouldReceive('release')->andReturnUsing(fn (): never => throw new RuntimeException('the queue is down'));
    $job = (new HandleErrorJob(['message' => 'boom']))->setJob($queueJob);

    try {
        $job->handle(new RanetraceBatchBuffer);
        $thrown = null;
    } catch (RuntimeException $exception) {
        $thrown = $exception;
        report($exception);
    }

    expect($thrown?->getMessage())->toBe('the queue is down')
        ->and($queued->getArrayCopy())->toBe([]);
});

test('what the application captures when one of these jobs fails is not captured', function (string $kind, int $attempts): void {
    DatabaseTables::useCacheStore(hasLocksTable: false);
    $captures = 0;
    Queue::failing(function () use ($kind, &$captures): void {
        $captures++;

        match ($kind) {
            'log line' => Log::error('A job failed'),
            'error' => report(new RuntimeException('A job failed')),
            'event' => Ranetrace::trackEvent('job_failed'),
        };
    });
    $queued = recordQueuedJobs();
    HandleErrorJob::dispatch(['message' => 'boom']);
    DB::table('jobs')->update(['attempts' => $attempts]);

    expect(drainQueue($queued))->toBe([HandleErrorJob::class => 1])
        ->and($captures)->toBe(1);
})->with(['log line', 'error', 'event'])->with([
    'after its last attempt' => 0,
    'because it was attempted too often' => 3,
]);

test('a query listener that logs every query does not log the queries of these jobs', function (): void {
    DatabaseTables::useCacheStore();
    HandleErrorJob::dispatch(['message' => 'boom']);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
        Log::error('A query ran');
    });
    $queued = recordQueuedJobs();

    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
    $queuedByJob = count(array_filter($queued->getArrayCopy(), fn (string $class): bool => $class === HandleErrorJob::class));

    expect($queries)->toBeGreaterThan(0)
        ->and($queuedByJob)->toBe(0)
        ->and(onlyBufferedItem('errors'))->toBe(['message' => 'boom']);
});

test('what the application captures when a job of its own fails is captured', function (): void {
    DatabaseTables::useCacheStore();
    Queue::failing(fn () => Ranetrace::trackEvent('job_failed'));
    $queued = recordQueuedJobs();

    dispatch(function (): never {
        throw new RuntimeException('the application\'s job broke');
    });

    expect(drainQueue($queued))->toMatchArray([HandleEventJob::class => 1]);
});

test('a job of the application that fails is still captured, as an error and as a log', function (): void {
    DatabaseTables::useCacheStore();
    $queued = recordQueuedJobs();

    dispatch(function (): never {
        throw new RuntimeException('the application\'s job broke');
    });

    expect(drainQueue($queued))->toMatchArray([HandleErrorJob::class => 1, HandleLogJob::class => 1])
        ->and(onlyBufferedItem('errors')['message'])->toBe('the application\'s job broke');
});

test('a capture job that keeps failing ends in the application\'s failed jobs, once', function (): void {
    DatabaseTables::useCacheStore(hasLocksTable: false);
    $failed = [];
    Event::listen(JobFailed::class, function (JobFailed $event) use (&$failed): void {
        $failed[] = $event->job->resolveName();
    });

    HandleErrorJob::dispatch(['message' => 'boom']);
    drainQueue();

    expect($failed)->toBe([HandleErrorJob::class]);
});

test('an error the cache store takes on a later attempt is buffered once', function (): void {
    DatabaseTables::useCacheStore();
    Schema::rename('cache_locks', 'cache_locks_missing');

    HandleErrorJob::dispatch(['message' => 'boom']);
    drainQueue(passes: 1);
    Schema::rename('cache_locks_missing', 'cache_locks');
    drainQueue();

    expect(onlyBufferedItem('errors'))->toBe(['message' => 'boom']);
});

test('a capture job that fails after the response, on a deferred queue, is not captured', function (): void {
    DatabaseTables::useCacheStore(hasLocksTable: false);
    Config::set('queue.connections.deferred', ['driver' => 'deferred']);
    Config::set('queue.default', 'deferred');
    $runs = 0;
    Event::listen(JobProcessing::class, function () use (&$runs): void {
        $runs++;
    });

    report(new RuntimeException('the application broke'));
    for ($pass = 0; $pass < 5; $pass++) {
        app(DeferredCallbackCollection::class)->invoke();
    }

    // One for the error and one for the log line the handler wrote about it.
    expect($runs)->toBe(2);
});

test('an error, an event and a log line are captured inside a queue job whose body is no Laravel payload', function (): void {
    $queued = recordQueuedJobs();

    (new QueueJobWithBody('plain text', function (): void {
        Ranetrace::report(new RuntimeException('the application broke'));
        Ranetrace::trackEvent('order_placed');
        Log::channel('ranetrace')->error('the application logged');
    }))->fire();

    expect($queued->getArrayCopy())->toBe([HandleErrorJob::class, HandleEventJob::class, HandleLogJob::class]);
});

test('a queue job whose body is no Laravel payload does not hide the one of ours it runs in', function (): void {
    $queued = recordQueuedJobs();
    $unreadable = new QueueJobWithBody('plain text', fn () => Ranetrace::trackEvent('job_failed'));
    $ours = (string) json_encode(['displayName' => HandleErrorJob::class, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call']);

    (new QueueJobWithBody($ours, $unreadable->fire(...)))->fire();

    expect($queued->getArrayCopy())->toBe([]);
});

test('an exception about a queue job whose body is no Laravel payload is judged by its trace', function (): void {
    $attemptedTooOften = function (): MaxAttemptsExceededException {
        $exception = new MaxAttemptsExceededException('attempted too many times');
        $exception->job = new QueueJobWithBody('plain text', fn () => null);

        return $exception;
    };
    $buffer = Mockery::mock(RanetraceBatchBuffer::class);
    $buffer->shouldReceive('addItem')->andReturnUsing(fn (): never => throw $attemptedTooOften());

    try {
        (new HandleErrorJob(['message' => 'boom']))->handle($buffer);
        $thrownInOurJob = null;
    } catch (MaxAttemptsExceededException $exception) {
        $thrownInOurJob = $exception;
    }

    expect(Ranetrace::isOwnJobFailure($attemptedTooOften()))->toBeFalse()
        ->and(Ranetrace::isOwnJobFailure($thrownInOurJob))->toBeTrue();
});
