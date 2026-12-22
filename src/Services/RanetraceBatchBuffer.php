<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Psr\SimpleCache\InvalidArgumentException;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Support\ItemSize;

class RanetraceBatchBuffer
{
    /**
     * Canonical list of all buffer types. Single source of truth: consumers
     * must derive from this rather than hardcoding their own lists.
     *
     * @var array<int, string>
     */
    public const array TYPES = ['errors', 'events', 'logs', 'page_visits', 'javascript_errors'];

    /**
     * The most bytes one buffer holds, as {@see ItemSize} counts them: no more
     * than this as serialized, and no more than eight times this in memory. It
     * is one value in the cache store, so it has to fit two limits:
     *
     * - A process with 128 MB of memory reads, changes and writes the whole
     *   buffer at once. That is what decides the number: with the worst items
     *   that can be posted, `ranetrace:work` peaks at 119 MB in a store that
     *   encrypts and at 99 MB in the others.
     * - The `value` column of Laravel's own cache table is a `mediumText`,
     *   which holds 16 MB. This size makes a row of 10.7 MB in a store that
     *   encrypts, because Laravel's encrypter encodes as base64 twice.
     *
     * A constant, because nothing an application can set moves either limit.
     */
    public const int MAX_BUFFER_BYTES = 6_000_000;

    /**
     * The bytes an envelope adds to the stored buffer besides its own: its
     * index in the list and its `size` entry, both at their longest.
     */
    protected const int ENVELOPE_OVERHEAD_BYTES = 40;

    protected const string BUFFER_PREFIX = 'ranetrace:buffer:';

    /**
     * Seconds a buffer's cache lock is held before it frees itself, which
     * bounds how long a process that crashed while holding it blocks others.
     */
    protected const int LOCK_SECONDS = 10;

    protected string $cacheDriver;

    /**
     * Seconds to block waiting for a buffer's cache lock before giving up, so
     * concurrent writers serialize instead of dropping their item on the first
     * collision. A holder reads and writes the whole buffer under the lock, so
     * the time it holds it grows with the buffer.
     */
    protected float $lockWait;

    public function __construct()
    {
        $this->cacheDriver = BatchConfig::cacheStoreName();
        $this->lockWait = BatchConfig::lockWaitSeconds();
    }

    /**
     * Add a single item to the buffer for a specific type.
     *
     * @return bool True when the item was buffered, false when it was not: the
     *              cache lock could not be acquired within the wait window, or
     *              the store refused the write.
     */
    public function addItem(string $type, array $data): bool
    {
        return $this->addItems($type, [$data]);
    }

    /**
     * Add multiple captured items to the tail of the buffer for a specific type
     * in a single locked cache operation, each in a new envelope stamped with
     * the current time.
     *
     * @param  array<int, array>  $dataItems
     * @return bool True when the items were buffered, false when they were not:
     *              the cache lock could not be acquired within the wait window,
     *              or the store refused the write.
     */
    public function addItems(string $type, array $dataItems): bool
    {
        if (empty($dataItems)) {
            return true;
        }

        $cacheKey = $this->getCacheKey($type);

        // Block briefly for the lock so concurrent writers serialize instead of
        // dropping their item on the first collision (see $lockWait).
        try {
            $isStored = $this->store()->lock($cacheKey.':lock', self::LOCK_SECONDS)->block($this->lockWait, function () use ($type, $cacheKey, $dataItems): bool {
                $buffer = $this->store()->get($cacheKey, []);

                foreach ($dataItems as $data) {
                    $buffer[] = [
                        'id' => (string) Str::uuid(),
                        'data' => $data,
                        'timestamp' => now()->timestamp,
                    ];
                }

                return $this->putWithinLimits($type, $cacheKey, $buffer);
            });
        } catch (LockTimeoutException) {
            // Lock not acquired within the wait window. Callers re-queue rather
            // than drop (see BaseRanetraceJob::bufferOrRelease). Log so the rare
            // contention is still visible.
            InternalLogger::warning('Could not acquire cache lock to add items to buffer', [
                'type' => $type,
                'count' => count($dataItems),
            ]);

            return false;
        }

        if (! $isStored) {
            InternalLogger::warning('The cache store refused the buffer, items not added. It may be over the size the store allows for one value', [
                'type' => $type,
                'count' => count($dataItems),
            ]);
        }

        return $isStored;
    }

    /**
     * Put envelopes taken with getItems() back at the head of the buffer, in
     * the order given and unchanged, so a batch that was not delivered keeps
     * its ids and capture times and is sent before anything captured since.
     * A buffer over a limit keeps its newest items, so the returned ones are
     * dropped first.
     *
     * The buffer may be full again by now, and memory may not hold it and the
     * envelopes together. So these wait as text while the buffer is read, and
     * only those it has room for are read back. That helps only when the caller
     * does not hold on to them.
     *
     * The caller has nowhere else to keep the items, so this waits for the
     * lock longer than any holder can keep it. When even that runs out, or the
     * store refuses the write, the items are lost and the loss is logged here,
     * which is why nothing is returned.
     *
     * @param  array<int, array{id: string, data: array, timestamp: int, size?: int}>  $envelopes
     */
    public function returnItems(string $type, array $envelopes): void
    {
        if ($envelopes === []) {
            return;
        }

        $cacheKey = $this->getCacheKey($type);
        $count = count($envelopes);
        $envelopes = $this->measure(array_values($envelopes));
        $sizes = array_column($envelopes, 'size');
        $envelopes = array_map(serialize(...), $envelopes);

        try {
            $isStored = $this->store()->lock($cacheKey.':lock', self::LOCK_SECONDS)->block(max($this->lockWait, self::LOCK_SECONDS + 1), function () use ($type, $cacheKey, $envelopes, $sizes): bool {
                $buffer = $this->measure($this->store()->get($cacheKey, []));
                $bytes = $this->bytesOf($buffer);
                $first = count($envelopes);

                while ($first > 0 && $bytes + $sizes[$first - 1] <= self::MAX_BUFFER_BYTES) {
                    $first--;
                    $bytes += $sizes[$first];
                }

                return $this->putWithinLimits($type, $cacheKey, [
                    ...array_map(unserialize(...), array_slice($envelopes, $first)),
                    ...$buffer,
                ], $first);
            });
        } catch (LockTimeoutException) {
            $isStored = false;
        }

        if (! $isStored) {
            InternalLogger::error('Could not return items to the buffer, items lost', [
                'type' => $type,
                'count' => $count,
            ]);
        }
    }

    /**
     * Get items from the buffer for processing.
     * Items are atomically removed from the buffer to prevent duplicate processing.
     *
     * @return array<int, array{id: string, data: array, timestamp: int, size?: int}>
     *
     * @throws InvalidArgumentException
     */
    public function getItems(string $type, int $limit): array
    {
        $cacheKey = $this->getCacheKey($type);

        try {
            $itemsToProcess = $this->store()->lock($cacheKey.':lock', self::LOCK_SECONDS)->block($this->lockWait, function () use ($type, $cacheKey, $limit): array {
                $buffer = $this->store()->get($cacheKey, []);

                // Get items to process
                $itemsToProcess = array_slice($buffer, 0, $limit);

                // Remove these items from the buffer atomically
                $buffer = array_slice($buffer, $limit);

                // A drain that brings the buffer below its limits ends the
                // overflow cycle. Clear the flag so the next one is logged again.
                $buffer = $this->measure($buffer);
                if (count($buffer) < BatchConfig::maxBufferSize() && $this->bytesOf($buffer) < self::MAX_BUFFER_BYTES) {
                    $this->store()->forget($cacheKey.':overflow');
                }

                // Update cache. What forget() answers is no sign of a failure:
                // it may be false for a key that was not there.
                if (empty($buffer)) {
                    $this->store()->forget($cacheKey);
                } elseif (! $this->putWithinLimits($type, $cacheKey, $buffer)) {
                    // The store may still hold the taken items, and handing
                    // them out as well would send them twice.
                    InternalLogger::error('The cache store refused the buffer after a take, so nothing is sent', ['type' => $type]);

                    return [];
                }

                return $itemsToProcess;
            });
        } catch (LockTimeoutException) {
            // Lock not acquired within the wait window. Harmless for a drain:
            // the items stay buffered and the next ranetrace:work run picks them
            // up. Log for monitoring and return nothing this cycle.
            InternalLogger::warning('Could not acquire cache lock to get items from buffer', ['type' => $type]);

            return [];
        }

        return $itemsToProcess;
    }

    /**
     * Get the count of items in the buffer for a specific type.
     */
    public function count(string $type): int
    {
        return $this->summary($type)['count'];
    }

    /**
     * How many items a type's buffer holds, the bytes it counts towards
     * MAX_BUFFER_BYTES, and when its oldest item was captured, null when it
     * holds none. Each call reads the whole buffer, so a caller that needs
     * more than one of these asks once. The oldest timestamp lets the
     * dashboard tell a buffer that is waiting for its next drain apart from one
     * that is stalled.
     *
     * Captured items are appended and drained from the head, and the send job
     * (one per type at a time) returns what it took to the head, which is older
     * than anything still buffered, so the first item is always the oldest.
     *
     * @return array{count: int, bytes: int, oldest: ?int}
     */
    public function summary(string $type): array
    {
        $buffer = $this->store()->get($this->getCacheKey($type), []);
        $oldest = $buffer[0]['timestamp'] ?? null;

        return [
            'count' => count($buffer),
            'bytes' => $this->bytesOf($this->measure($buffer)),
            'oldest' => is_numeric($oldest) ? (int) $oldest : null,
        ];
    }

    /**
     * Whether a type's buffer dropped items and no drain has brought it below
     * its limits since.
     */
    public function isOverflowing(string $type): bool
    {
        return (bool) $this->store()->get($this->getCacheKey($type).':overflow', false);
    }

    /**
     * Clear all items from the buffer for a specific type. That ends its
     * overflow cycle too, so the next overflow is logged again.
     */
    public function clear(string $type): void
    {
        $cacheKey = $this->getCacheKey($type);
        $this->store()->forget($cacheKey);
        $this->store()->forget($cacheKey.':overflow');
    }

    /**
     * The batch cache store, resolved on each use rather than in the
     * constructor so a store that cannot be resolved fails the call that
     * needs it, not every class this one is injected into.
     */
    protected function store(): Repository
    {
        return Cache::store($this->cacheDriver);
    }

    /**
     * Get the cache key for a specific type.
     */
    protected function getCacheKey(string $type): string
    {
        return self::BUFFER_PREFIX.$type;
    }

    /**
     * Store the buffer, keeping only its newest items: at most
     * `max_buffer_size` of them, and at most MAX_BUFFER_BYTES. It is stored
     * without expiry: a buffer waits for its drain however long that takes, so
     * these are its only bounds. Overflow drops data by design, so it is
     * logged, once per overflow cycle.
     *
     * @param  array<int, array{id: string, data: array, timestamp: int, size?: int}>  $buffer
     * @param  int  $leftOut  How many older items the caller left out, because their size does not fit.
     * @return bool False when the store refused the write.
     */
    protected function putWithinLimits(string $type, string $cacheKey, array $buffer, int $leftOut = 0): bool
    {
        $maxSize = BatchConfig::maxBufferSize();

        if (count($buffer) > $maxSize) {
            $dropped = count($buffer) - $maxSize;
            $buffer = array_slice($buffer, -$maxSize);

            $this->logOverflowOnce($type, 'Ranetrace buffer overflow, oldest items dropped', [
                'dropped' => $dropped,
                'max' => $maxSize,
            ]);
        }

        $buffer = $this->measure($buffer);
        $dropped = $this->countOverByteLimit($buffer);
        $buffer = array_slice($buffer, $dropped);

        if ($leftOut + $dropped > 0) {
            $this->logOverflowOnce($type, 'Ranetrace buffer is at its size limit, oldest items dropped', [
                'dropped' => $leftOut + $dropped,
                'max_bytes' => self::MAX_BUFFER_BYTES,
            ]);
        }

        return $this->store()->forever($cacheKey, $buffer);
    }

    /**
     * Give every envelope its own size ({@see ItemSize}), so the size of the
     * buffer is a sum and not one more look at all of it. Only an envelope that
     * has none is measured here: a new one, and one an older version stored.
     *
     * @param  array<int, array{id: string, data: array, timestamp: int, size?: int}>  $buffer
     * @return array<int, array{id: string, data: array, timestamp: int, size: int}>
     */
    protected function measure(array $buffer): array
    {
        foreach ($buffer as $index => $envelope) {
            if (! isset($envelope['size'])) {
                $buffer[$index]['size'] = ItemSize::of($envelope, mb_strlen(serialize($envelope), '8bit') + self::ENVELOPE_OVERHEAD_BYTES);
            }
        }

        return $buffer;
    }

    /**
     * @param  array<int, array{id: string, data: array, timestamp: int, size: int}>  $buffer
     */
    protected function bytesOf(array $buffer): int
    {
        return array_sum(array_column($buffer, 'size'));
    }

    /**
     * How many of the oldest envelopes must go for the rest to fit.
     *
     * @param  array<int, array{id: string, data: array, timestamp: int, size: int}>  $buffer
     */
    protected function countOverByteLimit(array $buffer): int
    {
        $bytes = $this->bytesOf($buffer);
        $dropped = 0;

        while ($bytes > self::MAX_BUFFER_BYTES) {
            $bytes -= $buffer[$dropped]['size'];
            $dropped++;
        }

        return $dropped;
    }

    /**
     * Log a buffer-overflow drop at most once per overflow cycle. An overflow
     * flag is set on the first drop and cleared by getItems() once a drain
     * brings the buffer back below its limits, preventing log spam under load.
     *
     * @param  array<string, int>  $context
     */
    protected function logOverflowOnce(string $type, string $message, array $context): void
    {
        $flagKey = $this->getCacheKey($type).':overflow';

        if ($this->store()->get($flagKey, false)) {
            return;
        }

        $this->store()->forever($flagKey, true);

        InternalLogger::warning($message, ['type' => $type, ...$context]);
    }
}
