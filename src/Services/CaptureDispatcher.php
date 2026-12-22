<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Services;

use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Database\Connection;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\FailoverQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Queue;
use Ranetrace\Laravel\Jobs\HandleErrorJob;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Throwable;

/**
 * Hands a captured error or log line over so that it outlives the database
 * transaction it was captured in.
 *
 * What the application undoes in a rollback, it undoes because something went
 * wrong, and the error or the log line is what says so. Events and visits
 * describe the undone work itself and follow the transaction, so their jobs do
 * not come through here.
 */
final class CaptureDispatcher
{
    /**
     * Queue the job, or run it at once, without waiting for a commit. When a
     * rollback undoes what that wrote, the job is dispatched again after the
     * rollback. May throw what the dispatch throws.
     */
    public static function dispatch(HandleErrorJob|HandleLogJob $job, bool $isQueued): void
    {
        $job->beforeCommit();

        $connection = self::openTransactionConnection($job, $isQueued);
        $isSettled = $connection === null;

        // Before the dispatch, because a transaction in which a query failed
        // can refuse the write as well, as on Postgres.
        if ($connection !== null) {
            self::afterRollback($connection, function () use ($job, $isQueued, &$isSettled): void {
                if ($isSettled) {
                    return;
                }

                $isSettled = true;
                self::dispatchAgain($job, $isQueued);
            });
        }

        if ($isQueued) {
            dispatch($job);
        } else {
            dispatch_sync($job);
        }

        // MySQL ends the transaction itself on a deadlock and on a schema
        // change, and PDO knows about a deadlock only once a later query
        // succeeded. What was written then stays, whatever Laravel rolls back.
        if ($connection !== null && ! $connection->getPdo()->inTransaction()) {
            $isSettled = true;
        }
    }

    /**
     * Dispatch from the application's own rollback, which must go on whatever
     * happens here. An inner transaction that rolled back leaves the outer ones
     * open, and dispatch() holds the job against those again.
     */
    private static function dispatchAgain(HandleErrorJob|HandleLogJob $job, bool $isQueued): void
    {
        try {
            self::dispatch($job, $isQueued);
        } catch (Throwable $exception) {
            InternalLogger::error('Failed to queue a capture again after a rollback', [
                'job_class' => $job::class,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Call back when any open transaction of the connection rolls back. The
     * innermost alone is not enough: on Laravel 12.10 the rollback of an outer
     * transaction skips the callbacks of an inner one that had committed.
     */
    private static function afterRollback(Connection $connection, Closure $callback): void
    {
        app('db.transactions')->callbackApplicableTransactions()
            ->filter(fn (object $transaction): bool => $transaction->connection === $connection->getName() && self::takesRollbackCallbacks($transaction))
            ->each(fn (object $transaction) => $transaction->addCallbackForRollback($callback));
    }

    /**
     * Whether Laravel calls back after a rollback, which it does since 12.10.
     * Before that, what a rollback undoes is lost.
     */
    private static function takesRollbackCallbacks(object $transaction): bool
    {
        return method_exists($transaction, 'addCallbackForRollback');
    }

    /**
     * The connection the dispatch writes to, when that write is inside a
     * transaction. Null when it is not, and when this cannot be found out: the
     * dispatch goes on, and holds unless a transaction rolls back.
     */
    private static function openTransactionConnection(HandleErrorJob|HandleLogJob $job, bool $isQueued): ?Connection
    {
        try {
            $connection = self::writtenConnection($job, $isQueued);

            return $connection !== null
                && $connection->transactionLevel() > 0
                && $connection->getPdo()->inTransaction()
                && app()->bound('db.transactions') ? $connection : null;
        } catch (Throwable $exception) {
            InternalLogger::warning('Could not guard a capture against a rollback', [
                'job_class' => $job::class,
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The database connection the dispatch writes to before it returns: the
     * one of the job's queue, or of the buffer when the job runs at once. Null
     * when it writes to none, and for `deferred` and `background`, which run
     * the job outside the transaction.
     */
    private static function writtenConnection(HandleErrorJob|HandleLogJob $job, bool $isQueued): ?Connection
    {
        if ($isQueued) {
            $queue = self::firstQueue(Queue::connection(BatchConfig::jobConnectionName($job)));

            if ($queue instanceof DatabaseQueue) {
                return $queue->getDatabase();
            }

            if ($queue::class !== SyncQueue::class) {
                return null;
            }
        }

        $store = BatchConfig::cacheStore()->getStore();
        $connection = $store instanceof DatabaseStore ? $store->getConnection() : null;

        return $connection instanceof Connection ? $connection : null;
    }

    /**
     * The queue a failover connection tries first, which takes the job unless
     * it is down. Any other queue is itself.
     */
    private static function firstQueue(QueueContract $queue): QueueContract
    {
        return $queue instanceof FailoverQueue
            ? self::firstQueue($queue->manager->connection($queue->connections[0]))
            : $queue;
    }
}
