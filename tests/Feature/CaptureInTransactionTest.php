<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager as TestDatabaseTransactionsManager;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Ranetrace\Laravel\Analytics\Middleware\TrackPageVisit;
use Ranetrace\Laravel\Facades\Ranetrace;
use Ranetrace\Laravel\Http\Controllers\JavaScriptErrorController;
use Ranetrace\Laravel\Jobs\HandleJavaScriptErrorJob;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Services\CaptureDispatcher;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Tests\DatabaseTables;
use Symfony\Component\HttpFoundation\Response;

/*
 * An error or a log line says what happened, also when the application undoes
 * the work it happened in. A job row on the `database` queue and a buffer in a
 * `database` cache store are undone with that work when they are on the same
 * connection, and a queue with `after_commit` drops a job whose transaction
 * rolls back.
 */

beforeEach(function (): void {
    $this->freezeTime();
    DatabaseTables::useConnection();
    Config::set('ranetrace.logging.enabled', true);
});

function captureErrorAndLog(string $message = 'inside'): void
{
    Ranetrace::report(new RuntimeException($message));
    Log::channel('ranetrace')->error($message);
}

/**
 * The messages in a type's buffer, oldest first.
 *
 * @return list<string>
 */
function bufferedMessages(string $type = 'logs'): array
{
    return array_column(array_column(BatchConfig::cacheStore()->get('ranetrace:buffer:'.$type, []), 'data'), 'message');
}

/**
 * Buffer at once, in a `database` cache store on the application's connection.
 */
function bufferInTheDatabase(): void
{
    DatabaseTables::useCacheStore();
    foreach (['errors', 'logging', 'events', 'website_analytics', 'javascript_errors'] as $feature) {
        Config::set("ranetrace.{$feature}.queue", false);
    }
}

/**
 * Capture an event, a page visit and a JavaScript error, each through the code
 * that captures a real one.
 */
function captureEventVisitAndJavaScriptError(string $message = 'inside'): void
{
    Ranetrace::trackEvent('order_placed', ['message' => $message]);

    Config::set('ranetrace.website_analytics.throttle_seconds', 0);
    $page = Request::create('/'.$message, server: ['REMOTE_ADDR' => '203.0.113.7']);
    $page->headers->add(humanBrowserHeaders());
    app(TrackPageVisit::class)->handle($page, fn (): Response => new Response('page'));

    Config::set('ranetrace.javascript_errors.enabled', true);
    $report = Request::create('/report', 'POST', ['message' => $message, 'url' => 'https://example.com']);
    $report->setLaravelSession(app('session.store'));
    expect(app(JavaScriptErrorController::class)->store($report)->getStatusCode())->toBe(200);
}

/**
 * How many events, page visits and JavaScript errors are in the buffer once
 * the queue is empty.
 *
 * @return array{events: int, page_visits: int, javascript_errors: int}
 */
function arrivedEventsVisitsAndJavaScriptErrors(): array
{
    arrivedErrorsAndLogs();
    $buffer = new RanetraceBatchBuffer;

    return [
        'events' => $buffer->count('events'),
        'page_visits' => $buffer->count('page_visits'),
        'javascript_errors' => $buffer->count('javascript_errors'),
    ];
}

/**
 * Log 'line 1' and so on, from $first to $last.
 */
function holdLines(int $first, int $last): void
{
    foreach (range($first, $last) as $number) {
        Log::channel('ranetrace')->error('line '.$number);
    }
}

/**
 * Count how often each type's buffer is written, by type.
 *
 * @return ArrayObject<string, int>
 */
function countBufferWrites(): ArrayObject
{
    $writes = new ArrayObject;

    Event::listen(function (KeyWritten $event) use ($writes): void {
        $type = Str::after($event->key, 'ranetrace:buffer:');

        if (in_array($type, RanetraceBatchBuffer::TYPES, true)) {
            $writes[$type] = ($writes[$type] ?? 0) + 1;
        }
    });

    return $writes;
}

/**
 * Work the queue until it is empty and return how many errors and log lines
 * are in the buffer.
 *
 * @return array{errors: int, logs: int}
 */
function arrivedErrorsAndLogs(): array
{
    while (Queue::connection()->size() > 0) {
        app('queue.worker')->runNextJob(config('queue.default'), 'default', new WorkerOptions(sleep: 0));
    }

    $buffer = new RanetraceBatchBuffer;

    return ['errors' => $buffer->count('errors'), 'logs' => $buffer->count('logs')];
}

/**
 * How a capture can come to write to the application's database, by name.
 *
 * @return array<string, Closure(): void>
 */
function databaseCapturePaths(): array
{
    return [
        'database queue' => fn () => DatabaseTables::useQueue(),
        'database queue with after_commit' => fn () => DatabaseTables::useQueue(isAfterCommit: true),
        'failover queue on the database' => function (): void {
            DatabaseTables::useQueue();
            Config::set('queue.connections.failover', ['driver' => 'failover', 'connections' => ['database', 'sync']]);
            Config::set('queue.default', 'failover');
        },
        'sync queue, database cache store' => fn () => DatabaseTables::useCacheStore(),
        'sync queue with after_commit, database cache store' => function (): void {
            DatabaseTables::useCacheStore();
            Config::set('queue.connections.sync', ['driver' => 'sync', 'after_commit' => true]);
        },
        'feature queue off, database cache store' => function (): void {
            DatabaseTables::useQueue();
            DatabaseTables::useCacheStore();
            Config::set('ranetrace.errors.queue', false);
            Config::set('ranetrace.logging.queue', false);
        },
    ];
}

/**
 * The transactions $capture is called in, once each, by name.
 *
 * @param  Closure(): void  $capture
 * @return array<string, Closure(): void>
 */
function transactionsAroundACapture(Closure $capture): array
{
    return [
        'that commits' => fn () => DB::transaction(fn () => $capture()),
        'that rolls back' => fn () => DB::transaction(function () use ($capture): never {
            $capture();
            throw new LogicException;
        }),
        'nested, that rolls back in one that commits' => fn () => DB::transaction(function () use ($capture): void {
            try {
                DB::transaction(function () use ($capture): never {
                    $capture();
                    throw new LogicException;
                });
            } catch (LogicException) {
            }
        }),
        'nested, that commits in one that rolls back' => fn () => DB::transaction(function () use ($capture): never {
            DB::transaction(fn () => $capture());
            throw new LogicException;
        }),
        'nested, where both roll back' => fn () => DB::transaction(fn () => DB::transaction(function () use ($capture): never {
            $capture();
            throw new LogicException;
        })),
        'three deep, rolled back at once' => function () use ($capture): void {
            DB::beginTransaction();
            DB::beginTransaction();
            DB::beginTransaction();
            $capture();
            DB::rollBack(0);
        },
        'three deep, rolled back two levels and committed' => function () use ($capture): void {
            DB::beginTransaction();
            DB::beginTransaction();
            DB::beginTransaction();
            $capture();
            DB::rollBack(1);
            DB::commit();
        },
        'on another connection, that rolls back' => function () use ($capture): void {
            DatabaseTables::addConnection('other');
            DB::connection('other')->transaction(function () use ($capture): never {
                $capture();
                throw new LogicException;
            });
        },
        'around one of another connection that commits' => function () use ($capture): void {
            DatabaseTables::addConnection('other');
            DB::transaction(function () use ($capture): never {
                DB::connection('other')->transaction(fn () => $capture());
                throw new LogicException;
            });
        },
        'inside one of another connection that rolls back' => function () use ($capture): void {
            DatabaseTables::addConnection('other');
            DB::connection('other')->transaction(function () use ($capture): never {
                DB::transaction(fn () => $capture());
                throw new LogicException;
            });
        },
    ];
}

test('an error and a log line captured in a transaction arrive once', function (string $capturePath, string $transaction): void {
    databaseCapturePaths()[$capturePath]();

    try {
        transactionsAroundACapture(captureErrorAndLog(...))[$transaction]();
    } catch (LogicException) {
    }

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1])
        ->and(DB::transactionLevel())->toBe(0);
})->with(array_keys(databaseCapturePaths()))->with(array_keys(transactionsAroundACapture(captureErrorAndLog(...))));

test('an event, a page visit and a JavaScript error arrive when the transaction they were captured in commits', function (Closure $setUp, string $transaction): void {
    $setUp();
    $arrivesOnce = ['that commits', 'inside one of another connection that rolls back'];

    try {
        transactionsAroundACapture(captureEventVisitAndJavaScriptError(...))[$transaction]();
    } catch (LogicException) {
    }

    $arrived = in_array($transaction, $arrivesOnce, true) ? 1 : 0;
    expect(arrivedEventsVisitsAndJavaScriptErrors())->toBe(['events' => $arrived, 'page_visits' => $arrived, 'javascript_errors' => $arrived])
        ->and(DB::transactionLevel())->toBe(0);
})->with([
    'feature queue off' => [fn () => bufferInTheDatabase()],
    'sync queue' => [fn () => DatabaseTables::useCacheStore()],
    'sync queue with after_commit' => [function (): void {
        DatabaseTables::useCacheStore();
        Config::set('queue.connections.sync', ['driver' => 'sync', 'after_commit' => true]);
    }],
    'feature queue off, sync queue with after_commit' => [function (): void {
        bufferInTheDatabase();
        Config::set('queue.connections.sync', ['driver' => 'sync', 'after_commit' => true]);
    }],
    'failover queue that starts with sync' => [function (): void {
        DatabaseTables::useCacheStore();
        Config::set('queue.connections.failover', ['driver' => 'failover', 'connections' => ['sync', 'deferred']]);
        Config::set('queue.default', 'failover');
    }],
    'database queue' => [fn () => DatabaseTables::useQueue()],
    'database queue with after_commit' => [fn () => DatabaseTables::useQueue(isAfterCommit: true)],
])->with(array_values(array_diff(
    array_keys(transactionsAroundACapture(captureErrorAndLog(...))),
    // Their work is not undone here, and only a queue with after_commit goes by the other connection.
    ['on another connection, that rolls back'],
)));

test('an error whose job the transaction refuses arrives after the rollback', function (): void {
    // As on Postgres, where a failed query makes every later one in its transaction fail.
    DatabaseTables::useQueue();
    DB::statement('create table refused (id integer)');
    DB::statement("create trigger refuse before insert on jobs when (select count(*) from refused) > 0 begin select raise(abort, 'transaction is aborted'); end");

    DB::beginTransaction();
    DB::table('refused')->insert(['id' => 1]);
    captureErrorAndLog();
    DB::rollBack();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);
});

test('each error of a transaction that rolls back arrives', function (): void {
    DatabaseTables::useQueue();

    DB::beginTransaction();
    captureErrorAndLog('first');
    captureErrorAndLog('second');
    DB::rollBack();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 2, 'logs' => 2]);
});

test('a rollback goes on when the capture cannot be queued again', function (): void {
    DatabaseTables::useQueue();
    $isUndone = false;

    DB::beginTransaction();
    captureErrorAndLog();
    DB::afterRollBack(function () use (&$isUndone): void {
        $isUndone = true;
    });
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('the queue is gone'));
    app()->instance('queue', Queue::getFacadeRoot());
    DB::rollBack();

    expect($isUndone)->toBeTrue()
        ->and(internalLogText())->toContain('Failed to queue a capture again after a rollback');
});

test('an event in a transaction that rolls back is dropped with it', function (): void {
    DatabaseTables::useQueue();

    DB::beginTransaction();
    Ranetrace::trackEvent('order_placed');
    DB::rollBack();
    arrivedErrorsAndLogs();

    expect((new RanetraceBatchBuffer)->count('events'))->toBe(0);
});

test('a queue that is not in the database gets one job', function (): void {
    // The job is out of the transaction's reach, so a second one would double it.
    DatabaseTables::addConnection('jobs');
    DatabaseTables::useQueue('jobs', isAfterCommit: true);
    $queued = 0;
    Event::listen(JobQueued::class, function () use (&$queued): void {
        $queued++;
    });

    DB::beginTransaction();
    captureErrorAndLog();
    DB::rollBack();

    expect($queued)->toBe(2)
        ->and(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);
});

test('an error captured after the server ended the transaction arrives once', function (): void {
    // As MySQL does on a deadlock. PDO goes on saying there is a transaction until a later query succeeds.
    $pdo = new class('sqlite::memory:') extends PDO
    {
        private bool $isOutdated = false;

        public function endByServer(): void
        {
            $this->rollBack();
            $this->isOutdated = true;
        }

        public function inTransaction(): bool
        {
            return $this->isOutdated || parent::inTransaction();
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $this->isOutdated = false;

            return parent::prepare($query, $options);
        }
    };
    DB::connection()->setPdo($pdo);
    DatabaseTables::useQueue();

    DB::beginTransaction();
    $pdo->endByServer();
    Ranetrace::report(new RuntimeException('deadlock'));
    DB::rollBack();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 0]);
});

test('nothing is read from or written to the buffer while a transaction is open on its connection', function (Closure $end, int $events): void {
    bufferInTheDatabase();
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });

    DB::beginTransaction();
    captureErrorAndLog();
    Ranetrace::trackEvent('order_placed');
    DB::beginTransaction();
    captureErrorAndLog();
    Ranetrace::trackEvent('order_placed');
    DB::rollBack();

    expect($queries)->toBe(0);

    $end();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 2, 'logs' => 2])
        ->and(arrivedEventsVisitsAndJavaScriptErrors()['events'])->toBe($events);
})->with([
    'commit' => [fn () => DB::commit(), 1],
    'rollback' => [fn () => DB::rollBack(), 0],
]);

test('what is held for a transaction arrives in order and with the time it was captured at', function (): void {
    bufferInTheDatabase();
    $capturedAt = now()->format('c');

    DB::beginTransaction();
    Log::channel('ranetrace')->error('first');
    $this->travel(10)->minutes();
    Log::channel('ranetrace')->error('second');
    DB::commit();

    $items = BatchConfig::cacheStore()->get('ranetrace:buffer:logs');
    expect(bufferedMessages())->toBe(['first', 'second'])
        ->and($items[0]['data']['timestamp'])->toBe($capturedAt);
});

test('a held capture that cannot be buffered stops neither the next one nor the application', function (string $end): void {
    bufferInTheDatabase();
    $isTold = false;
    DB::statement("create trigger refuse before insert on cache when new.key like '%buffer:errors' begin select raise(abort, 'refused'); end");

    DB::beginTransaction();
    captureErrorAndLog();
    DB::afterCommit(function () use (&$isTold): void {
        $isTold = true;
    });
    DB::afterRollBack(function () use (&$isTold): void {
        $isTold = true;
    });
    $end === 'commit' ? DB::commit() : DB::rollBack();

    expect($isTold)->toBeTrue()
        ->and(arrivedErrorsAndLogs())->toBe(['errors' => 0, 'logs' => 1])
        ->and(mb_substr_count(internalLogText(), 'Failed to buffer captures held for their transaction'))->toBe(1);
})->with(['commit', 'rollback']);

/*
 * Each write of the buffer reads and stores all of it, and the application's
 * commit waits for what is written here.
 */
test('what was held for a transaction is written in groups', function (): void {
    bufferInTheDatabase();
    $writes = countBufferWrites();

    DB::transaction(function (): void {
        captureErrorAndLog('line 1');
        holdLines(2, 600);
        captureErrorAndLog('line 601');
    });

    expect($writes->getArrayCopy())->toBe(['errors' => 1, 'logs' => 3])
        ->and(bufferedMessages('errors'))->toBe(['line 1', 'line 601'])
        ->and(bufferedMessages())->toBe(array_map(fn (int $number): string => 'line '.$number, range(1, 601)));
});

test('the events, visits and JavaScript errors of a transaction are written in groups', function (): void {
    bufferInTheDatabase();
    $writes = countBufferWrites();

    DB::transaction(function (): void {
        captureEventVisitAndJavaScriptError('first');
        foreach (range(1, 300) as $number) {
            Ranetrace::trackEvent('order_placed', ['message' => 'event '.$number]);
        }
        captureEventVisitAndJavaScriptError('last');
    });

    $events = array_column(array_column(BatchConfig::cacheStore()->get('ranetrace:buffer:events'), 'data'), 'properties');
    expect($writes->getArrayCopy())->toEqualCanonicalizing(['events' => 2, 'page_visits' => 1, 'javascript_errors' => 1])
        ->and(array_column($events, 'message'))->toBe(['first', ...array_map(fn (int $number): string => 'event '.$number, range(1, 300)), 'last'])
        ->and(bufferedMessages('javascript_errors'))->toBe(['first', 'last'])
        ->and(array_column(array_column(BatchConfig::cacheStore()->get('ranetrace:buffer:page_visits'), 'data'), 'path'))->toBe(['/first', '/last']);
});

test('an event of a rolled back savepoint is dropped, and those of its neighbours are not', function (): void {
    bufferInTheDatabase();
    $track = fn (string $message) => Ranetrace::trackEvent('order_placed', ['message' => $message]);

    DB::transaction(function () use ($track): void {
        DB::transaction(fn () => $track('committed'));
        DB::beginTransaction();
        DB::transaction(fn () => $track('committed in the rolled back one'));
        $track('rolled back');
        Log::channel('ranetrace')->error('says why');
        DB::rollBack();
        $track('outer');
    });

    $events = array_column(array_column(BatchConfig::cacheStore()->get('ranetrace:buffer:events'), 'data'), 'properties');
    expect(array_column($events, 'message'))->toBe(['committed', 'outer'])
        ->and(bufferedMessages())->toBe(['says why']);
});

test('events dropped by a rollback make room for the ones after them', function (): void {
    bufferInTheDatabase();
    Config::set('ranetrace.batch.max_buffer_size', 3);

    DB::transaction(function (): void {
        Ranetrace::trackEvent('order_placed');
        DB::beginTransaction();
        foreach (range(1, 2) as $number) {
            Ranetrace::trackEvent('order_changed');
        }
        DB::rollBack();
        foreach (range(1, 2) as $number) {
            Ranetrace::trackEvent('order_paid');
        }
    });

    expect(array_column(array_column(BatchConfig::cacheStore()->get('ranetrace:buffer:events'), 'data'), 'event_name'))
        ->toBe(['order_placed', 'order_paid', 'order_paid'])
        ->and(internalLogText())->not->toContain('oldest dropped');
});

test('a transaction holds as many events as a buffer does, and drops the oldest', function (): void {
    bufferInTheDatabase();
    Config::set('ranetrace.batch.max_buffer_size', 3);

    DB::transaction(function (): void {
        foreach (['one', 'two', 'three', 'four'] as $name) {
            Ranetrace::trackEvent('event_'.$name);
        }
    });

    expect(array_column(array_column(BatchConfig::cacheStore()->get('ranetrace:buffer:events'), 'data'), 'event_name'))
        ->toBe(['event_two', 'event_three', 'event_four'])
        ->and(mb_substr_count(internalLogText(), 'in one transaction, oldest dropped'))->toBe(1);
});

test('an event that committed stays when a callback of the application opens a transaction that rolls back', function (): void {
    bufferInTheDatabase();

    DB::beginTransaction();
    DB::afterCommit(fn () => DB::beginTransaction());
    Ranetrace::trackEvent('order_placed');
    DB::commit();
    DB::rollBack();

    expect(arrivedEventsVisitsAndJavaScriptErrors()['events'])->toBe(1);
});

test('a query listener that tracks an event does not track the queries that write what was held', function (): void {
    bufferInTheDatabase();
    DB::transaction(function (): void {
        captureEventVisitAndJavaScriptError();
        DB::listen(fn () => Ranetrace::trackEvent('query_ran'));
    });

    expect(array_column(array_column(BatchConfig::cacheStore()->get('ranetrace:buffer:events'), 'data'), 'event_name'))->toBe(['order_placed']);
});

test('a visit held for the beacon on a connection that runs jobs at once waits for the transaction', function (): void {
    DatabaseTables::useCacheStore();
    Config::set('queue.connections.failover', ['driver' => 'failover', 'connections' => ['sync', 'deferred']]);
    Config::set('queue.default', 'failover');
    Config::set('ranetrace.website_analytics.beacon.enabled', true);
    Route::post('/ranetrace/verify', fn () => null)->name('ranetrace.analytics.verify');
    $writes = countBufferWrites();

    DB::beginTransaction();
    captureEventVisitAndJavaScriptError();

    expect($writes->getArrayCopy())->toBe([]);

    DB::commit();

    expect(BatchConfig::cacheStore()->get('ranetrace:buffer:page_visits')[0]['data'])
        ->toHaveKey('path', '/inside')
        ->not->toHaveKeys(['view_token', 'held_until', 'verified_human']);
});

test('a held item is the one its job would have buffered', function (): void {
    bufferInTheDatabase();
    $job = fn (): HandleLogJob => new HandleLogJob(['message' => str_repeat('x', 100_000), 'level' => 'error', 'unknown' => 'dropped']);
    $tooLarge = fn (): HandleLogJob => new HandleLogJob(['message' => NAN]);
    $captures = app(CaptureDispatcher::class);

    $captures->dispatch($job(), isQueued: false);
    DB::transaction(function () use ($captures, $job, $tooLarge): void {
        $captures->dispatch($tooLarge(), isQueued: false);
        $captures->dispatch($job(), isQueued: false);
    });

    [$atOnce, $held] = array_column(BatchConfig::cacheStore()->get('ranetrace:buffer:logs'), 'data');
    expect($held)->toBe($atOnce)
        ->and(array_keys($held))->toBe(['message', 'level'])
        ->and((new RanetraceBatchBuffer)->count('logs'))->toBe(2);
});

test('a group that cannot be stored costs only its own items', function (): void {
    bufferInTheDatabase();
    DB::statement("create trigger refuse before insert on cache when new.value like '%line 300\"%' begin select raise(abort, 'refused'); end");

    DB::transaction(fn () => holdLines(1, 700));

    expect(bufferedMessages())->toHaveCount(450)
        ->toContain('line 250', 'line 501')
        ->not->toContain('line 251')
        ->and(mb_substr_count(internalLogText(), 'Failed to buffer captures held for their transaction'))->toBe(1)
        ->and(internalLogText())->toContain('"not_stored":250');
});

test('a commit waits once for a lock that another process keeps', function (): void {
    bufferInTheDatabase();
    Sleep::fake(syncWithCarbon: true);
    BatchConfig::cacheStore()->getStore()->lock('ranetrace:buffer:logs:lock', 60)->acquire();
    $startedAt = now();

    DB::transaction(function (): void {
        holdLines(1, 700);
        Ranetrace::report(new RuntimeException('the error'));
    });

    expect($startedAt->diffInSeconds(now()))->toBeLessThanOrEqual(1)
        ->and(bufferedMessages())->toBe([])
        ->and(bufferedMessages('errors'))->toBe(['the error'])
        ->and(mb_substr_count(internalLogText(), 'Failed to buffer captures held for their transaction'))->toBe(1)
        ->and(internalLogText())->toContain('"not_stored":700');
});

test('a commit waits once for a store that takes long to fail', function (): void {
    bufferInTheDatabase();
    $attempts = 0;
    Event::listen(function (WritingKey $event) use (&$attempts): void {
        $attempts++;
        $this->travel(30)->seconds();
        throw new RuntimeException('the store is gone');
    });

    DB::transaction(fn () => holdLines(1, 700));

    expect($attempts)->toBe(1)
        ->and(internalLogText())->toContain('"not_stored":700')
        ->toContain('the store is gone');
});

test('what was held is held again when a callback of the application opened a transaction', function (): void {
    bufferInTheDatabase();
    $writes = countBufferWrites();

    DB::beginTransaction();
    DB::afterCommit(fn () => DB::beginTransaction());
    captureErrorAndLog();
    DB::commit();

    expect(DB::transactionLevel())->toBe(1)
        ->and($writes->getArrayCopy())->toBe([]);

    DB::rollBack();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);
});

test('the groups left are held again when a listener opens a transaction between two of them', function (): void {
    bufferInTheDatabase();
    $isOpened = false;
    Event::listen(function (KeyWritten $event) use (&$isOpened): void {
        if (! $isOpened && $event->key === 'ranetrace:buffer:logs') {
            $isOpened = true;
            DB::beginTransaction();
        }
    });

    DB::transaction(fn () => holdLines(1, 700));

    expect(bufferedMessages())->toHaveCount(250);

    DB::commit();

    expect(bufferedMessages())->toBe(array_map(fn (int $number): string => 'line '.$number, range(1, 700)));
});

test('a query listener that logs does not log the queries that write what was held', function (): void {
    bufferInTheDatabase();
    DB::transaction(function (): void {
        captureErrorAndLog();
        DB::listen(fn (QueryExecuted $query) => Log::channel('ranetrace')->error($query->sql));
    });

    expect(bufferedMessages())->toBe(['inside']);
});

test('a transaction holds as many captures of a type as a buffer does, and drops the oldest', function (): void {
    bufferInTheDatabase();
    Config::set('ranetrace.batch.max_buffer_size', 3);

    DB::transaction(function (): void {
        Ranetrace::report(new RuntimeException('the error'));
        foreach (range(1, 6) as $number) {
            Log::channel('ranetrace')->error('line '.$number);
        }
    });

    expect(bufferedMessages())->toBe(['line 4', 'line 5', 'line 6'])
        ->and(bufferedMessages('errors'))->toBe(['the error'])
        ->and(mb_substr_count(internalLogText(), 'in one transaction, oldest dropped'))->toBe(1);
});

test('a transaction holds as many bytes of a type as a buffer does', function (): void {
    bufferInTheDatabase();
    $lines = (int) (RanetraceBatchBuffer::MAX_BUFFER_BYTES / 100_000) + 40;
    $captures = app(CaptureDispatcher::class);
    $before = memory_get_usage();

    DB::beginTransaction();
    foreach (range(1, $lines) as $number) {
        $captures->dispatch(new HandleLogJob(['message' => $number.str_repeat('x', 100_000)]), isQueued: false);
    }
    $held = memory_get_usage() - $before;
    DB::rollBack();

    $arrived = array_map(intval(...), bufferedMessages());
    expect($held)->toBeLessThan((int) (RanetraceBatchBuffer::MAX_BUFFER_BYTES * 1.2))
        ->and(count($arrived))->toBeGreaterThan(50)
        ->and($arrived)->toBe(range($lines - count($arrived) + 1, $lines))
        ->and(mb_substr_count(internalLogText(), 'in one transaction, oldest dropped'))->toBe(1);
});

test('what waited for a transaction is written within the memory of a 128 MB process, whatever was posted', function (): void {
    bufferInTheDatabase();
    // In debug mode Laravel's own error page listens, and keeps the last hundred queries.
    Event::forget(QueryExecuted::class);
    $captures = app(CaptureDispatcher::class);
    $capture = function () use ($captures): void {
        foreach (range(1, 100) as $number) {
            $captures->dispatch(new HandleJavaScriptErrorJob(['context' => array_fill(0, 9_900, [1])]), isQueued: false);
        }
    };
    DB::transaction($capture);
    DB::beginTransaction();
    $capture();
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    DB::commit();

    // The buffer takes 48 MB of it. A group as large as that would not fit beside it.
    expect(memory_get_peak_usage() - $before)->toBeLessThan(75_000_000)
        ->and((new RanetraceBatchBuffer)->count('javascript_errors'))->toBeGreaterThan(5)
        ->and(internalLogText())->toContain('in one transaction, oldest dropped')
        ->not->toContain('Failed to buffer');
});

test('each transaction has a limit of its own', function (): void {
    bufferInTheDatabase();
    Config::set('ranetrace.batch.max_buffer_size', 3);

    foreach (range(1, 2) as $transaction) {
        DB::transaction(function () use ($transaction): void {
            foreach (range(1, 4) as $number) {
                Log::channel('ranetrace')->error("line {$transaction}.{$number}");
            }
        });
    }

    expect(bufferedMessages())->toBe(['line 2.2', 'line 2.3', 'line 2.4'])
        ->and(mb_substr_count(internalLogText(), 'in one transaction, oldest dropped'))->toBe(2);
});

test('a transaction that rolls back queues as many jobs again as a buffer holds', function (): void {
    DatabaseTables::useQueue();
    Config::set('ranetrace.batch.max_buffer_size', 3);

    DB::beginTransaction();
    foreach (range(1, 6) as $number) {
        Log::channel('ranetrace')->error('line '.$number);
    }

    expect(DB::table('jobs')->count())->toBe(6);

    DB::rollBack();
    arrivedErrorsAndLogs();

    expect(bufferedMessages())->toBe(['line 1', 'line 2', 'line 3'])
        ->and(mb_substr_count(internalLogText(), 'in one transaction, later ones are lost if it rolls back'))->toBe(1);
});

test('a transaction that commits queues every job past the limit', function (): void {
    DatabaseTables::useQueue();
    Config::set('ranetrace.batch.max_buffer_size', 3);

    DB::transaction(function (): void {
        foreach (range(1, 6) as $number) {
            Log::channel('ranetrace')->error('line '.$number);
        }
    });

    expect(DB::table('jobs')->count())->toBe(6);
});

test('the memory a long transaction takes for its queued jobs is bounded', function (): void {
    DatabaseTables::useQueue();
    DB::statement('create trigger discard after insert on jobs begin delete from jobs; end');
    // In debug mode Laravel's own error page listens, and keeps the last hundred queries.
    Event::forget(QueryExecuted::class);
    $captures = app(CaptureDispatcher::class);
    $before = memory_get_usage();

    DB::beginTransaction();
    foreach (range(1, 200) as $number) {
        $captures->dispatch(new HandleLogJob(['message' => $number.str_repeat('x', 100_000)]), isQueued: true);
    }

    gc_collect_cycles();

    expect(memory_get_usage() - $before)->toBeLessThan((int) (RanetraceBatchBuffer::MAX_BUFFER_BYTES * 1.2));

    DB::rollBack();
});

test('a transaction with many savepoints keeps one callback for each open transaction', function (): void {
    DatabaseTables::useQueue();

    DB::beginTransaction();
    DB::beginTransaction();
    foreach (range(1, 5) as $number) {
        captureErrorAndLog();
    }

    $callbacks = app('db.transactions')->callbackApplicableTransactions()
        ->map(fn (DatabaseTransactionRecord $transaction): int => count($transaction->getCallbacksForRollback()))
        ->all();
    DB::rollBack(0);

    expect($callbacks)->toBe([1, 1])
        ->and(arrivedErrorsAndLogs())->toBe(['errors' => 5, 'logs' => 5]);
});

test('jobs of a rolled back savepoint are queued again, and those of its committed neighbours are not', function (): void {
    DatabaseTables::useQueue();

    DB::transaction(function (): void {
        DB::transaction(fn () => Log::channel('ranetrace')->error('committed'));
        DB::beginTransaction();
        DB::transaction(fn () => Log::channel('ranetrace')->error('committed in the rolled back one'));
        Log::channel('ranetrace')->error('rolled back');
        DB::rollBack();
        Log::channel('ranetrace')->error('outer');
    });
    arrivedErrorsAndLogs();

    expect(bufferedMessages())->toEqualCanonicalizing(['committed', 'committed in the rolled back one', 'rolled back', 'outer']);
});

/*
 * The callbacks of a transaction do not always run: one of the application's
 * that throws skips the ones after it, and Laravel 12.10 runs none when the
 * commit itself fails.
 */
test('what a transaction ended without releasing is written when the application terminates', function (): void {
    bufferInTheDatabase();
    Route::get('/order', function (): string {
        try {
            DB::transaction(function (): void {
                DB::afterCommit(fn () => throw new LogicException);
                captureErrorAndLog();
            });
        } catch (LogicException) {
        }

        return 'ordered';
    });

    $this->get('/order')->assertOk();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);
});

test('what a transaction ended without releasing is written after the next one on the connection', function (): void {
    bufferInTheDatabase();

    try {
        DB::transaction(function (): void {
            DB::afterCommit(fn () => throw new LogicException);
            Log::channel('ranetrace')->error('first');
        });
    } catch (LogicException) {
    }
    DB::transaction(fn () => Log::channel('ranetrace')->error('second'));

    expect(bufferedMessages())->toBe(['first', 'second']);
});

/*
 * An event whose transaction did not commit did not happen, and here nothing
 * but the transaction itself says so.
 */
test('an event of a transaction that ended without its callbacks arrives when it had committed', function (Closure $end, int $arrived): void {
    DB::connection()->setPdo(new class('sqlite::memory:') extends PDO
    {
        public bool $failNextCommit = false;

        public function commit(): bool
        {
            if ($this->failNextCommit) {
                $this->failNextCommit = false;
                $this->rollBack();

                throw new LogicException('the commit failed');
            }

            return parent::commit();
        }
    });
    bufferInTheDatabase();

    try {
        $end();
    } catch (LogicException) {
    }
    app()->terminate();

    expect(DB::transactionLevel())->toBe(0)
        ->and(arrivedEventsVisitsAndJavaScriptErrors()['events'])->toBe($arrived)
        ->and(arrivedErrorsAndLogs()['logs'])->toBe(1);
})->with([
    'committed' => [fn () => DB::transaction(function (): void {
        DB::afterCommit(fn () => throw new LogicException);
        Log::channel('ranetrace')->error('says why');
        Ranetrace::trackEvent('order_placed');
    }), 1],
    'rolled back' => [function (): void {
        DB::beginTransaction();
        DB::afterRollBack(fn () => throw new LogicException);
        Log::channel('ranetrace')->error('says why');
        Ranetrace::trackEvent('order_placed');
        DB::rollBack();
    }, 0],
    'failed to commit' => [fn () => DB::transaction(function (): void {
        Log::channel('ranetrace')->error('says why');
        Ranetrace::trackEvent('order_placed');
        DB::connection()->getPdo()->failNextCommit = true;
    }), 0],
]);

test('a transaction still open when a request or a job ends keeps nothing for the next one', function (Closure $endOfWork): void {
    bufferInTheDatabase();

    DB::beginTransaction();
    captureErrorAndLog('of the first');
    Ranetrace::trackEvent('order_placed');
    $endOfWork();

    expect(mb_substr_count(internalLogText(), 'A database transaction was left open'))->toBe(1)
        ->and(internalLogText())->toContain('"captures":3');

    Log::channel('ranetrace')->error('of the second');
    DB::rollBack();

    expect(bufferedMessages())->toBe(['of the second'])
        ->and(bufferedMessages('errors'))->toBe([])
        ->and(arrivedEventsVisitsAndJavaScriptErrors()['events'])->toBe(0);
})->with([
    'request' => [fn () => app(Kernel::class)->terminate(request(), response(''))],
    'job' => [function (): void {
        expect(Event::until(new Looping('database', 'default')))->toBeNull();
    }],
]);

test('a queue worker writes between two jobs what a transaction ended without releasing', function (): void {
    bufferInTheDatabase();

    try {
        DB::transaction(function (): void {
            DB::afterCommit(fn () => throw new LogicException);
            captureErrorAndLog();
        });
    } catch (LogicException) {
    }
    Event::until(new Looping('database', 'default'));

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);
});

test('the transaction a test case wraps around each test holds nothing', function (): void {
    // It never ends in the test, so what waited for it would never arrive.
    $transactions = new TestDatabaseTransactionsManager(['app']);
    app()->instance('db.transactions', $transactions);
    DB::connection()->setTransactionManager($transactions);
    bufferInTheDatabase();

    DB::beginTransaction();
    captureErrorAndLog();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);

    DB::transaction(function (): void {
        captureErrorAndLog();

        expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);
    });

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 2, 'logs' => 2]);

    DB::rollBack();
});

test('a buffer whose transaction the server ended is written to at once', function (): void {
    bufferInTheDatabase();

    DB::beginTransaction();
    DB::connection()->getPdo()->rollBack();
    captureErrorAndLog();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);

    DB::rollBack();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1]);
});
