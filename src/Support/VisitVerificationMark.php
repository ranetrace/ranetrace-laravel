<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Illuminate\Contracts\Cache\Repository;
use Throwable;

/**
 * The one cache key the human-verification beacon writes and the delayed page
 * visit job reads.
 *
 * The beacon endpoint marks a view token as "a real, visible browser rendered
 * this page"; the job that was dispatched for that same view reads the mark
 * back a few seconds later and reports `verified_human` accordingly. Writer and
 * reader live in two classes, so the key format and the store name live here
 * rather than in both: a rename or a store change on one side would otherwise
 * be a silent, always-unverified mismatch that nothing throws on.
 *
 * The store is Ranetrace's batch store (`BatchConfig::cacheStore()`), the same
 * one the buffer, the pause manager and the capture throttle use. It is the
 * host's default only when `ranetrace.batch.cache_driver` is unset, and a
 * per-process store such as `array` loses the mark, because the beacon's POST
 * and the queued job are never the same process.
 */
final class VisitVerificationMark
{
    /**
     * Prefix of the cache key holding one view's mark.
     */
    private const string KEY_PREFIX = 'ranetrace:visit_verified:';

    /**
     * Seconds the mark outlives the job's own wait window.
     *
     * The job is delayed by `beacon.wait_seconds`, but a busy queue runs it a
     * little late. Without the margin, a beacon that arrived in time would be
     * read back as absent and the visit reported unverified.
     */
    private const int TTL_MARGIN_SECONDS = 60;

    /**
     * Mark a view token as verified.
     *
     * Idempotent: a second beacon for the same token simply rewrites the same
     * value, which is why the endpoint never has to know whether a token was
     * already marked (and so never reveals it).
     */
    public static function put(string $token): void
    {
        self::store()->put(
            self::key($token),
            true,
            now()->addSeconds(self::waitSeconds() + self::TTL_MARGIN_SECONDS)
        );
    }

    /**
     * Whether a view token was marked. Reading leaves the mark in place, so a
     * job that is retried before its visit is buffered finds it again.
     */
    public static function isMarked(string $token): bool
    {
        return (bool) self::store()->get(self::key($token), false);
    }

    /**
     * Forget a view token's mark once its visit is buffered, so the store does
     * not carry a key per page view for the rest of its TTL. A store that
     * fails here costs nothing, because the mark expires by itself, while a
     * throw would retry the job and buffer the visit a second time.
     */
    public static function forget(string $token): void
    {
        try {
            self::store()->forget(self::key($token));
        } catch (Throwable) {
        }
    }

    /**
     * The cache key one view token is marked under.
     */
    public static function key(string $token): string
    {
        return self::KEY_PREFIX.$token;
    }

    private static function store(): Repository
    {
        return BatchConfig::cacheStore();
    }

    private static function waitSeconds(): int
    {
        return (int) config('ranetrace.website_analytics.beacon.wait_seconds', 15);
    }
}
