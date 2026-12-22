<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Ranetrace\Laravel\Jobs\HandleErrorJob;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use WeakMap;

/**
 * The errors and log lines held for one database transaction, the outermost of
 * its connection: the jobs whose items wait for its end to be buffered, and
 * copies of the ones it queued, to queue again when it rolls back.
 *
 * They are in memory, so there is a limit: that of the buffer they go to, in
 * items and in bytes, for each type apart. More than a buffer holds would only
 * push itself out of it, and errors do not make way for log lines there either.
 * A job is held serialized, so that the memory it takes is what is counted.
 *
 * @phpstan-type HeldJob array{job: string, queuedIn: ?DatabaseTransactionRecord}
 */
final class HeldCaptures
{
    /**
     * By job class, oldest first. `queuedIn` is the innermost transaction the
     * job was queued in, null for one that waits.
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
     * Hold a job until the transaction has ended. Past the limit the oldest go.
     */
    public function hold(HandleErrorJob|HandleLogJob $job): void
    {
        $this->add($job::class, serialize($job), null);

        while ($this->isOverLimit($job::class)) {
            $oldest = array_shift($this->jobs[$job::class]);
            $this->bytes[$job::class] -= mb_strlen($oldest['job'] ?? '', '8bit');
            $this->logLimitOnce($job, 'Too many captures in one transaction, oldest dropped');
        }
    }

    /**
     * Keep a copy of a job that was queued in $transaction. Past the limit none
     * is kept, since the job itself is in the queue when nothing rolls back.
     */
    public function keepCopy(HandleErrorJob|HandleLogJob $job, DatabaseTransactionRecord $transaction): void
    {
        $serialized = serialize($job);

        if ($this->isOverLimit($job::class, 1, mb_strlen($serialized, '8bit'))) {
            $this->logLimitOnce($job, 'Too many captures in one transaction, later ones are lost if it rolls back');

            return;
        }

        $this->add($job::class, $serialized, $transaction);
    }

    /**
     * Take out the jobs that wait, in groups of one class and at most
     * $groupSize jobs, each class oldest first.
     *
     * @return iterable<non-empty-list<HandleErrorJob|HandleLogJob>>
     */
    public function takeWaiting(int $groupSize): iterable
    {
        $group = [];

        foreach ($this->take(fn (?DatabaseTransactionRecord $queuedIn): bool => $queuedIn === null) as $job) {
            if ($group !== [] && (count($group) >= $groupSize || $job::class !== $group[0]::class)) {
                yield $group;
                $group = [];
            }

            $group[] = $job;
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
     * @return iterable<HandleErrorJob|HandleLogJob>
     */
    public function takeQueuedIn(DatabaseTransactionRecord $transaction): iterable
    {
        return $this->take(function (?DatabaseTransactionRecord $queuedIn) use ($transaction): bool {
            while ($queuedIn !== null && $queuedIn !== $transaction) {
                $queuedIn = $queuedIn->parent;
            }

            return $queuedIn === $transaction;
        });
    }

    /**
     * Drop everything, and say how many jobs still waited.
     */
    public function discard(): int
    {
        $waiting = array_filter(array_merge(...array_values($this->jobs)), fn (array $held): bool => $held['queuedIn'] === null);
        $this->jobs = $this->bytes = [];

        return count($waiting);
    }

    /**
     * Each job is made at the moment it is asked for, and its serialized form
     * is let go of then, so that few of them are in memory twice.
     *
     * @param  Closure(?DatabaseTransactionRecord): bool  $isTaken
     * @return iterable<HandleErrorJob|HandleLogJob>
     */
    private function take(Closure $isTaken): iterable
    {
        $newestFirst = [];

        foreach ($this->jobs as $class => $jobs) {
            foreach ($jobs as $index => $held) {
                if ($isTaken($held['queuedIn'])) {
                    $newestFirst[] = $held['job'];
                    $this->bytes[$class] -= mb_strlen($held['job'], '8bit');
                    unset($jobs[$index]);
                }
            }

            $this->jobs[$class] = array_values($jobs);
        }

        unset($jobs, $held);
        $newestFirst = array_reverse($newestFirst);

        while ($newestFirst !== []) {
            yield unserialize(array_pop($newestFirst));
        }
    }

    /**
     * @param  class-string  $class
     */
    private function add(string $class, string $job, ?DatabaseTransactionRecord $queuedIn): void
    {
        $this->jobs[$class][] = ['job' => $job, 'queuedIn' => $queuedIn];
        $this->bytes[$class] = ($this->bytes[$class] ?? 0) + mb_strlen($job, '8bit');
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

    private function logLimitOnce(HandleErrorJob|HandleLogJob $job, string $message): void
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
