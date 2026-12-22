<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Pest\Plugins\Tia\Recorder;
use Pest\Support\Container;
use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Dashboard\DashboardData;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Ranetrace\Laravel\RanetraceServiceProvider;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Tests\TestCase;

uses(TestCase::class)->in('Browser', 'Contract', 'Feature', 'Unit');

const QUEUE_ROUTES_SKIP_REASON = 'Queue routes arrived in Laravel 13, so on Laravel 12 no host can route a job away from the default connection.';

const QUEUE_FORWARDS_SKIP_REASON = 'This Laravel version has no queue forwards.';

/**
 * The address of the Tencent Cloud range the 2026 headless browser wave came
 * from, which the bundled snapshot has to list whatever list it is
 * regenerated from.
 */
const TENCENT_CLOUD_ADDRESS = '43.172.0.1';

/**
 * A version 4 UUID in its lowercase canonical form, and nothing else.
 */
const UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

/**
 * Headers Guzzle itself puts on the wire. They are transport bookkeeping rather
 * than anything this SDK chose, so the contract does not name them and the
 * contract header assertions subtract them before comparing.
 *
 * @var list<string>
 */
const CONTRACT_TRANSPORT_HEADERS = ['Host', 'Content-Length'];

/**
 * An unset `RANETRACE_KEY` arrives as null and `RANETRACE_KEY=` as an empty
 * string. A key of nothing but whitespace cannot authenticate either.
 */
dataset('missing ingest keys', [
    'null' => [null],
    'empty' => [''],
    'a space' => [' '],
    'whitespace' => ["\t\n "],
]);

/**
 * Pause entries that do not say when the pause ends. The pause store only
 * writes well-formed entries, so these take another writer or a damaged cache
 * left behind.
 */
dataset('damaged pause entries', [
    'a string' => ['paused'],
    'a number' => [1_731_500_000],
    'an array without paused_until' => [['reason' => '429']],
    'a paused_until that is not a string' => [['paused_until' => ['2099-01-01T00:00:00+00:00'], 'reason' => '429']],
    'a paused_until that is no date' => [['paused_until' => 'not a date', 'reason' => '429']],
    'an empty paused_until' => [['paused_until' => '', 'reason' => '429']],
]);

/**
 * Every file under resources/boost, as sorted absolute paths. Swept
 * recursively rather than as a list of the skills that exist today, so a skill
 * added later is covered the day it lands.
 *
 * TIA: the files are read as text, never executed, so the coverage driver
 * records no edge to them. Each one is linked by hand, or a TIA run replays
 * this sweep's cached pass while the prose it guards changes underneath it.
 * Outside a TIA run the recorder is inactive and the link is a no-op. The
 * Laravel 12 lane resolves Pest 4, which has no TIA plugin and so no recorder.
 *
 * @return list<string>
 */
function boostResourceFiles(): array
{
    $recorder = class_exists(Recorder::class)
        ? Container::getInstance()->get(Recorder::class)
        : null;

    $paths = [];

    foreach (File::allFiles(dirname(__DIR__).'/resources/boost') as $file) {
        $recorder?->linkSource($file->getPathname());

        $paths[] = $file->getPathname();
    }

    sort($paths);

    return $paths;
}

/**
 * Every comment that survived into rendered output, as the lines carrying them.
 *
 * The views under resources/views are what this package sends to a browser, and
 * the notes explaining them are written for whoever maintains them, not for the
 * visitor paying for the bytes on a phone. Blade comments keep those notes in the
 * source and out of the output, so anything found here is either a comment
 * written in the wrong syntax or a Blade comment whose braces were mangled on the
 * way in, which renders as page text.
 *
 * @return list<string>
 */
function commentsIn(string $rendered): array
{
    $found = [];

    foreach (explode("\n", $rendered) as $line) {
        $markers = array_filter(
            ['/*', '<!--', '{--', '--}'],
            static fn (string $marker): bool => str_contains($line, $marker),
        );

        // A bare "//" match would flag every https:// in the output, so a line only
        // counts as a line comment when the slashes start it.
        if ($markers !== [] || preg_match('#^\s*//#', $line) === 1) {
            $found[] = mb_trim($line);
        }
    }

    return $found;
}

/**
 * Run $run once and fail the test with the class and message of whatever it
 * throws, or count one assertion when it throws nothing.
 *
 * Pest's `not->toThrow()` reads an interface name such as `Throwable` as a
 * message to look for rather than a type, so `not->toThrow(Throwable::class)`
 * passes whether the closure throws or not. One `not->toThrow()` per concrete
 * class would run the closure once per class, and callers count what a single
 * run captured.
 */
function expectNoThrow(Closure $run): void
{
    try {
        $run();
    } catch (Throwable $thrown) {
        Assert::fail(sprintf('Expected no exception, but %s was thrown: %s', $thrown::class, $thrown->getMessage()));
    }

    Assert::assertTrue(true);
}

/**
 * Make the default auth guard one whose user lookup throws $message, the way a
 * host's guard does when its session store or user provider is down. It is a
 * real guard behind `Auth::user()` and `$request->user()` alike, not a mocked
 * facade, so every lookup the package makes meets the throw.
 */
function useThrowingAuthGuard(string $message): void
{
    Auth::viaRequest('ranetrace-throwing', static fn (): never => throw new RuntimeException($message));
    Config::set('auth.guards.throwing', ['driver' => 'ranetrace-throwing']);
    Auth::shouldUse('throwing');
}

/**
 * Turn email capture on and sign in a user whose email accessor throws
 * $message, the way a host's model does when its email column cannot be read.
 */
function actingAsUserWhoseEmailThrows(string $message): void
{
    Config::set('ranetrace.errors.capture_user_email', true);

    test()->actingAs(new class(['id' => 7], $message) extends GenericUser
    {
        /**
         * @param  array<string, mixed>  $attributes
         */
        public function __construct(array $attributes, private readonly string $message)
        {
            parent::__construct($attributes);
        }

        public function getAttribute(string $key): mixed
        {
            throw new RuntimeException($this->message);
        }
    });
}

/**
 * Point the batch cache store at an array store whose `add()` throws
 * "cache backend unavailable", as the store of a cache backend that is down
 * does.
 */
function useBatchCacheStoreWhoseAddThrows(): void
{
    Cache::extend('ranetrace-add-throws', fn () => Cache::repository(new class extends ArrayStore
    {
        public function add($key, $value, $seconds): bool
        {
            throw new RuntimeException('cache backend unavailable');
        }
    }));
    Config::set('cache.stores.add-throws', ['driver' => 'ranetrace-add-throws']);
    Config::set('ranetrace.batch.cache_driver', 'add-throws');
}

/**
 * Make Ranetrace's cache store one that throws on every read and write, the
 * way a store that is down or not migrated yet answers.
 */
function useBatchCacheStoreThatThrows(): void
{
    Cache::extend('ranetrace-throws', fn () => Cache::repository(new class extends ArrayStore
    {
        public function get($key): mixed
        {
            throw new RuntimeException('cache backend unavailable');
        }

        public function put($key, $value, $seconds): bool
        {
            throw new RuntimeException('cache backend unavailable');
        }

        public function add($key, $value, $seconds): bool
        {
            throw new RuntimeException('cache backend unavailable');
        }
    }));
    Config::set('cache.stores.throws', ['driver' => 'ranetrace-throws']);
    Config::set('ranetrace.batch.cache_driver', 'throws');
}

/**
 * Point the batch cache store at an array store that can be told to refuse
 * every write, the way Memcached answers a value over its item limit: with
 * false, and no exception. Locks still work.
 *
 * @return Closure(bool): void Tells the store whether to refuse, which it does not until told.
 */
function useBatchCacheStoreThatCanRefuseWrites(): Closure
{
    $store = new class extends ArrayStore
    {
        public bool $refusesWrites = false;

        public function put($key, $value, $seconds): bool
        {
            return ! $this->refusesWrites && parent::put($key, $value, $seconds);
        }
    };

    Cache::extend('ranetrace-refuses', fn () => Cache::repository($store));
    Config::set('cache.stores.refuses', ['driver' => 'ranetrace-refuses']);
    Config::set('ranetrace.batch.cache_driver', 'refuses');

    return function (bool $refuses) use ($store): void {
        $store->refusesWrites = $refuses;
    };
}

/**
 * A data center range list in the shape `GET /data-center-ranges` answers
 * with.
 *
 * @param  list<mixed>  $ipv4
 * @param  list<mixed>  $ipv6
 * @return array<string, mixed>
 */
function dataCenterRangeList(array $ipv4, array $ipv6 = [], string $version = '0123456789abcdef'): array
{
    return [
        'success' => true,
        'version' => $version,
        'generated_at' => '2026-12-17T06:00:00+00:00',
        'ipv4' => $ipv4,
        'ipv6' => $ipv6,
    ];
}

/**
 * This machine's copy of the data center range list, under the test's own
 * storage directory.
 */
function localDataCenterCopyPath(): string
{
    return storage_path(DataCenterRanges::LOCAL_FILE);
}

/**
 * Make this machine's copy of the data center range list old enough that the
 * next lookup checks the cache store for a newer version.
 */
function expireLocalDataCenterCopy(): void
{
    touch(localDataCenterCopyPath(), time() - DataCenterRanges::SYNC_SECONDS - 1);
}

/**
 * Fake the API so that every request gets the 200 the real API gives a batch
 * of one item it processed, which is how `ranetrace:test` counts a test item
 * as accepted.
 */
function fakeAcceptingApi(): void
{
    Http::fake(['*' => Http::response(['success' => true, 'items' => ['received' => 1, 'processed' => 1]])]);
}

/**
 * The default connection is `database` with its default queue `jobs`, and
 * `redis` is another connection whose default queue is `high`.
 */
function useTwoQueueConnections(): void
{
    Config::set('queue.default', 'database');
    Config::set('queue.connections.database.queue', 'jobs');
    Config::set('queue.connections.redis.queue', 'high');
}

/**
 * Whether this Laravel version lacks queue routes, as a `skip()` condition
 * alongside QUEUE_ROUTES_SKIP_REASON.
 */
function withoutQueueRoutes(): bool
{
    return ! app()->bound('queue.routes');
}

/**
 * Whether this Laravel version lacks queue forwards, as a `skip()` condition
 * alongside QUEUE_FORWARDS_SKIP_REASON.
 */
function withoutQueueForwards(): bool
{
    return ! method_exists(app('queue'), 'forward');
}

/**
 * The value a dashboard panel shows beside a label, as decoded text, or an
 * empty string when the label is absent.
 */
function dashboardPanelValue(string $html, string $label): string
{
    preg_match('/'.preg_quote($label, '/').'<\/span>\s*<span class="rt-kv__val rt-kv__val--mono">([^<]*)<\/span>/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

/**
 * Boot the package over a host's published `config/ranetrace.php`: Laravel
 * loads that file into `ranetrace` before any provider registers, and the
 * provider then lays its own defaults underneath it.
 *
 * @param  array<string, mixed>  $published
 */
function registerWithPublishedConfig(array $published): void
{
    Config::set('ranetrace', $published);

    (new RanetraceServiceProvider(app()))->register();
}

/**
 * Run a command and return its exit code and its output.
 *
 * @param  array<string, mixed>  $parameters
 * @return array{0: int, 1: string}
 */
function artisanRun(string $command, array $parameters = []): array
{
    $exitCode = Artisan::call($command, $parameters);

    return [$exitCode, Artisan::output()];
}

/**
 * The text output of `ranetrace:status`, as plain lines without styling tags,
 * after checking that the command exited 0.
 *
 * @param  array<string, mixed>  $options
 */
function statusOutput(array $options = []): string
{
    expect(Artisan::call('ranetrace:status', $options))->toBe(0);

    return Artisan::output();
}

/**
 * The decoded output of `ranetrace:status --json`. Output that is not valid
 * JSON throws.
 *
 * @return array<string, mixed>
 */
function statusJson(): array
{
    return json_decode(mb_trim(statusOutput(['--json' => true])), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Leave an events item in the buffer past the stalled-drain window, with no
 * batch sent.
 */
function stallTheEventsDrain(): void
{
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    test()->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
}

/**
 * Fill the events buffer to 80 percent of its capacity, where status counts
 * it as near capacity.
 */
function fillTheEventsBufferNearCapacity(): void
{
    Config::set('ranetrace.batch.max_buffer_size', 10);

    $buffer = app(RanetraceBatchBuffer::class);

    for ($i = 0; $i < 8; $i++) {
        $buffer->addItem('events', ['event_name' => "e{$i}"]);
    }
}

/**
 * Fill the events buffer to 80 percent of its size in bytes with a few large
 * items.
 */
function fillTheEventsBufferNearItsByteLimit(): void
{
    $itemBytes = (int) (RanetraceBatchBuffer::MAX_BUFFER_BYTES * DashboardData::NEAR_CAPACITY_RATIO / 8);

    app(RanetraceBatchBuffer::class)->addItems('events', array_fill(0, 8, ['blob' => str_repeat('a', $itemBytes)]));
}

/**
 * Put one item more in the events buffer than it holds, so its oldest is
 * dropped.
 */
function overflowTheEventsBuffer(): void
{
    Config::set('ranetrace.batch.max_buffer_size', 10);

    app(RanetraceBatchBuffer::class)->addItems('events', array_fill(0, 11, ['event_name' => 'e1']));
}

/**
 * Record a successful events batch this many seconds ago.
 */
function recordEventsBatchSecondsAgo(int $seconds): void
{
    Cache::store('array')->forever(SendBatchToRanetraceJob::LAST_BATCH_PREFIX.'events', now()->subSeconds($seconds)->timestamp);
}

/**
 * Record an accepted heartbeat this many seconds ago. A negative number puts
 * the stamp in the future, as a clock set back does.
 */
function recordHeartbeatSecondsAgo(int $seconds): void
{
    Cache::store('array')->forever(SendHeartbeatToRanetraceJob::LAST_SENT_KEY, now()->subSeconds($seconds)->timestamp);
}

/**
 * Freeze time, buffer an item for each of $features, let $secondsWaited pass,
 * then pause each of them for $reason, so the pause is in force when the
 * status is read, as it is when the API sets it again on every attempt. By
 * default the items have waited one second past the grace of a pause the API
 * asked for.
 *
 * @param  list<string>  $features
 */
function pauseFeaturesWithItemsWaiting(array $features, string $reason = '403', int $secondsWaited = DashboardData::PAUSED_DRAIN_GRACE_SECONDS + 1): void
{
    test()->freezeTime();
    $buffer = app(RanetraceBatchBuffer::class);

    foreach ($features as $feature) {
        $buffer->addItem($feature, ['message' => 'a']);
    }

    test()->travel($secondsWaited)->seconds();

    foreach ($features as $feature) {
        app(RanetracePauseManager::class)->setFeaturePause($feature, 900, $reason);
    }
}

/**
 * The headers this SDK set on a request, with Guzzle's own removed.
 *
 * @return array<string, string>
 */
function contractSdkHeaders(Request $request): array
{
    $headers = [];

    foreach ($request->headers() as $name => $values) {
        if (in_array($name, CONTRACT_TRANSPORT_HEADERS, true)) {
            continue;
        }

        $headers[$name] = (string) ($values[0] ?? '');
    }

    return $headers;
}

/**
 * The words of three or more capitals in $output, other than the acronyms the
 * package's text may use.
 *
 * @return list<string>
 */
function allCapsWordsBesidesAcronyms(string $output): array
{
    preg_match_all('/(?<!\w)[A-Z]{3,}(?!\w)/u', $output, $matches);

    return array_values(array_diff($matches[0], ['API', 'JSON', 'MCP']));
}

/**
 * Write a pause for $feature into the cache that ended a minute ago. A pause
 * set through the pause manager carries its end as its cache lifetime, so it
 * would leave the cache when it ends rather than stay as an expired entry.
 */
function storeExpiredFeaturePause(string $feature, string $reason = '429'): void
{
    Cache::store('array')->forever("ranetrace.feature.{$feature}.pause", [
        'paused_until' => now()->subMinute()->toIso8601String(),
        'reason' => $reason,
    ]);
}

/**
 * The data of the one item of $type the capture path buffered, after checking
 * that it is the only one.
 *
 * @return array<string, mixed>
 */
function onlyBufferedItem(string $type): array
{
    $items = (new RanetraceBatchBuffer)->getItems($type, 10);

    expect($items)->toHaveCount(1);

    return $items[0]['data'];
}

/**
 * What the package wrote to today's internal log file, or nothing when it
 * wrote no line yet.
 */
function internalLogText(): string
{
    $file = InternalLogger::todaysFile();

    return is_file($file) ? (string) file_get_contents($file) : '';
}

/**
 * Route the internal log channel to a spy and return it, so a test can check
 * afterwards what the package logged there.
 */
function spyOnInternalLog(): MockInterface
{
    $logger = Mockery::spy(LoggerInterface::class);
    Log::shouldReceive('channel')->with('ranetrace_internal')->andReturn($logger);

    return $logger;
}

/**
 * Headers a real browser sends, which pass the middleware's bot checks, so a
 * test can isolate a single skip rule. The Chrome 91 user agent is old enough
 * that the middleware does not ask it for client hints.
 *
 * @return array<string, string>
 */
function humanBrowserHeaders(): array
{
    return [
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
        'Accept-Language' => 'en-US,en;q=0.9',
    ];
}

/**
 * The same browser headers with a caller-chosen user agent. No Sec-* header is
 * included: the client-hint tests each add back exactly the ones they are about.
 *
 * @return array<string, string>
 */
function browserHeadersWithUserAgent(string $userAgent): array
{
    return array_merge(humanBrowserHeaders(), ['User-Agent' => $userAgent]);
}
