<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Php\Errors\ErrorItemShedder;
use Ranetrace\Php\Support\PayloadSizer;
use Throwable;

/**
 * Base class for all Ranetrace jobs providing common functionality.
 */
abstract class BaseRanetraceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Per-item byte budget (JSON-encoded). The batch design assumes an item of
     * roughly this size; a single item above it is sent anyway, because the
     * batch trimmer always keeps at least one, and draws a 413 that discards
     * the whole batch and pauses the type for 15 minutes. Each capture path
     * validates its own input, but a missing rule on any one of them should not
     * be able to poison a batch of up to a thousand items, so the budget is
     * enforced here as well.
     */
    public const int MAX_ITEM_BYTES = 71_680; // 70 KB

    /**
     * Seconds to wait before re-attempting a capture job that could not acquire
     * the buffer lock, giving the contended lock time to clear.
     */
    protected const int BUFFER_RETRY_DELAY = 5;

    /**
     * Per-field budget applied when an item is over {@see MAX_ITEM_BYTES}. Free-
     * form strings are where the bulk always is, so shrinking them keeps the
     * item's structure (and its identifying fields) intact.
     */
    protected const int MAX_ITEM_FIELD_BYTES = 8_192; // 8 KB

    /**
     * The error item's structured frame fields. The backend refuses a
     * `_truncated` marker inside them, so they are shed by
     * {@see ErrorItemShedder} and never handed to the generic per-field cut.
     *
     * @var list<string>
     */
    private const array ERROR_FRAME_FIELDS = ['frames', 'previous'];

    /**
     * Total attempts for a capture job. Lets bufferOrRelease() re-queue an item
     * a couple of times when the buffer lock is briefly contended, instead of
     * dropping it on the first miss. Bounded so a permanently stuck lock cannot
     * loop a job forever.
     */
    public int $tries = 3;

    /**
     * Get the config path for this job type.
     */
    abstract protected function getConfigPath(): string;

    /**
     * Get the allowed keys for payload filtering.
     *
     * @return array<int, string>
     */
    abstract protected function getAllowedKeys(): array;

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
     * Whether this job's items are error items, whose frames are shed before
     * the generic cut runs, see {@see capItemBytes()}.
     */
    protected function shedsErrorFrames(): bool
    {
        return false;
    }

    /**
     * Buffer a captured item, re-queuing this job if the buffer lock could not
     * be acquired within its wait window.
     *
     * The buffer already blocks briefly for the lock, so a miss here is rare
     * (effectively only a stuck/crashed holder). Re-queuing rather than dropping
     * keeps a captured item from being lost to transient contention. The attempt
     * cap ($tries) bounds the retries so a permanently stuck lock cannot loop the
     * job forever, at which point the item is dropped, matching the package's
     * "lose data before crashing the host" contract. release() never throws into
     * the host (and is a no-op for inline/sync dispatch).
     *
     * A null payload is an item {@see capItemBytes()} already dropped for being
     * irreducibly over budget; there is nothing left to buffer or retry.
     *
     * @param  array<string, mixed>|null  $payload
     */
    protected function bufferOrRelease(RanetraceBatchBuffer $buffer, string $type, ?array $payload): void
    {
        if ($payload === null) {
            return;
        }

        if ($buffer->addItem($type, $payload)) {
            return;
        }

        if ($this->attempts() < $this->tries) {
            $this->release(self::BUFFER_RETRY_DELAY);
        }
    }

    /**
     * Filter payload to only include allowed keys.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null Null when the item was over budget and dropped, see {@see capItemBytes()}.
     */
    protected function filterPayload(array $data): ?array
    {
        return $this->capItemBytes(
            collect($data)
                ->only($this->getAllowedKeys())
                ->toArray()
        );
    }

    /**
     * Hold a captured item to the per-item byte budget.
     *
     * Values arriving here have already been scrubbed, so shrinking them cannot
     * expose a secret past a redaction. An error item first has every
     * top-level string over the per-field budget cut to it, and is kept when
     * that makes it fit: free-form text such as the `trace`, which repeats
     * what the structured frames carry, is cheaper to lose than a frame. Still
     * over, it sheds frame sources, frames and previous exceptions through
     * {@see ErrorItemShedder}, and is kept as soon as it fits; its `frames` and
     * `previous` are exempt from the cut below. Oversize free-form strings are
     * cut next (an error item's already are), then oversize sub-arrays
     * replaced wholesale (truncating a structure mid-way yields invalid JSON).
     * An item that is somehow still over budget after both is dropped
     * outright: losing one item beats losing the batch it would have poisoned.
     *
     * An item JSON cannot encode is over every budget, never zero bytes, so it
     * takes the same path, past both early returns of an error item: an
     * unencodable array field gets the `_truncated` marker from
     * {@see PayloadSizer::capBytes()}, and an item that still
     * cannot be encoded after that is dropped. Kept, it would fail the encode
     * of the batch it is sent in. Ported from `ranetrace/ranetrace-php`'s
     * `ItemByteBudget::cap()`, whose semantics this must not drift from.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null Null when the item is irreducibly over budget and must not be buffered.
     */
    protected function capItemBytes(array $payload): ?array
    {
        $bytes = self::encodedBytes($payload);

        if ($bytes !== null && $bytes <= self::MAX_ITEM_BYTES) {
            return $payload;
        }

        $encodable = $bytes !== null;
        $isError = $this->shedsErrorFrames();

        if ($isError) {
            $payload = array_map(static fn (mixed $value): mixed => is_string($value) ? self::cutString($value) : $value, $payload);
            $cutBytes = self::encodedBytes($payload);

            if ($encodable && $cutBytes !== null && $cutBytes <= self::MAX_ITEM_BYTES) {
                InternalLogger::warning('Captured item exceeded the per-item byte budget and was shrunk', [
                    'type' => static::class,
                    'max_bytes' => self::MAX_ITEM_BYTES,
                ]);

                return $payload;
            }

            $payload = ErrorItemShedder::shed($payload, self::MAX_ITEM_BYTES);
            $shedBytes = self::encodedBytes($payload);

            if ($encodable && $shedBytes !== null && $shedBytes <= self::MAX_ITEM_BYTES) {
                InternalLogger::warning('Captured item exceeded the per-item byte budget and was shrunk', [
                    'type' => static::class,
                    'max_bytes' => self::MAX_ITEM_BYTES,
                ]);

                return $payload;
            }
        }

        foreach ($payload as $key => $value) {
            if ($isError && in_array($key, self::ERROR_FRAME_FIELDS, true)) {
                continue;
            }

            if (is_string($value)) {
                $payload[$key] = self::cutString($value);

                continue;
            }

            if (is_array($value)) {
                $payload[$key] = PayloadSizer::capBytes(
                    $value,
                    self::MAX_ITEM_FIELD_BYTES,
                    'Field exceeded the per-item budget and was removed'
                );
            }
        }

        // Still over budget. The item is dropped rather than replaced with a
        // marker payload: the wire shape is an allow-list per type, so a marker
        // key belongs to no type and the backend's strict field matching would
        // refuse the item anyway, out of the SDK's sight. Dropping it here loses
        // the same one item, and the internal log keeps that loss visible.
        $bytes = self::encodedBytes($payload);

        if ($bytes === null) {
            InternalLogger::warning('Captured item could not be encoded as JSON and was dropped', [
                'type' => static::class,
            ]);

            return null;
        }

        if ($bytes > self::MAX_ITEM_BYTES) {
            InternalLogger::warning('Captured item exceeded the per-item byte budget and was dropped', [
                'type' => static::class,
                'max_bytes' => self::MAX_ITEM_BYTES,
            ]);

            return null;
        }

        if (! $encodable) {
            InternalLogger::warning('Captured item could not be encoded as JSON and a field was removed', [
                'type' => static::class,
            ]);

            return $payload;
        }

        InternalLogger::warning('Captured item exceeded the per-item byte budget and was shrunk', [
            'type' => static::class,
            'max_bytes' => self::MAX_ITEM_BYTES,
        ]);

        return $payload;
    }

    /**
     * Assign the job to the feature's queue, or to the connection's default
     * queue when none is named.
     */
    protected function assignQueue(): void
    {
        $this->onQueue(BatchConfig::featureQueueName($this->getConfigPath()));
    }

    /**
     * The string cut to {@see MAX_ITEM_FIELD_BYTES} bytes and suffixed when it
     * is longer, otherwise unchanged.
     */
    private static function cutString(string $value): string
    {
        if (mb_strlen($value, '8bit') <= self::MAX_ITEM_FIELD_BYTES) {
            return $value;
        }

        return mb_strcut($value, 0, self::MAX_ITEM_FIELD_BYTES).'... (truncated)';
    }

    /**
     * Byte size, measured with `mb_strlen(..., '8bit')` (NOT `strlen`: Pint's
     * `mb_str_functions` rule would rewrite `strlen` to a char-counting
     * `mb_strlen`). Null when the payload cannot be encoded at all.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function encodedBytes(array $payload): ?int
    {
        $encoded = json_encode($payload);

        return $encoded === false ? null : mb_strlen($encoded, '8bit');
    }
}
