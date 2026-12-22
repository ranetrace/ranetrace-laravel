<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager as TestDatabaseTransactionsManager;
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
use Ranetrace\Laravel\Facades\Ranetrace;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Services\CaptureDispatcher;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Tests\DatabaseTables;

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
    Config::set('ranetrace.errors.queue', false);
    Config::set('ranetrace.logging.queue', false);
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
 * The transactions one error and one log line are captured in, by name.
 *
 * @return array<string, Closure(): void>
 */
function transactionsAroundACapture(): array
{
    return [
        'that commits' => fn () => DB::transaction(fn () => captureErrorAndLog()),
        'that rolls back' => fn () => DB::transaction(function (): never {
            captureErrorAndLog();
            throw new LogicException;
        }),
        'nested, that rolls back in one that commits' => fn () => DB::transaction(function (): void {
            try {
                DB::transaction(function (): never {
                    captureErrorAndLog();
                    throw new LogicException;
                });
            } catch (LogicException) {
            }
        }),
        'nested, that commits in one that rolls back' => fn () => DB::transaction(function (): never {
            DB::transaction(fn () => captureErrorAndLog());
            throw new LogicException;
        }),
        'nested, where both roll back' => fn () => DB::transaction(fn () => DB::transaction(function (): never {
            captureErrorAndLog();
            throw new LogicException;
        })),
        'three deep, rolled back at once' => function (): void {
            DB::beginTransaction();
            DB::beginTransaction();
            DB::beginTransaction();
            captureErrorAndLog();
            DB::rollBack(0);
        },
        'three deep, rolled back two levels and committed' => function (): void {
            DB::beginTransaction();
            DB::beginTransaction();
            DB::beginTransaction();
            captureErrorAndLog();
            DB::rollBack(1);
            DB::commit();
        },
        'on another connection, that rolls back' => function (): void {
            DatabaseTables::addConnection('other');
            DB::connection('other')->transaction(function (): never {
                captureErrorAndLog();
                throw new LogicException;
            });
        },
        'around one of another connection that commits' => function (): void {
            DatabaseTables::addConnection('other');
            DB::transaction(function (): never {
                DB::connection('other')->transaction(fn () => captureErrorAndLog());
                throw new LogicException;
            });
        },
        'inside one of another connection that rolls back' => function (): void {
            DatabaseTables::addConnection('other');
            DB::connection('other')->transaction(function (): never {
                DB::transaction(fn () => captureErrorAndLog());
                throw new LogicException;
            });
        },
    ];
}

test('an error and a log line captured in a transaction arrive once', function (string $capturePath, string $transaction): void {
    databaseCapturePaths()[$capturePath]();

    try {
        transactionsAroundACapture()[$transaction]();
    } catch (LogicException) {
    }

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 1, 'logs' => 1])
        ->and(DB::transactionLevel())->toBe(0);
})->with(array_keys(databaseCapturePaths()))->with(array_keys(transactionsAroundACapture()));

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

test('nothing is read from or written to the buffer while a transaction is open on its connection', function (Closure $end): void {
    bufferInTheDatabase();
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });

    DB::beginTransaction();
    captureErrorAndLog();
    DB::beginTransaction();
    captureErrorAndLog();
    DB::rollBack();

    expect($queries)->toBe(0);

    $end();

    expect(arrivedErrorsAndLogs())->toBe(['errors' => 2, 'logs' => 2]);
})->with([
    'commit' => [fn () => DB::commit()],
    'rollback' => [fn () => DB::rollBack()],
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

test('a transaction still open when a request or a job ends keeps nothing for the next one', function (Closure $endOfWork): void {
    bufferInTheDatabase();

    DB::beginTransaction();
    captureErrorAndLog('of the first');
    $endOfWork();

    expect(mb_substr_count(internalLogText(), 'A database transaction was left open'))->toBe(1)
        ->and(internalLogText())->toContain('"captures":2');

    Log::channel('ranetrace')->error('of the second');
    DB::rollBack();

    expect(bufferedMessages())->toBe(['of the second'])
        ->and(bufferedMessages('errors'))->toBe([]);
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
