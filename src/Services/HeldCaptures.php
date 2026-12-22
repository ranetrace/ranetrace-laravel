<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Ranetrace\Laravel\Jobs\HandleErrorJob;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;

/**
 * The errors and log lines held for one database transaction, the outermost of
 * its connection.
 *
 * They wait in memory, so there is a limit: that of the buffer they go to, in
 * items and in bytes, for each type apart. More than a buffer holds would only
 * push itself out of it, and errors do not make way for log lines there either.
 * A job is held serialized, so that the memory it takes is what is counted.
 */
final class HeldCaptures
{
    /**
     * Jobs that have not run, by class, oldest first.
     *
     * @var array<class-string, list<string>>
     */
    private array $jobs = [];

    /**
     * @var array<class-string, int>
     */
    private array $bytes = [];

    private bool $isLimitLogged = false;

    public function __construct(
        public readonly Connection $connection,
        public readonly DatabaseTransactionRecord $transaction,
    ) {}

    /**
     * Hold a job until the transaction has ended. Past the limit the oldest go.
     */
    public function hold(HandleErrorJob|HandleLogJob $job): void
    {
        $serialized = serialize($job);
        $this->jobs[$job::class][] = $serialized;
        $this->bytes[$job::class] = ($this->bytes[$job::class] ?? 0) + mb_strlen($serialized, '8bit');

        while (count($this->jobs[$job::class]) > BatchConfig::maxBufferSize() || $this->bytes[$job::class] > RanetraceBatchBuffer::MAX_BUFFER_BYTES) {
            $this->bytes[$job::class] -= mb_strlen((string) array_shift($this->jobs[$job::class]), '8bit');
            $this->logLimitOnce($job, 'Too many captures in one transaction, oldest dropped');
        }
    }

    /**
     * Drop every job, and say how many there were.
     */
    public function discard(): int
    {
        $count = array_sum(array_map(count(...), $this->jobs));
        $this->jobs = $this->bytes = [];

        return $count;
    }

    /**
     * Take every job out, each at the moment it is asked for, so its memory is
     * free again before the next one runs.
     *
     * @return iterable<HandleErrorJob|HandleLogJob>
     */
    public function take(): iterable
    {
        $jobsByClass = $this->jobs;
        $this->jobs = $this->bytes = [];

        foreach (array_keys($jobsByClass) as $class) {
            $newestFirst = array_reverse($jobsByClass[$class]);
            unset($jobsByClass[$class]);

            while ($newestFirst !== []) {
                yield unserialize(array_pop($newestFirst));
            }
        }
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
