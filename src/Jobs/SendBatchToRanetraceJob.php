<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Ranetrace\Laravel\Services\RanetraceApiClient;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Php\Http\BatchOutcome;
use Ranetrace\Php\Http\PauseScope;
use Ranetrace\Php\Http\ResponsePolicy;
use Throwable;

/**
 * @phpstan-import-type ApiResult from RanetraceApiClient
 */
class SendBatchToRanetraceJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Cache key prefix for the per-type "last successful batch" timestamp,
     * read by ranetrace:status to detect a stalled/unscheduled work command.
     */
    public const string LAST_BATCH_PREFIX = 'ranetrace:last_batch:';

    /**
     * The reason of a pause after a 200 that did not come from the API.
     */
    public const string UNRECOGNISED = 'unrecognised';

    /**
     * The most items one batch request carries, the envelope contract's
     * `max_items_per_batch`.
     */
    public const int MAX_BATCH_ITEMS = 1000;

    /**
     * Soft byte budget for one batch request. The API hard-limits requests to
     * 5MB; we trim to ~4.5MB and return the rest to the buffer, leaving
     * headroom for the JSON envelope so an oversize 413 (whole-batch discard +
     * 15-min pause) is impossible. Single items are bounded separately, by the
     * shared core's `ItemByteBudget`. What a batch takes in memory is bounded by
     * {@see RanetraceBatchBuffer::MAX_BUFFER_BYTES}, as it comes from one buffer.
     */
    protected const int MAX_BATCH_BYTES = 4_500_000;

    /**
     * Total attempts: 1 initial + 3 retries. With the backoff() of 60/300/900s
     * they span 21 minutes, after which the job takes the pause that
     * `contract/responses.json` in `ranetrace/ranetrace-php` gives a transient
     * failure.
     */
    public int $tries = 4;

    /**
     * Keep the uniqueness lock alive across the full retry envelope (backoff
     * 60+300+900s plus per-attempt runtime) so a concurrent ranetrace:work run
     * cannot dispatch a duplicate batch job for the same type during a retry gap.
     */
    public int $uniqueFor = 1500;

    /** @var array<int, array{id: string, data: array, timestamp: int, size?: int}> */
    protected array $items = [];

    public function __construct(public string $type)
    {
        $this->onQueue(BatchConfig::queueName());
    }

    /**
     * Get the unique ID for the job.
     */
    public function uniqueId(): string
    {
        return "ranetrace:batch:{$this->type}";
    }

    /**
     * The store the uniqueness lock lives in: the batch store, which the
     * scheduler and every queue worker share. In the application's default
     * store, which may be a file on one machine, a worker elsewhere could not
     * free the lock the scheduler took, and the type would wait for $uniqueFor.
     */
    public function uniqueVia(): Repository
    {
        return BatchConfig::cacheStore();
    }

    /**
     * Without an ingest key the job returns before it takes anything from the
     * buffer. A send without a key never reaches the API, and its status 0 would
     * read as a network failure: the job would retry for 21 minutes and then
     * pause the feature for an answer the API never gave. So nothing is taken,
     * sent, released or paused, and the items wait for a run that has the key.
     * This must stay in step with `ranetrace/ranetrace-php`'s worker.
     *
     * The same goes for a job that was queued or released before a pause was
     * set: `ranetrace:work` checks for one only when it dispatches. The first
     * run after the pause sends the items.
     */
    public function handle(RanetraceApiClient $client, RanetraceBatchBuffer $buffer, RanetracePauseManager $pauseManager): void
    {
        if (! $client->hasKey()) {
            $this->logWarning('Skipping batch send, no ingest key is configured', [
                'type' => $this->type,
            ]);

            return;
        }

        if ($pauseManager->isGloballyPaused() || $pauseManager->isFeaturePaused($this->type)) {
            $this->logInfo('Skipping batch send, sending is paused', [
                'type' => $this->type,
            ]);

            return;
        }

        // Get items from buffer (atomically removes them)
        $this->items = $buffer->getItems($this->type, self::MAX_BATCH_ITEMS);

        if (empty($this->items)) {
            return;
        }

        // Pre-flight size guard: trim the batch to the byte budget and return
        // the overflow so an oversize request (413 → whole-batch discard + pause)
        // is impossible. The remainder drains on the next ranetrace:work run.
        $deferred = $this->trimToByteBudget();
        if ($deferred !== []) {
            $buffer->returnItems($this->type, $deferred);
            $this->logInfo('Deferred items to keep the batch under the size limit', [
                'type' => $this->type,
                'sent' => count($this->items),
                'deferred' => count($deferred),
            ]);
        }

        if ($this->items === []) {
            return;
        }

        // Extract just the data payloads for the API. Where the batch goes is
        // the shared endpoint table's answer, so an unknown type throws there
        // rather than being addressed to a guess.
        $result = $client->sendBatchOfType(
            $this->type,
            array_map(fn ($item) => $item['data'], $this->items),
        );

        // Handle response based on status code (releases on retryable failures)
        $this->handleResponse($result, $buffer, $pauseManager);
    }

    /**
     * Handle job failure after all retries exhausted.
     *
     * The controlled failure paths (network, 5xx, unexpected answer) retry via
     * release() and give up gracefully without throwing, so they never reach
     * here. This only fires for an unexpected exception (e.g. an unknown batch
     * type): log it internally and pause the feature for 15 minutes.
     */
    public function failed(Throwable $exception): void
    {
        $this->logError('Batch job failed after all retries', [
            'type' => $this->type,
            'exception' => $exception->getMessage(),
        ]);

        $pauseManager = app(RanetracePauseManager::class);
        $pauseManager->setFeaturePause($this->type, ResponsePolicy::PAUSE_SECONDS, 'exception');
    }

    /**
     * Calculate backoff time based on attempt number.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900]; // 1min, 5min, 15min
    }

    /**
     * Act on one API response.
     *
     * What each status MEANS is decided by `Ranetrace\Php\Http\ResponsePolicy`,
     * shared with `ranetrace/ranetrace-php` so the two SDKs cannot drift on the
     * matrix the server relies on. What stays here is this SDK's own half: the
     * cache-backed pause store, the diagnostics wording, and the retry envelope.
     *
     * The envelope is the one place the two designs part company, and the
     * outcome names it: a transient failure has a queue to be released to
     * here, so the 60/300/900s backoff is spent BEFORE the contracted pause is
     * taken. The file-based worker has no queue and pauses on the spot, and so
     * does this job on a connection that runs jobs at once. All land on the
     * same pause, which is the part the contract fixes.
     *
     * @param  ApiResult  $result
     */
    protected function handleResponse(array $result, RanetraceBatchBuffer $buffer, RanetracePauseManager $pauseManager): void
    {
        $outcome = self::outcomeOf($result);

        $this->logOutcome($result, $outcome);

        if ($outcome->stampLastBatch) {
            // Record a successful drain so ranetrace:status can detect a
            // stalled worker.
            $this->recordLastBatch();
        }

        // Retries are driven by release(), never by throwing, so the transport
        // failure the API client already caught (e.g. a cURL timeout) does not
        // escape into the host application. See retryWithBackoffOrPause().
        if ($outcome->transient) {
            $this->retryWithBackoffOrPause($buffer, $pauseManager, $outcome->reason);

            return;
        }

        if ($outcome->rebuffer) {
            $this->returnBatchToBuffer($buffer);
        }

        if ($outcome->counters?->hasUnprocessed() === true) {
            $buffer->returnItems($this->type, $outcome->unprocessedItems($this->letGoOfItems()));
        }

        $seconds = $outcome->pauseSeconds ?? ResponsePolicy::PAUSE_SECONDS;

        match ($outcome->pauseScope) {
            // Global, not per feature: a rejected key is not a problem with this
            // endpoint.
            PauseScope::Everything => $pauseManager->setGlobalPause($seconds, $outcome->reason),
            PauseScope::Feature => $pauseManager->setFeaturePause($this->type, $seconds, $outcome->reason),
            PauseScope::None => null,
        };
    }

    /**
     * @param  ApiResult  $result
     */
    protected function logOutcome(array $result, BatchOutcome $outcome): void
    {
        match ($outcome->status) {
            0 => $this->logError('Network error during batch send', [
                'type' => $this->type,
                'error' => $result['error'] ?? 'Unknown network error',
                'items_count' => count($this->items),
            ]),
            200 => $this->logOk($outcome),
            401 => $this->logError('API authentication failed - invalid or revoked API key', [
                'type' => $this->type,
                'message' => ResponsePolicy::errorMessage($result['data'], 'Unauthorized'),
            ]),
            403 => $this->logError('API request forbidden', [
                'type' => $this->type,
                'message' => ResponsePolicy::errorMessage($result['data'], 'Forbidden'),
            ]),
            413 => $this->logCritical('Payload too large - indicates client bug', [
                'type' => $this->type,
                'items_count' => count($this->items),
                'message' => ResponsePolicy::errorMessage($result['data'], 'Payload Too Large'),
            ]),
            422 => $this->logError('Request body rejected as malformed, indicates a client bug', [
                'type' => $this->type,
                'items_count' => count($this->items),
                'message' => ResponsePolicy::errorMessage($result['data'], 'Unprocessable Entity'),
            ]),
            429 => $this->logWarning('Rate limit exceeded', [
                'type' => $this->type,
                'retry_after' => $outcome->pauseSeconds,
                'message' => ResponsePolicy::errorMessage($result['data'], 'Too Many Requests'),
            ]),
            500 => $this->logError('Server error during batch processing', [
                'type' => $this->type,
                'items_count' => count($this->items),
                'attempt' => $this->attempts(),
            ]),
            default => $this->logError('Unexpected API response status', [
                'type' => $this->type,
                'status' => $outcome->status,
                'items_count' => count($this->items),
            ]),
        };
    }

    /**
     * The per-item tallies a 200 of the API carries back. Failed items are
     * terminal by design: the server rejected them individually and would
     * reject them again, so re-sending would loop forever.
     */
    protected function logOk(BatchOutcome $outcome): void
    {
        $counters = $outcome->counters;

        if ($counters === null) {
            $this->logError('A 200 did not come from the Ranetrace API, the batch is kept', [
                'type' => $this->type,
                'items_count' => count($this->items),
            ]);

            return;
        }

        if ($counters->hasFailures()) {
            $this->logWarning('Some items failed during processing', [
                'type' => $this->type,
                'received' => $counters->received,
                'processed' => $counters->processed,
                'ignored' => $counters->ignored,
                'failed' => $counters->failed,
            ]);
        }

        if ($counters->hasUnprocessed()) {
            $this->logInfo('Some items were not processed due to timeout', [
                'type' => $this->type,
                'received' => $counters->received,
                'processed' => $counters->processed,
                'unprocessed' => $counters->unprocessed,
            ]);
        }
    }

    /**
     * Retry a transient send failure (network, 5xx, or an unexpected answer)
     * with backoff, or, once the retry envelope is exhausted, give up by
     * pausing the feature for 15 minutes. On a connection that runs jobs at
     * once (`sync`, `deferred`, `background`) there is no envelope to spend: a
     * release queues nothing there, while Laravel keeps the unique lock of a
     * released job, which would hold the type back unsaid until it expires.
     *
     * The items go back to the buffer, which is their only owner: the released
     * job carries none, and its next attempt takes them from the buffer again.
     *
     * Retries are driven by release(), NOT by throwing. An exception that
     * escapes a queued job is reported through the HOST application's exception
     * handler (its logs, its failed_jobs table, and any error tracker) and is
     * additionally re-captured by Ranetrace's own reportable() hook, leaking an
     * internal transport failure into the customer's application. release()
     * re-queues the job with the same backoff schedule but surfaces nothing.
     */
    protected function retryWithBackoffOrPause(RanetraceBatchBuffer $buffer, RanetracePauseManager $pauseManager, string $reason): void
    {
        $this->returnBatchToBuffer($buffer);

        $canRetryLater = ! $this->job instanceof SyncJob;

        // attempts() is 1-based. While attempts remain, re-queue for the next
        // one; the delay mirrors the backoff() schedule (60/300/900s).
        if ($canRetryLater && $this->attempts() < $this->tries) {
            $backoff = $this->backoff();

            $this->release($backoff[$this->attempts() - 1] ?? (int) end($backoff));

            return;
        }

        if ($canRetryLater) {
            $this->logError('Batch send abandoned after exhausting retries', [
                'type' => $this->type,
                'reason' => $reason,
                'attempts' => $this->attempts(),
            ]);
        } else {
            $this->logError('Batch send paused, the queue connection runs jobs at once and cannot retry one later', [
                'type' => $this->type,
                'reason' => $reason,
            ]);
        }

        // Pause the feature so the worker stops hammering a degraded endpoint.
        // The items stay buffered and drain on a later run once the pause
        // lifts. Return without throwing.
        $pauseManager->setFeaturePause($this->type, ResponsePolicy::PAUSE_SECONDS, $reason);
    }

    /**
     * Return the whole batch to the head of the buffer, envelopes unchanged.
     * Anything deferred by trimToByteBudget() is already there, and lands
     * behind the batch, where it was before.
     */
    protected function returnBatchToBuffer(RanetraceBatchBuffer $buffer): void
    {
        $buffer->returnItems($this->type, $this->letGoOfItems());
    }

    /**
     * The batch, which this job then no longer holds, so that its memory is
     * free while the buffer is read to put it back.
     *
     * @return array<int, array{id: string, data: array, timestamp: int, size?: int}>
     */
    protected function letGoOfItems(): array
    {
        return array_splice($this->items, 0);
    }

    /**
     * Record the timestamp of a successful batch send for this type, so
     * ranetrace:status can warn when buffers hold items but no recent drain
     * has occurred (a sign ranetrace:work is not scheduled).
     */
    protected function recordLastBatch(): void
    {
        BatchConfig::cacheStore()->put(
            self::LAST_BATCH_PREFIX.$this->type,
            now()->timestamp,
            now()->addWeek()
        );
    }

    /**
     * Trim items off the tail of $this->items so the serialized batch stays
     * within MAX_BATCH_BYTES, returning the removed items for the buffer.
     * Always keeps at least one item: a single over-budget item can't be split
     * (the shared core's `ItemByteBudget` bounds single items).
     *
     * An item whose data cannot be JSON-encoded is dropped instead, with an
     * internal log line, and does not count as the item kept. It is over every
     * budget rather than zero bytes: kept, it would fail the encode of the whole
     * request, and re-buffered, of every retry after it. The capture paths make
     * such an item impossible; this also frees a buffer that holds one from an
     * older version.
     *
     * @return array<int, array{id: string, data: array, timestamp: int, size?: int}>
     */
    protected function trimToByteBudget(): array
    {
        $kept = [];
        $dropped = 0;
        $bytes = 0;
        $deferred = [];
        $items = array_values($this->items);

        foreach ($items as $index => $item) {
            $encoded = json_encode($item['data']);

            if ($encoded === false) {
                $dropped++;

                continue;
            }

            $bytes += mb_strlen($encoded, '8bit');

            if ($kept !== [] && $bytes > self::MAX_BATCH_BYTES) {
                $deferred = array_slice($items, $index);

                break;
            }

            $kept[] = $item;
        }

        if ($dropped > 0) {
            $this->logError('Dropped items that could not be encoded as JSON', [
                'type' => $this->type,
                'dropped' => $dropped,
            ]);
        }

        $this->items = $kept;

        return $deferred;
    }

    /**
     * Log to ranetrace_internal channel at error level.
     *
     * @param  array<string, mixed>  $context
     */
    protected function logError(string $message, array $context = []): void
    {
        InternalLogger::error($message, $context);
    }

    /**
     * Log to ranetrace_internal channel at warning level.
     *
     * @param  array<string, mixed>  $context
     */
    protected function logWarning(string $message, array $context = []): void
    {
        InternalLogger::warning($message, $context);
    }

    /**
     * Log to ranetrace_internal channel at info level.
     *
     * @param  array<string, mixed>  $context
     */
    protected function logInfo(string $message, array $context = []): void
    {
        InternalLogger::info($message, $context);
    }

    /**
     * Log to ranetrace_internal channel at critical level.
     *
     * @param  array<string, mixed>  $context
     */
    protected function logCritical(string $message, array $context = []): void
    {
        InternalLogger::critical($message, $context);
    }

    /**
     * What an answer means. The API counts the items in every 200 it gives a
     * batch. A 200 without those counts is a page of a proxy or another site,
     * and is a failed send like a server error: nothing says the API ever saw
     * the batch. It is decided here because the shared policy of the oldest
     * core this package accepts takes every 200 for a delivery.
     *
     * @param  ApiResult  $result
     */
    private static function outcomeOf(array $result): BatchOutcome
    {
        $outcome = (new ResponsePolicy)->decide($result);
        $counts = $result['data']['items'] ?? null;

        if ($outcome->status !== 200 || (is_int($counts['received'] ?? null) && is_int($counts['processed'] ?? null))) {
            return $outcome;
        }

        return new BatchOutcome(
            status: 200,
            rebuffer: true,
            drop: false,
            pauseScope: PauseScope::Feature,
            pauseSeconds: ResponsePolicy::PAUSE_SECONDS,
            reason: self::UNRECOGNISED,
            transient: true,
        );
    }
}
