<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Ranetrace\Laravel\Ranetrace;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\Core;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Php\Support\ItemByteBudget;
use Throwable;

/**
 * Base class for all Ranetrace jobs providing common functionality.
 */
abstract class BaseRanetraceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Seconds to wait before re-attempting a capture job whose item was not
     * buffered, giving a contended lock time to clear.
     */
    protected const int BUFFER_RETRY_DELAY = 5;

    /**
     * Total attempts for a capture job. Lets it re-queue an item a couple of
     * times when the buffer does not take it, instead of dropping it on the
     * first miss. Bounded so a permanently stuck lock or a broken cache store
     * cannot loop a job forever.
     */
    public int $tries = 3;

    /**
     * Get the config path for this job type.
     */
    abstract protected function getConfigPath(): string;

    /**
     * The buffer type this job's items are written to, such as `errors`. The
     * per-item budget decides by it whether an item takes the error path.
     */
    abstract protected function bufferType(): string;

    /**
     * Get the allowed keys for payload filtering.
     *
     * @return array<int, string>
     */
    abstract protected function getAllowedKeys(): array;

    /**
     * The item this job buffers: the captured data held to the allowed keys
     * and the per-item byte budget, or null when it is over that budget.
     *
     * @return array<string, mixed>|null
     */
    abstract public function bufferedItem(): ?array;

    /**
     * Hand the captured item to the buffer. May throw: handle() catches.
     * Nothing is sent from here, the batch job does that.
     */
    abstract protected function capture(RanetraceBatchBuffer $buffer): void;

    /**
     * Buffer the items of several jobs of one class in one write, in place of
     * running each. May throw what the buffer throws.
     *
     * It is here because {@see Ranetrace::isOwnJobRunning()} knows the
     * package's own work by a frame of a job class. Without one, a query or
     * cache listener of the application that logs would capture this write.
     *
     * @param  non-empty-list<BaseRanetraceJob>  $jobs
     * @return bool What {@see RanetraceBatchBuffer::addItems()} answers.
     */
    public static function bufferTogether(RanetraceBatchBuffer $buffer, array $jobs): bool
    {
        $items = array_map(fn (BaseRanetraceJob $job): ?array => $job->bufferedItem(), $jobs);

        return $buffer->addItems($jobs[0]->bufferType(), array_values(array_filter($items, is_array(...))));
    }

    /**
     * Whether what this job reports stays true when the database transaction
     * it was captured in rolls back. An error and a log line do: they say why.
     * What describes the undone work itself did not happen.
     */
    public function outlivesRollback(): bool
    {
        return false;
    }

    /**
     * Buffer the captured item, and let no failure out to a queue worker. The
     * worker reports what leaves a job through the application's exception
     * handler and log. Ranetrace captures from both, and that item's own job
     * would fail for the same reason, such as a cache store without its
     * locks table.
     *
     * A job that runs at once throws to the code that captured the item, which
     * catches it: the JavaScript error endpoint answers with a 500 by it.
     */
    public function handle(RanetraceBatchBuffer $buffer): void
    {
        try {
            $this->capture($buffer);
        } catch (Throwable $exception) {
            if ($this->job === null || $this->job instanceof SyncJob) {
                throw $exception;
            }

            $this->releaseOrFail($exception);
        }
    }

    /**
     * Handle job failure after all retries exhausted.
     * Logs to 'ranetrace_internal' channel to prevent infinite error loops (never logs to Ranetrace).
     */
    public function failed(Throwable $exception): void
    {
        InternalLogger::critical('Ranetrace job failed after all retries', [
            'job_class' => static::class,
            'exception' => $exception->getMessage(),
        ]);
    }

    /**
     * Try again while attempts are left, as for an item the buffer did not
     * take. After the last one the job fails without throwing, so it is in the
     * application's failed jobs, where `queue:retry` finds it.
     */
    protected function releaseOrFail(Throwable $exception): void
    {
        if ($this->attempts() >= $this->tries) {
            $this->fail($exception);

            return;
        }

        InternalLogger::warning('Ranetrace job failed and is tried again', [
            'job_class' => static::class,
            'exception' => $exception->getMessage(),
        ]);

        $this->release(self::BUFFER_RETRY_DELAY);
    }

    /**
     * Buffer a captured item, re-queuing this job if the buffer lock could not
     * be acquired within its wait window or the cache store refused the write.
     *
     * The buffer already blocks briefly for the lock, so a miss there is rare
     * (effectively only a stuck/crashed holder), and a store that refuses a
     * buffer over its size limit takes it again once a drain has made it
     * smaller. The attempt cap ($tries) bounds the retries so a permanently
     * stuck lock cannot loop the job forever, at which point the item is
     * dropped, and the internal log says why, matching the package's
     * "lose data before crashing the host" contract. release() never throws into
     * the host (and is a no-op for inline/sync dispatch).
     *
     * A null payload is an item {@see ItemByteBudget::cap()} already dropped
     * for being irreducibly over budget; there is nothing left to buffer or
     * retry.
     *
     * @param  array<string, mixed>|null  $payload
     * @return bool True when the item is in the buffer.
     */
    protected function bufferOrRelease(RanetraceBatchBuffer $buffer, ?array $payload): bool
    {
        if ($payload === null) {
            return false;
        }

        if ($buffer->addItem($this->bufferType(), $payload)) {
            return true;
        }

        if ($this->attempts() < $this->tries) {
            $this->release(self::BUFFER_RETRY_DELAY);
        }

        return false;
    }

    /**
     * The item to buffer: the data held to the allowed keys, then to the
     * per-item byte budget through the shared core, so both SDKs shrink or
     * drop the same item identically. Values arriving here have already been
     * scrubbed, so shrinking them cannot expose a secret past a redaction. The
     * order of the shrink steps is described at {@see ItemByteBudget::cap()}.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null Null when the item is irreducibly over budget and must not be buffered.
     */
    protected function filterPayload(array $data): ?array
    {
        return Core::itemByteBudget()->cap(
            $this->bufferType(),
            collect($data)
                ->only($this->getAllowedKeys())
                ->toArray()
        );
    }

    /**
     * Assign the job to the feature's queue, or to the connection's default
     * queue when none is named.
     */
    protected function assignQueue(): void
    {
        $this->onQueue(BatchConfig::featureQueueName($this->getConfigPath()));
    }
}
