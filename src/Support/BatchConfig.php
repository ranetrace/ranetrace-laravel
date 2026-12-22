<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Ranetrace\Laravel\Jobs\BaseRanetraceJob;
use Ranetrace\Laravel\Jobs\HandleErrorJob;
use Ranetrace\Laravel\Jobs\HandleEventJob;
use Ranetrace\Laravel\Jobs\HandleJavaScriptErrorJob;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Jobs\HandlePageVisitJob;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use ReflectionClass;
use Throwable;

/**
 * The batch pipeline's cache store, its buffer size, its lock wait, its request
 * timeouts and the queues Ranetrace jobs go to, read in one place.
 *
 * `ranetrace.batch.cache_driver` names the store the buffers, pauses, drain
 * timestamps, capture throttle and beacon marks all live in, so every reader
 * has to land on the same store. A value nobody set arrives as null
 * (`RANETRACE_BATCH_CACHE_DRIVER=null`) or as an empty string
 * (`RANETRACE_BATCH_CACHE_DRIVER=`), and `Cache::store('')` throws where
 * `Cache::store(null)` means the default, so both are resolved here to the
 * app's default store by its real name.
 */
final class BatchConfig
{
    /**
     * Each feature's config path and the job its queue name applies to.
     *
     * @var array<string, class-string<BaseRanetraceJob|SendBatchToRanetraceJob>>
     */
    public const array FEATURE_JOBS = [
        'ranetrace.batch' => SendBatchToRanetraceJob::class,
        'ranetrace.errors' => HandleErrorJob::class,
        'ranetrace.events' => HandleEventJob::class,
        'ranetrace.logging' => HandleLogJob::class,
        'ranetrace.javascript_errors' => HandleJavaScriptErrorJob::class,
        'ranetrace.website_analytics' => HandlePageVisitJob::class,
    ];

    private const int DEFAULT_MAX_BUFFER_SIZE = 5000;

    private const float DEFAULT_LOCK_WAIT_SECONDS = 1.0;

    private const int DEFAULT_TIMEOUT_SECONDS = 10;

    /**
     * What the status output, the checks and the dashboard add after a store
     * name that came from `cache.default` rather than from Ranetrace's config.
     */
    private const string APP_DEFAULT_STORE_NOTE = "the app's default store";

    /**
     * How a queue nobody named is described: the job is dispatched with no
     * queue, so it lands on its connection's default.
     */
    private const string CONNECTION_DEFAULT_QUEUE = "the connection's default queue";

    /**
     * The name of the cache store the batch pipeline uses.
     */
    public static function cacheStoreName(): string
    {
        $configured = config('ranetrace.batch.cache_driver');

        return filled($configured) ? (string) $configured : (string) config('cache.default');
    }

    /**
     * Whether the store came from `cache.default` because none was configured.
     */
    public static function cacheStoreIsAppDefault(): bool
    {
        return blank(config('ranetrace.batch.cache_driver'));
    }

    public static function cacheStore(): Repository
    {
        return Cache::store(self::cacheStoreName());
    }

    /**
     * A store name as the status output and the dashboard print it.
     */
    public static function describeCacheStore(string $name, bool $isAppDefault): string
    {
        return $isAppDefault ? $name.' ('.self::APP_DEFAULT_STORE_NOTE.')' : $name;
    }

    /**
     * The most items one buffer holds. A value from the environment arrives as
     * a string, and one that is not a number above zero means the default. This
     * must stay in step with `Ranetrace\Php\Buffer\FileBuffer`.
     */
    public static function maxBufferSize(): int
    {
        return self::numberAboveZero('ranetrace.batch.max_buffer_size') ?? self::DEFAULT_MAX_BUFFER_SIZE;
    }

    /**
     * Seconds to wait for a buffer's lock. Zero does not wait at all, so a value
     * that is not a number, such as a blank variable, may not be cast to it: it
     * means the default.
     */
    public static function lockWaitSeconds(): float
    {
        $configured = config('ranetrace.batch.lock_wait');

        return is_numeric($configured) ? (float) $configured : self::DEFAULT_LOCK_WAIT_SECONDS;
    }

    /**
     * Seconds a request with a batch may take, for a config key such as
     * `ranetrace.errors.timeout`. A value that is not a number above zero means
     * the default: cast to an int it would be 0, which Guzzle reads as no
     * timeout at all. This must stay in step with `ranetrace/ranetrace-php`'s
     * `Worker::timeout()`.
     */
    public static function timeoutSeconds(string $key): int
    {
        return self::numberAboveZero($key) ?? self::DEFAULT_TIMEOUT_SECONDS;
    }

    /**
     * The queue batch jobs are dispatched to, or null for the connection's
     * default queue.
     */
    public static function queueName(): ?string
    {
        return self::featureQueueName('ranetrace.batch');
    }

    /**
     * The queue a feature's jobs are dispatched to, read from
     * `{$featureConfigPath}.queue_name` (for example `ranetrace.errors`), or
     * null for the connection's default queue when it is null or blank.
     */
    public static function featureQueueName(string $featureConfigPath): ?string
    {
        $configured = config($featureConfigPath.'.queue_name');

        return filled($configured) ? (string) $configured : null;
    }

    /**
     * The connection a Ranetrace job is dispatched on, resolved the way the bus
     * dispatcher resolves it: the job's own connection (none of Ranetrace's
     * jobs sets one), else the connection a queue route registered for the
     * job's class, a parent, an interface or a trait names, or the connection
     * the job's queue is forwarded to, else `queue.default`.
     */
    public static function jobConnectionName(BaseRanetraceJob|SendBatchToRanetraceJob $job): string
    {
        return $job->connection
            ?? self::queueRoutes()?->getConnection($job)
            ?? (string) config('queue.default');
    }

    /**
     * The queue a Ranetrace job is pushed to, before forwards apply, or null
     * for its connection's default queue: the job's own queue, which its
     * constructor sets to the feature's queue name, else the queue a queue
     * route for the job names.
     */
    public static function jobQueueName(BaseRanetraceJob|SendBatchToRanetraceJob $job): ?string
    {
        return $job->queue ?? self::queueRoutes()?->getQueue($job);
    }

    /**
     * Whether a Ranetrace job lands on the queue that `queue:work` without
     * `--queue` drains on the job's connection. A connection forwards both
     * the queue a job is pushed to and the queue a worker pops from, so both
     * are compared after their forwards.
     */
    public static function jobLandsOnConnectionDefaultQueue(BaseRanetraceJob|SendBatchToRanetraceJob $job): bool
    {
        $connectionName = self::jobConnectionName($job);
        $defaultQueue = self::connectionDefaultQueueName($connectionName);

        return self::forwardedQueueName(self::jobQueueName($job) ?? $defaultQueue, $connectionName)
            === self::forwardedQueueName($defaultQueue, $connectionName);
    }

    /**
     * The queue a Ranetrace job lands on once queue forwards apply, or null
     * when nothing names a queue for it, so it lands on its connection's
     * default queue.
     */
    public static function jobLandingQueueName(BaseRanetraceJob|SendBatchToRanetraceJob $job): ?string
    {
        return self::forwardedQueueName(self::jobQueueName($job), self::jobConnectionName($job));
    }

    /**
     * A feature's job with the queue its constructor would give it, built
     * without the constructor because a queue route matches on the class
     * alone and the constructors' payload arguments play no part in where the
     * job lands.
     *
     * @throws InvalidArgumentException When no job belongs to the path.
     */
    public static function jobAsDispatched(string $featureConfigPath): BaseRanetraceJob|SendBatchToRanetraceJob
    {
        $jobClass = self::FEATURE_JOBS[$featureConfigPath]
            ?? throw new InvalidArgumentException("No Ranetrace job is dispatched for [{$featureConfigPath}].");

        $job = (new ReflectionClass($jobClass))->newInstanceWithoutConstructor();
        $job->onQueue(self::featureQueueName($featureConfigPath));

        return $job;
    }

    /**
     * Whether a feature's captured item waits for a queue worker before it is
     * buffered. It does not when the feature's queue is off, or when its job's
     * connection runs a job itself: `sync`, and `deferred` and `background`,
     * which extend it. A connection that cannot be resolved counts as one
     * that waits.
     *
     * @param  string  $featureConfigPath  Such as `ranetrace.errors`.
     */
    public static function featureWaitsForWorker(string $featureConfigPath): bool
    {
        return self::isFeatureQueued($featureConfigPath)
            && ! self::featureQueueConnection($featureConfigPath) instanceof SyncQueue;
    }

    /**
     * Whether a feature's captured item is in the buffer by the time the call
     * that captured it returns: its queue is off, or its job's connection is
     * `sync` itself. `deferred` runs the job once the command or request has
     * ended and `background` in another process, so neither qualifies.
     *
     * @param  string  $featureConfigPath  Such as `ranetrace.errors`.
     */
    public static function featureBuffersBeforeReturning(string $featureConfigPath): bool
    {
        if (! self::isFeatureQueued($featureConfigPath)) {
            return true;
        }

        $connection = self::featureQueueConnection($featureConfigPath);

        return $connection !== null && $connection::class === SyncQueue::class;
    }

    /**
     * A queue as the status output and the dashboard print it: the queue
     * name, the connection when one is given and it is not `queue.default`,
     * and the configured name when a forward sent the job elsewhere.
     */
    public static function describeQueue(?string $name, ?string $connectionName = null, ?string $configuredName = null): string
    {
        $isOtherConnection = $connectionName !== null && $connectionName !== (string) config('queue.default');

        if ($name === null) {
            return $isOtherConnection ? 'the default queue on '.$connectionName : self::CONNECTION_DEFAULT_QUEUE;
        }

        $description = $isOtherConnection ? $name.' on '.$connectionName : $name;

        return $configuredName !== null && $configuredName !== $name
            ? $description.' (forwarded from '.$configuredName.')'
            : $description;
    }

    /**
     * Where a feature's job lands, as the test commands print it, for a
     * feature config path such as `ranetrace.errors`. It follows queue routes
     * and forwards so the commands agree with the status output.
     */
    public static function describeFeatureQueue(string $featureConfigPath): string
    {
        $job = self::jobAsDispatched($featureConfigPath);

        return self::describeQueue(
            self::jobLandingQueueName($job),
            self::jobConnectionName($job),
            self::featureQueueName($featureConfigPath),
        );
    }

    /**
     * A config value as an int, or null when it is not a number above zero.
     */
    private static function numberAboveZero(string $key): ?int
    {
        $configured = config($key);

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : null;
    }

    /**
     * Whether a feature hands its items to the queue. `ranetrace.batch` has no
     * switch for it: its jobs are always queued.
     */
    private static function isFeatureQueued(string $featureConfigPath): bool
    {
        $switch = $featureConfigPath.'.queue';

        return ! array_key_exists($switch, SwitchConfig::SWITCHES) || SwitchConfig::isOn($switch);
    }

    /**
     * The queue connection a feature's job is dispatched on, resolved, or null
     * when it cannot be resolved.
     */
    private static function featureQueueConnection(string $featureConfigPath): ?Queue
    {
        try {
            return app('queue')->connection(self::jobConnectionName(self::jobAsDispatched($featureConfigPath)));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The default queue of a queue connection, or null when that connection
     * names no queue.
     */
    private static function connectionDefaultQueueName(string $connectionName): ?string
    {
        $queue = config("queue.connections.{$connectionName}.queue");

        return filled($queue) ? (string) $queue : null;
    }

    /**
     * The queue a connection really uses for a queue name once queue forwards
     * apply.
     */
    private static function forwardedQueueName(?string $queue, string $connectionName): ?string
    {
        $routes = self::queueRoutes();

        if ($queue === null || $routes === null || ! method_exists($routes, 'forwardedQueue')) {
            return $queue;
        }

        return $routes->forwardedQueue($queue, $connectionName);
    }

    /**
     * The host's queue routes, or null where the framework has none (Laravel
     * 12). Untyped because `Illuminate\Queue\QueueRoutes` does not exist
     * there either.
     */
    private static function queueRoutes(): mixed
    {
        return app()->bound('queue.routes') ? app('queue.routes') : null;
    }
}
