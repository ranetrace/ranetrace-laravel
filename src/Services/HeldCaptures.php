<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Ranetrace\Laravel\Jobs\BaseRanetraceJob;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Support\ItemSize;
use WeakMap;

/**
 * The captures held for one database transaction, the outermost of its
 * connection: the jobs whose items wait for its end to be buffered, and copies
 * of the errors and log lines it queued, to queue again when it rolls back.
 *
 * They are in memory, so there is a limit: that of the buffer they go to, in
 * items and in bytes, for each type apart. More than a buffer holds would only
 * push itself out of it, and errors do not make way for log lines there either.
 * A job is held serialized, and counts for its {@see ItemSize}.
 *
 * @phpstan-type HeldJob array{job: string, size: int, transaction: ?DatabaseTransactionRecord, isQueued: bool}
 */
final class HeldCaptures
{
    /**
     * The most memory the jobs of one group take. They are in memory together
     * with the whole buffer, which is read to add them.
     */
    private const int MAX_GROUP_MEMORY_BYTES = 8_000_000;

    /**
     * By job class, oldest first. `transaction` is the innermost one the job
     * was captured in, whose rollback undoes a queued job and a waiting one
     * that goes with it. Null for a waiting job that no rollback undoes.
     *
     * @var array<class-string, list<HeldJob>>
     */
    private array $jobs = [];

    /**
     * @var array<class-string, int>
     */
    private array $bytes = [];

    private bool $isLimitLogged = false;

    /**
     * The transactions that say when they roll back.
     *
     * @var WeakMap<DatabaseTransactionRecord, true>
     */
    private WeakMap $watched;

    public function __construct(
        public readonly Connection $connection,
        public readonly DatabaseTransactionRecord $transaction,
    ) {
        $this->watched = new WeakMap;
    }

    /**
     * Mark a transaction as one that says when it rolls back. True the first
     * time.
     */
    public function watch(DatabaseTransactionRecord $transaction): bool
    {
        if (isset($this->watched[$transaction])) {
            return false;
        }

        return $this->watched[$transaction] = true;
    }

    /**
     * Hold a job until the transaction has ended, or until $undoneWith, when
     * given, has rolled back. Past the limit the oldest go.
     */
    public function hold(BaseRanetraceJob $job, ?DatabaseTransactionRecord $undoneWith = null): void
    {
        $this->add($job::class, [...self::serialized($job), 'transaction' => $undoneWith, 'isQueued' => false]);

        while ($this->isOverLimit($job::class)) {
            $oldest = array_shift($this->jobs[$job::class]);
            $this->bytes[$job::class] -= $oldest['size'] ?? 0;
            $this->logLimitOnce($job, 'Too many captures in one transaction, oldest dropped');
        }
    }

    /**
     * Keep a copy of a job that was queued in $transaction. Past the limit none
     * is kept, since the job itself is in the queue when nothing rolls back.
     */
    public function keepCopy(BaseRanetraceJob $job, DatabaseTransactionRecord $transaction): void
    {
        $serialized = self::serialized($job);

        if ($this->isOverLimit($job::class, 1, $serialized['size'])) {
            $this->logLimitOnce($job, 'Too many captures in one transaction, later ones are lost if it rolls back');

            return;
        }

        $this->add($job::class, [...$serialized, 'transaction' => $transaction, 'isQueued' => true]);
    }

    /**
     * Take out the jobs that wait, in groups of one class, of at most
     * $groupSize jobs and MAX_GROUP_MEMORY_BYTES, but at least one. Each class
     * comes oldest first.
     *
     * @return iterable<non-empty-list<BaseRanetraceJob>>
     */
    public function takeWaiting(int $groupSize): iterable
    {
        $group = [];
        $groupMemory = 0;

        foreach ($this->take(fn (array $held): bool => ! $held['isQueued']) as $job) {
            $memory = ItemSize::memory((array) $job);
            $isFull = count($group) >= $groupSize || $groupMemory + $memory > self::MAX_GROUP_MEMORY_BYTES;

            if ($group !== [] && ($isFull || $job::class !== $group[0]::class)) {
                yield $group;
                $group = [];
                $groupMemory = 0;
            }

            $group[] = $job;
            $groupMemory += $memory;
        }

        if ($group !== []) {
            yield $group;
        }
    }

    /**
     * Take out the copies of the jobs that went with $transaction when it
     * rolled back: those queued in it, and in the ones inside it, also when
     * those had committed.
     *
     * @return iterable<BaseRanetraceJob>
     */
    public function takeQueuedIn(DatabaseTransactionRecord $transaction): iterable
    {
        return $this->take(fn (array $held): bool => $held['isQueued'] && self::isUndoneWith($transaction, $held));
    }

    /**
     * Drop the waiting jobs that go with $transaction when it rolls back, by
     * the same rule as {@see takeQueuedIn()}.
     */
    public function dropWaitingIn(DatabaseTransactionRecord $transaction): void
    {
        $this->remove(fn (array $held): bool => ! $held['isQueued'] && self::isUndoneWith($transaction, $held));
    }

    /**
     * Drop everything, and say how many jobs still waited.
     */
    public function discard(): int
    {
        $waiting = $this->countWaiting();
        $this->jobs = $this->bytes = [];

        return $waiting;
    }

    public function countWaiting(): int
    {
        return count(array_filter(array_merge(...array_values($this->jobs)), fn (array $held): bool => ! $held['isQueued']));
    }

    /**
     * @return array{job: string, size: int}
     */
    private static function serialized(BaseRanetraceJob $job): array
    {
        $serialized = serialize($job);

        return ['job' => $serialized, 'size' => ItemSize::of((array) $job, mb_strlen($serialized, '8bit'))];
    }

    /**
     * @param  HeldJob  $held
     */
    private static function isUndoneWith(DatabaseTransactionRecord $transaction, array $held): bool
    {
        for ($capturedIn = $held['transaction']; $capturedIn !== null; $capturedIn = $capturedIn->parent) {
            if ($capturedIn === $transaction) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each job is made at the moment it is asked for, and its serialized form
     * is let go of then, so that few of them are in memory twice.
     *
     * @param  Closure(HeldJob): bool  $isTaken
     * @return iterable<BaseRanetraceJob>
     */
    private function take(Closure $isTaken): iterable
    {
        $newestFirst = array_reverse($this->remove($isTaken));

        while ($newestFirst !== []) {
            yield unserialize(array_pop($newestFirst));
        }
    }

    /**
     * @param  Closure(HeldJob): bool  $isRemoved
     * @return list<string> The removed jobs, serialized, each class oldest first.
     */
    private function remove(Closure $isRemoved): array
    {
        $removed = [];

        foreach ($this->jobs as $class => $jobs) {
            foreach ($jobs as $index => $held) {
                if ($isRemoved($held)) {
                    $removed[] = $held['job'];
                    $this->bytes[$class] -= $held['size'];
                    unset($jobs[$index]);
                }
            }

            $this->jobs[$class] = array_values($jobs);
        }

        return $removed;
    }

    /**
     * @param  class-string  $class
     * @param  HeldJob  $held
     */
    private function add(string $class, array $held): void
    {
        $this->jobs[$class][] = $held;
        $this->bytes[$class] = ($this->bytes[$class] ?? 0) + $held['size'];
    }

    /**
     * Whether the jobs of a class are past the limit, with $moreJobs of
     * $moreBytes added.
     *
     * @param  class-string  $class
     */
    private function isOverLimit(string $class, int $moreJobs = 0, int $moreBytes = 0): bool
    {
        return count($this->jobs[$class] ?? []) + $moreJobs > BatchConfig::maxBufferSize()
            || ($this->bytes[$class] ?? 0) + $moreBytes > RanetraceBatchBuffer::MAX_BUFFER_BYTES;
    }

    private function logLimitOnce(BaseRanetraceJob $job, string $message): void
    {
        if ($this->isLimitLogged) {
            return;
        }

        $this->isLimitLogged = true;

        InternalLogger::warning($message, [
            'job_class' => $job::class,
            'connection' => $this->connection->getName(),
            'max_items' => BatchConfig::maxBufferSize(),
            'max_bytes' => RanetraceBatchBuffer::MAX_BUFFER_BYTES,
        ]);
    }
}
