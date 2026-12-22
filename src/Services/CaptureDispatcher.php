<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Services;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\FailoverQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Ranetrace\Laravel\Jobs\BaseRanetraceJob;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Throwable;

/**
 * Hands a capture over so that it arrives when it should, given the database
 * transaction it was captured in.
 *
 * What the application undoes in a rollback, it undoes because something went
 * wrong, and an error or a log line is what says so: it arrives whatever the
 * transaction does. An event, a visit or a JavaScript error is part of the
 * undone work itself and goes with it, as Laravel's own jobs do. Which of the
 * two a job is, {@see BaseRanetraceJob::outlivesRollback()} says.
 */
final class CaptureDispatcher
{
    /**
     * How many held captures are written at once. Each write reads and stores
     * the whole buffer, so a full hold, which the application's commit waits
     * for, takes twenty of them. A write that fails costs only its own group.
     */
    private const int GROUP_SIZE = 250;

    /**
     * A write that fails after more seconds than this is one of a store that
     * is down, where the next would keep the application waiting as long.
     */
    private const float SLOW_FAILURE_SECONDS = 1.0;

    /**
     * What is held for the open transaction of a connection, by its name.
     *
     * @var array<string, HeldCaptures>
     */
    private array $held = [];

    /**
     * Queue the job, or run it at once. One that outlives a rollback does not
     * wait for a commit, and is dispatched again after a rollback that undid
     * what it wrote. May throw what the dispatch throws.
     *
     * A job that runs at once and would write to the buffer inside a
     * transaction does not run. Its item waits for the end of the outermost
     * one, and is written together with the others that did. The buffer is one
     * value that every process reads and writes, and a transaction may go on
     * reading it as it was at its first query, as on MySQL. Written from there,
     * it would bring back items that were sent since and lose those of other
     * processes. Its lock would also keep every other process waiting.
     */
    public function dispatch(BaseRanetraceJob $job, bool $isQueued): void
    {
        if ($job->outlivesRollback()) {
            $job->beforeCommit();
        }

        $connection = self::openTransactionConnection($job, $isQueued);

        if ($connection !== null && self::runsAtOnce($job, $isQueued)) {
            $this->heldFor($connection)->hold($job, $job->outlivesRollback() ? null : self::openTransactions($connection)->last());

            return;
        }

        try {
            if ($isQueued) {
                dispatch($job);
            } else {
                dispatch_sync($job);
            }
        } finally {
            // Also when the dispatch failed, because a transaction in which a
            // query failed can refuse the job, as on Postgres. MySQL ends the
            // transaction itself on a deadlock and on a schema change, and PDO
            // knows about a deadlock only once a later query succeeded. What
            // was written then stays, whatever Laravel rolls back.
            $innermost = $job->outlivesRollback() && $connection !== null && self::isTransactionOpen($connection)
                ? self::openTransactions($connection)->last()
                : null;

            if ($innermost !== null) {
                $this->heldFor($connection)->keepCopy($job, $innermost);
            }
        }
    }

    /**
     * Let go of everything that still waits, at the end of a request, a
     * command or a queued job.
     *
     * A transaction can end without its callbacks: one of the application's
     * that throws skips the ones after it, and Laravel 12.10 runs none when
     * the commit itself fails. What waited for it is written now, apart from
     * what goes with it when it did not commit. A transaction that is still
     * open here is one nobody ended. What waits for it is dropped, because it
     * can only be written inside it, and held any longer it would end up in
     * the work of the next request or job. The copies of queued jobs go too,
     * since nothing says whether the transaction kept the jobs.
     */
    public function releaseAll(): void
    {
        foreach ($this->held as $name => $held) {
            unset($this->held[$name]);

            if (! self::isLeftOpen($held->connection)) {
                // Laravel takes a transaction off this list before the
                // callbacks of a commit, and after those of a rollback.
                if (app('db.transactions')->getPendingTransactions()->containsStrict($held->transaction)) {
                    $held->dropWaitingIn($held->transaction);
                }

                $this->release($held);

                continue;
            }

            $dropped = $held->discard();

            if ($dropped > 0) {
                InternalLogger::warning('A database transaction was left open, the captures that waited for it are dropped', [
                    'connection' => $name,
                    'captures' => $dropped,
                ]);
            }
        }
    }

    /**
     * How many captures wait for a transaction to end.
     */
    public function countWaiting(): int
    {
        return array_sum(array_map(fn (HeldCaptures $held): int => $held->countWaiting(), $this->held));
    }

    /**
     * The open transactions of the connection, outermost first. The one a test
     * case of the application's wraps around each test is not among them.
     *
     * @return Collection<int, DatabaseTransactionRecord>
     */
    private static function openTransactions(Connection $connection): Collection
    {
        return app('db.transactions')->callbackApplicableTransactions()
            ->filter(fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection->getName());
    }

    /**
     * Whether a write on the connection is inside a transaction. The server
     * can end one that Laravel still counts, and while its callbacks run
     * Laravel still lists one that ended.
     */
    private static function isTransactionOpen(Connection $connection): bool
    {
        return $connection->transactionLevel() > 0
            && $connection->getPdo()->inTransaction()
            && app()->bound('db.transactions')
            && self::openTransactions($connection)->isNotEmpty();
    }

    /**
     * Whether the connection still has its transaction when the work around it
     * is over. One that cannot say so has none to write in either.
     */
    private static function isLeftOpen(Connection $connection): bool
    {
        try {
            return self::isTransactionOpen($connection);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * The connection the dispatch writes to, when that write is inside a
     * transaction. Null when it is not, and when this cannot be found out: the
     * dispatch goes on, and holds unless a transaction rolls back.
     */
    private static function openTransactionConnection(BaseRanetraceJob $job, bool $isQueued): ?Connection
    {
        try {
            $connection = self::writtenConnection($job, $isQueued);

            return $connection !== null && self::isTransactionOpen($connection) ? $connection : null;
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
    private static function writtenConnection(BaseRanetraceJob $job, bool $isQueued): ?Connection
    {
        if (! self::runsAtOnce($job, $isQueued)) {
            $queue = self::queueOf($job, $isQueued);

            return $queue instanceof DatabaseQueue ? $queue->getDatabase() : null;
        }

        $store = BatchConfig::cacheStore()->getStore();
        $connection = $store instanceof DatabaseStore ? $store->getConnection() : null;

        return $connection instanceof Connection ? $connection : null;
    }

    /**
     * Whether the dispatch runs the job before it returns, which writes the
     * buffer. The queues that extend `SyncQueue` run it later, and so does a
     * `sync` one with `after_commit`, where Laravel itself waits for the commit.
     */
    private static function runsAtOnce(BaseRanetraceJob $job, bool $isQueued): bool
    {
        $queue = self::queueOf($job, $isQueued);

        return $queue::class === SyncQueue::class
            && ! ($job->afterCommit ?? config("queue.connections.{$queue->getConnectionName()}.after_commit") ?? false);
    }

    /**
     * The queue the job goes to. One that is not queued goes to `sync` too.
     */
    private static function queueOf(BaseRanetraceJob $job, bool $isQueued): QueueContract
    {
        return self::firstQueue(Queue::connection($isQueued ? BatchConfig::jobConnectionName($job) : 'sync'));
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

    /**
     * What is held for the open transaction of $connection, with a callback on
     * each of its transactions. One on the innermost is not enough: on Laravel
     * 12.10 the rollback of an outer transaction skips the callbacks of an
     * inner one that had committed.
     */
    private function heldFor(Connection $connection): HeldCaptures
    {
        $name = (string) $connection->getName();
        $transactions = self::openTransactions($connection);
        $outermost = $transactions->firstOrFail();
        $earlier = $this->held[$name] ?? null;
        $held = $earlier;

        if ($held?->transaction !== $outermost) {
            $held = $this->held[$name] = new HeldCaptures($connection, $outermost);
            $outermost->addCallback(fn () => $this->release($held));
        }

        foreach ($transactions as $transaction) {
            if ($held->watch($transaction)) {
                $transaction->addCallbackForRollback(fn () => $this->afterRollback($held, $transaction));
            }
        }

        // The transaction before this one ended without its callbacks. What
        // waited for it now waits for this one.
        if ($earlier !== null && $earlier !== $held) {
            $this->release($earlier);
        }

        return $held;
    }

    private function afterRollback(HeldCaptures $held, DatabaseTransactionRecord $transaction): void
    {
        $held->dropWaitingIn($transaction);

        foreach ($held->takeQueuedIn($transaction) as $job) {
            $this->queueAgain($job);
        }

        if ($transaction === $held->transaction) {
            $this->release($held);
        }
    }

    /**
     * Write what waited for a transaction that ended, and let go of the rest.
     * The application's commit or rollback goes on after this, so nothing is
     * thrown, and a buffer that keeps it waiting is given up on.
     */
    private function release(HeldCaptures $held): void
    {
        $name = (string) $held->connection->getName();

        if (($this->held[$name] ?? null) === $held) {
            unset($this->held[$name]);
        }

        $notStored = 0;
        $reason = null;
        $givenUp = [];

        foreach ($held->takeWaiting(self::GROUP_SIZE) as $jobs) {
            $class = $jobs[0]::class;

            if (isset($givenUp[$class])) {
                $notStored += count($jobs);

                continue;
            }

            $startedAt = now();

            try {
                if ($this->holdAgain($held->connection, $jobs) || BaseRanetraceJob::bufferTogether(app(RanetraceBatchBuffer::class), $jobs)) {
                    continue;
                }

                // A `database` store throws when it refuses a write, so this
                // is the lock, and the wait for it is over.
                $reason ??= 'the lock of the buffer was not free in time';
                $givenUp[$class] = true;
            } catch (Throwable $exception) {
                $reason ??= $exception->getMessage();

                if ($startedAt->diffInSeconds(now()) > self::SLOW_FAILURE_SECONDS) {
                    $givenUp[$class] = true;
                }
            }

            $notStored += count($jobs);
        }

        $held->discard();

        if ($notStored > 0) {
            InternalLogger::error('Failed to buffer captures held for their transaction', [
                'connection' => $name,
                'not_stored' => $notStored,
                'exception' => $reason,
            ]);
        }
    }

    /**
     * Hold the jobs for the transaction the connection is in by now, if any:
     * a callback or a listener of the application may have opened one since
     * the last ended. No rollback of that one undoes what they report.
     *
     * @param  non-empty-list<BaseRanetraceJob>  $jobs
     */
    private function holdAgain(Connection $connection, array $jobs): bool
    {
        if (! self::isTransactionOpen($connection)) {
            return false;
        }

        $held = $this->heldFor($connection);

        foreach ($jobs as $job) {
            $held->hold($job);
        }

        return true;
    }

    /**
     * Queue from the application's own rollback, which must go on whatever
     * happens here. An inner transaction that rolled back leaves the outer
     * ones open, and dispatch() keeps a copy of the job for those again.
     */
    private function queueAgain(BaseRanetraceJob $job): void
    {
        try {
            $this->dispatch($job, isQueued: true);
        } catch (Throwable $exception) {
            InternalLogger::error('Failed to queue a capture again after a rollback', [
                'job_class' => $job::class,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
