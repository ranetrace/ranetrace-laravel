<?php

declare(strict_types=1);

use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Ranetrace\Laravel\Facades\Ranetrace;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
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
 * Work the queue until it is empty and return how many errors and log lines
 * are in the buffer.
 *
 * @return array{errors: int, logs: int}
 */
function arrivedErrorsAndLogs(): array
{
    while (Queue::connection()->totalSize() > 0) {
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
