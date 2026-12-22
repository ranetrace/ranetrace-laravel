<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Dashboard;

use Carbon\Carbon;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Ranetrace\Laravel\Analytics\Middleware\TrackPageVisit;
use Ranetrace\Laravel\Dashboard\Checks\ApiKeyCheck;
use Ranetrace\Laravel\Dashboard\Checks\BufferCapacityCheck;
use Ranetrace\Laravel\Dashboard\Checks\CacheDriverCheck;
use Ranetrace\Laravel\Dashboard\Checks\Check;
use Ranetrace\Laravel\Dashboard\Checks\CheckResult;
use Ranetrace\Laravel\Dashboard\Checks\DrainStalledCheck;
use Ranetrace\Laravel\Dashboard\Checks\InternalLoggingCheck;
use Ranetrace\Laravel\Dashboard\Checks\QueueWorkerCheck;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\CoreConfig;
use Ranetrace\Laravel\Support\Endpoints;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Support\SwitchConfig;
use Ranetrace\Laravel\Support\WorkerMarks;
use Ranetrace\Php\Http\ResponsePolicy;
use Throwable;

/**
 * Shared source of truth for Ranetrace installation health and diagnostics.
 *
 * Both the `ranetrace:status` command and the in-app dashboard consume this
 * service, so the CLI and the web page can never disagree. Every cache/database
 * read degrades gracefully: this is a diagnostic surface and must never throw,
 * even when the cache store or database is unavailable.
 */
class DashboardData
{
    /**
     * A buffer is considered "drain-stalled" when it holds items but has not
     * had a successful batch send within this many seconds.
     */
    public const int DRAIN_STALE_SECONDS = 600;

    /**
     * The feature pause reasons the API asks for in its answer, which the
     * batch job takes at once. Only such a pause excuses a buffer from the
     * stalled check, and only for PAUSED_DRAIN_GRACE_SECONDS. Every other
     * reason (`network`, `unrecognised`, a server status, `exception`) is set
     * after the job's own retries have already spent 21 minutes, so it
     * excuses nothing.
     *
     * @var list<string>
     */
    public const array API_REQUESTED_PAUSE_REASONS = ['403', '413', '422', '429'];

    /**
     * How long a pause the API asked for excuses a buffer: two default pauses.
     * A 403 sets the pause again on every attempt for as long as its cause
     * lasts, so an item that has waited longer than this, with no batch of its
     * type sent in that time, is waiting on a cause someone has to fix.
     */
    public const int PAUSED_DRAIN_GRACE_SECONDS = 2 * ResponsePolicy::PAUSE_SECONDS;

    /**
     * Fraction of either limit of a buffer, its number of items or its size in
     * bytes, at which it is considered "near capacity".
     */
    public const float NEAR_CAPACITY_RATIO = 0.8;

    /**
     * The seed misconfiguration checks. Pluggable: a host can override the list
     * via `config('ranetrace.dashboard.checks')` to add or replace checks
     * without touching the panel. Each entry must implement the Check contract.
     *
     * @var array<int, class-string<Check>>
     */
    public const array DEFAULT_CHECKS = [
        ApiKeyCheck::class,
        CacheDriverCheck::class,
        DrainStalledCheck::class,
        BufferCapacityCheck::class,
        QueueWorkerCheck::class,
        InternalLoggingCheck::class,
    ];

    /**
     * How much of the end of the internal log is read for that feed, so a log
     * of any size costs the same memory. An older entry is not shown.
     */
    public const int LOG_TAIL_BYTES = 256 * 1024;

    /**
     * Number of recent internal-log entries (warning+) surfaced in the feed.
     */
    protected const int LOG_TAIL_LIMIT = 15;

    public function __construct(
        protected RanetraceBatchBuffer $buffer,
        protected RanetracePauseManager $pauseManager,
    ) {}

    /**
     * A span of seconds as the diagnostics print it, in its two largest
     * units, such as "45s", "2m 5s", "5h 0m" or "2d 3h", or "expired" for none
     * left.
     */
    public static function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return 'expired';
        }

        $minutes = intdiv($seconds, 60);
        $hours = intdiv($minutes, 60);
        $days = intdiv($hours, 24);

        return match (true) {
            $days > 0 => sprintf('%dd %dh', $days, $hours % 24),
            $hours > 0 => sprintf('%dh %dm', $hours, $minutes % 60),
            $minutes > 0 => sprintf('%dm %ds', $minutes, $seconds % 60),
            default => "{$seconds}s",
        };
    }

    /**
     * How long ago a Unix timestamp was, such as "2m 5s ago". One of now or
     * later, from a clock set back, reads as "just now".
     */
    public static function ago(int $timestamp): string
    {
        $age = now()->timestamp - $timestamp;

        return $age <= 0 ? 'just now' : self::formatDuration($age).' ago';
    }

    /**
     * How long ago the API last accepted a heartbeat, from
     * `heartbeat.last_sent`.
     */
    public static function describeLastHeartbeat(?int $lastSent): string
    {
        return $lastSent === null ? 'No heartbeat sent yet' : self::ago($lastSent);
    }

    /**
     * How full a buffer is, from 0 to 1, by the limit it is closest to.
     *
     * @param  array<string, mixed>  $status  A `collectStatus()` array.
     */
    public static function bufferFill(array $status, string $feature): float
    {
        $maxItems = (int) ($status['buffers']['max_per_feature'] ?? 0);

        return max(
            $maxItems > 0 ? ($status['buffers']['features'][$feature] ?? 0) / $maxItems : 0,
            ($status['buffers']['bytes'][$feature] ?? 0) / RanetraceBatchBuffer::MAX_BUFFER_BYTES,
        );
    }

    /**
     * The features whose buffer is near capacity.
     *
     * @param  array<string, mixed>  $status  A `collectStatus()` array.
     * @return list<string>
     */
    public static function buffersNearCapacity(array $status): array
    {
        return array_values(array_filter(
            array_keys($status['buffers']['features'] ?? []),
            fn (string $feature): bool => self::bufferFill($status, $feature) >= self::NEAR_CAPACITY_RATIO,
        ));
    }

    /**
     * Collect all status information.
     *
     * All cache/database reads degrade gracefully: the status surface is a
     * diagnostic tool and must never throw, even when subsystems are down.
     *
     * In `config`, `queue_name` is the batch queue as configured, null when
     * unset. `queue_landing` and `queue_connection` are where the batch job
     * really lands once the host's queue routes and forwards apply:
     * `queue_landing` is the queue it is pushed to, null for the default
     * queue of `queue_connection`, and `queue_connection` is always a
     * connection name.
     *
     * In `buffers`, `features` holds the number of items per feature and
     * `bytes` their size, each with a limit of its own. `overflowing` lists the
     * features whose buffer dropped items and has not been drained below its
     * limits since.
     *
     * In `drain`, `stalled` lists the features whose items wait too long while
     * they are not paused, a sign of the schedule or the queue worker, and
     * `paused_stalled` the paused features whose pause does not, or no longer,
     * explains the wait. Either makes the installation unhealthy.
     *
     * `heartbeat.last_sent` is when the API last accepted a heartbeat, as a
     * Unix timestamp, or null when none was. It is information only and plays
     * no part in `healthy`.
     *
     * @return array<string, mixed>
     */
    public function collectStatus(): array
    {
        $features = RanetraceBatchBuffer::TYPES;

        try {
            $globalPause = $this->describePause($this->pauseManager->getGlobalPause());
        } catch (Throwable) {
            $globalPause = null;
        }

        $isGloballyPaused = $globalPause['paused'] ?? false;

        $featurePauses = [];
        foreach ($features as $feature) {
            try {
                $featurePauses[$feature] = $this->describePause($this->pauseManager->getFeaturePause($feature));
            } catch (Throwable) {
                $featurePauses[$feature] = null;
            }
        }

        // Get buffer sizes, last-drain timestamps, and oldest buffered-item ages
        $buffers = [];
        $bufferBytes = [];
        $lastBatch = [];
        $oldestItem = [];
        $totalBuffered = 0;
        foreach ($features as $feature) {
            try {
                $summary = $this->buffer->summary($feature);
            } catch (Throwable) {
                $summary = ['count' => 0, 'bytes' => 0, 'oldest' => null];
            }
            $buffers[$feature] = $summary['count'];
            $bufferBytes[$feature] = $summary['bytes'];
            $totalBuffered += $summary['count'];
            $oldestItem[$feature] = $summary['oldest'];
            $lastBatch[$feature] = $this->readTimestamp(SendBatchToRanetraceJob::LAST_BATCH_PREFIX.$feature);
        }

        $overflowingFeatures = array_values(array_filter($features, $this->isOverflowing(...)));

        $bufferStatus = [
            'total' => $totalBuffered,
            'max_per_feature' => BatchConfig::maxBufferSize(),
            'features' => $buffers,
            'bytes' => $bufferBytes,
            'overflowing' => $overflowingFeatures,
        ];

        // Detect drain-stalled buffers. A buffer is stalled only when it holds an
        // item that has genuinely waited too long: the oldest item is older than
        // the window AND no successful drain has happened within it. Items
        // simply waiting for the next scheduled ranetrace:work run (and
        // brand-new buffers that have never drained yet) are NOT stalled.
        // A paused feature goes to its own list, because its cause is the
        // pause rather than the schedule or the queue worker. Under a global
        // pause nothing is listed: that pause makes the installation unhealthy
        // on its own.
        $now = Carbon::now()->timestamp;
        $stalledFeatures = [];
        $pausedStalledFeatures = [];
        foreach ($features as $feature) {
            if ($buffers[$feature] <= 0 || $isGloballyPaused) {
                continue;
            }

            $pause = $featurePauses[$feature];
            $isPaused = $pause['paused'] ?? false;
            $window = $isPaused && in_array($pause['reason'], self::API_REQUESTED_PAUSE_REASONS, true)
                ? self::PAUSED_DRAIN_GRACE_SECONDS
                : self::DRAIN_STALE_SECONDS;

            if (! $this->hasWaitedTooLong($oldestItem[$feature], $lastBatch[$feature], $now, $window)) {
                continue;
            }

            if ($isPaused) {
                $pausedStalledFeatures[] = $feature;
            } else {
                $stalledFeatures[] = $feature;
            }
        }

        // Get failed jobs count (last 24 hours)
        $failedJobsCount = $this->getFailedJobsCount();

        $isEnabled = SwitchConfig::isOn('ranetrace.enabled');
        $isApiKeyConfigured = CoreConfig::hasIngestKey();

        $batchJob = BatchConfig::jobAsDispatched('ranetrace.batch');

        // Overall health: an enabled installation has an ingest key (without one
        // nothing is captured or sent), no single buffer is near its own
        // capacity or dropping items, no drain is stalled, it is not globally
        // paused, and few jobs failed. A disabled installation needs no key,
        // since nothing new is captured, but a stalled drain counts there too:
        // the worker still sends what was captured before it was switched off.
        $healthy = (! $isEnabled || $isApiKeyConfigured)
            && ! $isGloballyPaused
            && self::buffersNearCapacity(['buffers' => $bufferStatus]) === []
            && $overflowingFeatures === []
            && $stalledFeatures === []
            && $pausedStalledFeatures === []
            && $failedJobsCount < 10;

        return [
            'healthy' => $healthy,
            'timestamp' => Carbon::now()->toIso8601String(),
            'pauses' => [
                'global' => $globalPause,
                'features' => $featurePauses,
            ],
            'buffers' => $bufferStatus,
            'drain' => [
                'last_batch' => $lastBatch,
                'stalled' => $stalledFeatures,
                'paused_stalled' => $pausedStalledFeatures,
            ],
            'heartbeat' => [
                'last_sent' => $this->readTimestamp(SendHeartbeatToRanetraceJob::LAST_SENT_KEY),
            ],
            'failed_jobs_last_24h' => $failedJobsCount,
            'config' => [
                'enabled' => $isEnabled,
                // Also the only word on a switch that turned the internal log
                // off, which can no longer say so itself.
                'switch_warnings' => array_values(SwitchConfig::warnings()),
                // Only whether the ingest key is set is reported, never the
                // value. The MCP tools use an OAuth connection, a different
                // credential entirely, held by the MCP client, not by this application.
                'api_key_configured' => $isApiKeyConfigured,
                'cache_driver' => BatchConfig::cacheStoreName(),
                'cache_driver_is_app_default' => BatchConfig::cacheStoreIsAppDefault(),
                'queue_name' => BatchConfig::queueName(),
                'queue_landing' => BatchConfig::jobLandingQueueName($batchJob),
                'queue_connection' => BatchConfig::jobConnectionName($batchJob),
            ],
        ];
    }

    /**
     * The full dashboard payload: the canonical status plus dashboard-only
     * extras (checks, registered surfaces, internal-log tail, environment).
     *
     * `collectStatus()` is computed once and shared with the checks so the cache
     * isn't read twice. No outbound API calls: everything is local.
     *
     * @return array{
     *     status: array<string, mixed>,
     *     checks: array<int, CheckResult>,
     *     surfaces: array<int, array{label: string, ok: bool, note: ?string}>,
     *     logs: array<int, array{time: string, level: string, message: string}>,
     *     environment: array<string, ?string>,
     * }
     */
    public function collect(): array
    {
        $status = $this->collectStatus();

        return [
            'status' => $status,
            'checks' => $this->runChecks($status),
            'surfaces' => $this->registeredSurfaces(),
            'logs' => $this->internalLogTail(),
            'environment' => $this->environment(),
        ];
    }

    /**
     * Run every configured misconfiguration check against the status array.
     * Each check is isolated: one that throws is skipped, never breaking the page.
     *
     * @param  array<string, mixed>  $status
     * @return array<int, CheckResult>
     */
    public function runChecks(array $status): array
    {
        $checks = config('ranetrace.dashboard.checks', self::DEFAULT_CHECKS);
        $results = [];

        foreach ($checks as $checkClass) {
            try {
                $check = app($checkClass);
                if ($check instanceof Check) {
                    $results[] = $check->run($status);
                }
            } catch (Throwable) {
                // A broken check must never break the dashboard, so skip it.
            }
        }

        return $results;
    }

    /**
     * What the service provider actually wired up given the current config, the
     * "installation truth" view (B2). Read-only introspection; degrades to
     * an empty list rather than throwing.
     *
     * @return array<int, array{label: string, ok: bool, note: ?string}>
     */
    public function registeredSurfaces(): array
    {
        try {
            $webGroup = app('router')->getMiddlewareGroups()['web'] ?? [];
            $pageVisitActive = in_array(TrackPageVisit::class, $webGroup, true);

            $ranetraceChannel = config()->has('logging.channels.ranetrace');

            return [
                $this->surface('JavaScript-error ingest route', Route::has('ranetrace.javascript-errors.store'), 'Active only when javascript_errors.enabled'),
                $this->surface('Dashboard route', Route::has('ranetrace.dashboard')),
                $this->surface('Page-visit middleware (web group)', $pageVisitActive, 'Active only when website_analytics.enabled'),
                $this->surface('@ranetraceErrorTracking Blade directive', isset(Blade::getCustomDirectives()['ranetraceErrorTracking'])),
                $this->surface('Internal log channel', config()->has('logging.channels.ranetrace_internal')),
                $this->surface('Ranetrace log channel', $ranetraceChannel),
            ];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Most-recent internal-log entries at warning level or above. Reads the
     * end of the latest daily file written by the `ranetrace_internal` channel; an
     * absent/unreadable file yields an empty feed rather than an error.
     *
     * The directory and basename come from that channel's own configured path
     * ({@see InternalLogger::channelPath()}), so the reader follows the writer.
     *
     * @return array<int, array{time: string, level: string, message: string}>
     */
    public function internalLogTail(int $limit = self::LOG_TAIL_LIMIT): array
    {
        try {
            $path = InternalLogger::channelPath();

            $files = glob(dirname($path).'/'.basename($path, '.log').'-*.log') ?: [];

            if ($files === []) {
                $files = is_file($path) ? [$path] : [];
            }

            if ($files === []) {
                return [];
            }

            sort($files); // daily filenames sort chronologically

            return $this->parseLogTail($this->readLogEnd(end($files)), $limit);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Environment and version facts (H).
     *
     * @return array<string, ?string>
     */
    public function environment(): array
    {
        return [
            'package' => $this->packageVersion(),
            'laravel' => app()->version(),
            'php' => PHP_VERSION,
            'env' => app()->environment(),
            'queue' => (string) config('queue.default', 'sync'),
            'cache' => (string) config('cache.default', 'file'),
        ];
    }

    /**
     * @return array{label: string, ok: bool, note: ?string}
     */
    protected function surface(string $label, bool $ok, ?string $note = null): array
    {
        return ['label' => $label, 'ok' => $ok, 'note' => $ok ? null : $note];
    }

    /**
     * The last LOG_TAIL_BYTES of a log file from the first line that starts
     * inside them, or an empty string when the file cannot be read.
     */
    protected function readLogEnd(string $file): string
    {
        // PHP remembers the size of the file it last asked for, and the log
        // may have grown since.
        clearstatcache(true, $file);

        $offset = max(0, (int) @filesize($file) - self::LOG_TAIL_BYTES);
        $contents = (string) @file_get_contents($file, offset: $offset, length: self::LOG_TAIL_BYTES);

        return $offset === 0 ? $contents : (string) mb_strstr($contents, "\n", encoding: '8bit');
    }

    /**
     * Extract warning+ entries from raw log contents, keeping the most recent
     * $limit in chronological order. Continuation lines (stack traces) are
     * ignored: only lines that start a log entry are parsed.
     *
     * @return array<int, array{time: string, level: string, message: string}>
     */
    protected function parseLogTail(string $contents, int $limit): array
    {
        $surfaced = ['WARNING', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];
        $entries = [];

        foreach (explode("\n", $contents) as $line) {
            if (! preg_match('/^\[(?<time>[^\]]+)\]\s+\S+\.(?<level>[A-Z]+):\s*(?<msg>.*)$/', $line, $m)) {
                continue;
            }

            if (! in_array($m['level'], $surfaced, true)) {
                continue;
            }

            $entries[] = [
                'time' => $m['time'],
                'level' => $m['level'],
                'message' => mb_substr(mb_trim($m['msg'], encoding: 'UTF-8'), 0, 200, encoding: 'UTF-8'),
            ];
        }

        return array_slice($entries, -$limit);
    }

    /**
     * Installed package version, or null if it cannot be resolved (e.g. running
     * from a path repository without Composer metadata).
     */
    protected function packageVersion(): ?string
    {
        try {
            return InstalledVersions::getPrettyVersion(Endpoints::PACKAGE);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A stored pause as the status reports it, or null when none is stored.
     * `paused` is false for a pause whose end has passed but whose entry the
     * cache still holds.
     *
     * @param  array{paused_until: string, reason: string}|null  $pause
     * @return array{paused: bool, paused_until: string, reason: string, time_remaining_seconds: int}|null
     */
    protected function describePause(?array $pause): ?array
    {
        if ($pause === null) {
            return null;
        }

        return [
            'paused' => $this->pauseManager->isActive($pause),
            'paused_until' => $pause['paused_until'],
            'reason' => $pause['reason'],
            'time_remaining_seconds' => $this->remainingSecondsUntil($pause['paused_until']),
        ];
    }

    /**
     * Whole seconds remaining until a pause's ISO-8601 expiry timestamp, floored
     * at 0. Carbon 3's diffInSeconds() returns a float, so the result is cast to
     * int: both formatDuration() and the JSON `time_remaining_seconds`
     * field require an integer (a float would TypeError under strict_types).
     */
    protected function remainingSecondsUntil(string $until): int
    {
        return (int) max(0, round(Carbon::now()->diffInSeconds(Carbon::parse($until), false)));
    }

    /**
     * Whether the oldest buffered item is older than $window seconds with no
     * successful batch of its type inside that window. An unreadable oldest
     * item has not waited too long.
     */
    protected function hasWaitedTooLong(?int $oldest, ?int $lastBatch, int $now, int $window): bool
    {
        if ($oldest === null || ($now - $oldest) <= $window) {
            return false;
        }

        return $lastBatch === null || ($now - $lastBatch) > $window;
    }

    /**
     * {@see RanetraceBatchBuffer::isOverflowing()}, or false when the store
     * cannot be read.
     */
    protected function isOverflowing(string $feature): bool
    {
        try {
            return $this->buffer->isOverflowing($feature);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * {@see WorkerMarks::readTimestamp()}, or null when the store cannot be
     * read.
     */
    protected function readTimestamp(string $key): ?int
    {
        try {
            return WorkerMarks::readTimestamp($key);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Get count of failed Ranetrace jobs in the last 24 hours.
     */
    protected function getFailedJobsCount(): int
    {
        try {
            return DB::table('failed_jobs')
                ->where('payload', 'like', '%Ranetrace%')
                ->where('failed_at', '>=', Carbon::now()->subDay())
                ->count();
        } catch (Throwable) {
            // Table might not exist or database not available
            return 0;
        }
    }
}
