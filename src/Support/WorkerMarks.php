<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Throwable;

/**
 * The moments each part of the road to Ranetrace last did its work, so that
 * `ranetrace:status` can tell a scheduler that stopped from a queue worker
 * that stopped. They are Unix timestamps in the batch cache store, which the
 * scheduler, the workers and the command share, and they never expire: a part
 * that stopped weeks ago has to stay distinguishable from one that never ran.
 *
 * Writing never throws. A mark is written inside the host's scheduler and
 * queue worker, and a cache store that is down must cost them nothing.
 *
 * @phpstan-type Marks array{
 *     scheduler_started: ?int,
 *     work_ran: ?int,
 *     heartbeat_ran: ?int,
 *     heartbeat_waiting_since: ?int,
 * }
 */
final class WorkerMarks
{
    /**
     * When Laravel's scheduler last started `ranetrace:work`. Kept apart from
     * the run itself, because a run by hand says nothing about the scheduler.
     */
    public const string SCHEDULER_STARTED_KEY = 'ranetrace:work:last_scheduled_start';

    /**
     * When `ranetrace:work` last ran, whatever started it.
     */
    public const string WORK_RAN_KEY = 'ranetrace:work:last_run';

    /**
     * When a queue worker last ran the heartbeat job, whatever the API
     * answered.
     */
    public const string HEARTBEAT_RAN_KEY = 'ranetrace:heartbeat:last_run';

    /**
     * When the oldest heartbeat that no worker has run yet was queued.
     */
    public const string HEARTBEAT_QUEUED_KEY = 'ranetrace:heartbeat:waiting_since';

    public static function record(string $key): void
    {
        try {
            BatchConfig::cacheStore()->forever($key, now()->getTimestamp());
        } catch (Throwable) {
            // The status then says it has no record, which is true.
        }
    }

    /**
     * Record a heartbeat queued at $queuedAt. While an earlier one still
     * waits its moment is kept, or a queue nobody drains would look at most
     * one interval behind for ever.
     */
    public static function recordHeartbeatQueued(int $queuedAt): void
    {
        try {
            if (self::waitingSince(self::readTimestamp(self::HEARTBEAT_QUEUED_KEY), self::lastHeartbeatRun()) === null) {
                BatchConfig::cacheStore()->forever(self::HEARTBEAT_QUEUED_KEY, $queuedAt);
            }
        } catch (Throwable) {
            // The status then says it has no record, which is true.
        }
    }

    /**
     * Every mark, each null when it was never written, or null when the store
     * cannot be read. `heartbeat_waiting_since` is null when a worker ran a
     * heartbeat since.
     *
     * @return Marks|null
     */
    public static function read(): ?array
    {
        try {
            $heartbeatRan = self::lastHeartbeatRun();

            return [
                'scheduler_started' => self::readTimestamp(self::SCHEDULER_STARTED_KEY),
                'work_ran' => self::readTimestamp(self::WORK_RAN_KEY),
                'heartbeat_ran' => $heartbeatRan,
                'heartbeat_waiting_since' => self::waitingSince(self::readTimestamp(self::HEARTBEAT_QUEUED_KEY), $heartbeatRan),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A Unix timestamp stored in the batch cache store under $key, or null when
     * none is stored.
     *
     * Numeric strings are accepted as well as ints: the Redis and Memcached
     * cache stores keep bare numbers un-serialized (to support atomic
     * increments) and hand them back as numeric strings. An `is_int()` check
     * would discard a perfectly valid timestamp from those stores and report a
     * buffer as never drained.
     *
     * @throws Throwable When the store cannot be read.
     */
    public static function readTimestamp(string $key): ?int
    {
        $value = BatchConfig::cacheStore()->get($key);

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * An accepted heartbeat counts as a run too: a worker process that was
     * started before the package was updated runs the old job, which writes
     * no mark of its own.
     */
    private static function lastHeartbeatRun(): ?int
    {
        return max(
            self::readTimestamp(self::HEARTBEAT_RAN_KEY),
            self::readTimestamp(SendHeartbeatToRanetraceJob::LAST_SENT_KEY),
        );
    }

    private static function waitingSince(?int $queuedAt, ?int $lastRun): ?int
    {
        return $queuedAt !== null && ($lastRun === null || $lastRun < $queuedAt) ? $queuedAt : null;
    }
}
