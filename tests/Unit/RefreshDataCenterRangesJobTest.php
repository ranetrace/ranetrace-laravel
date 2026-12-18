<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Jobs\RefreshDataCenterRangesJob;
use Ranetrace\Laravel\Services\RanetraceApiClient;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\BatchConfig;

beforeEach(function (): void {
    Config::set('ranetrace.key', 'test-api-key');
});

function handleDataCenterRangesJob(): void
{
    (new RefreshDataCenterRangesJob)->handle(app(RanetraceApiClient::class));
}

/**
 * Store a list and hold a fresh daily claim, as a worker that downloaded a
 * list and dispatched the next refresh would have.
 */
function storeListAndClaim(): void
{
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24'], ['2001:db8:1::/48']));
    BatchConfig::cacheStore()->add(RefreshDataCenterRangesJob::DISPATCH_CLAIM_KEY, now()->getTimestamp(), RefreshDataCenterRangesJob::DISPATCH_CLAIM_SECONDS);
}

function refreshClaimIsHeld(): bool
{
    return BatchConfig::cacheStore()->has(RefreshDataCenterRangesJob::DISPATCH_CLAIM_KEY);
}

/**
 * Make Ranetrace's cache store $store, a double of the array store.
 */
function useRangesJobCacheStore(ArrayStore $store): void
{
    Cache::extend('ranetrace-ranges-job', fn () => Cache::repository($store));
    Config::set('cache.stores.ranges-job', ['driver' => 'ranetrace-ranges-job']);
    Config::set('ranetrace.batch.cache_driver', 'ranges-job');
}

test('a list the API sends is stored', function (): void {
    Http::fake(['api.ranetrace.com/*' => Http::response(
        dataCenterRangeList(['198.51.100.0/24'], [], 'fedcba9876543210'),
        200,
        ['ETag' => '"fedcba9876543210"'],
    )]);

    handleDataCenterRangesJob();

    expect(DataCenterRanges::downloadedVersion())->toBe('fedcba9876543210')
        ->and(DataCenterRanges::contains('198.51.100.10'))->toBeTrue();
});

test('the request is a GET with the ingest key and without a version when no list is downloaded', function (): void {
    Http::fake(['api.ranetrace.com/*' => Http::response(dataCenterRangeList(['198.51.100.0/24']))]);

    handleDataCenterRangesJob();

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        expect($request->method())->toBe('GET')
            ->and($request->url())->toBe('https://api.ranetrace.com/v1/data-center-ranges')
            ->and($request->header('Authorization'))->toBe(['Bearer test-api-key'])
            ->and($request->header('User-Agent'))->toBe(['Ranetrace-Laravel/DataCenterRanges/1.0'])
            ->and($request->header('Accept'))->toBe(['application/json'])
            ->and($request->header('Ranetrace-API-Version'))->toBe(['1.0'])
            ->and($request->hasHeader('If-None-Match'))->toBeFalse();

        return true;
    });
});

test('the request names the downloaded version in If-None-Match', function (): void {
    storeListAndClaim();
    Http::fake(['api.ranetrace.com/*' => Http::response(null, 304)]);

    handleDataCenterRangesJob();

    Http::assertSent(fn (Request $request): bool => $request->header('If-None-Match') === ['"0123456789abcdef"']);
});

test('an answer that the list is current keeps it for another 30 days and leaves the daily claim alone', function (): void {
    $this->freezeTime();
    storeListAndClaim();
    $this->travel(29)->days();
    BatchConfig::cacheStore()->put(RefreshDataCenterRangesJob::DISPATCH_CLAIM_KEY, now()->getTimestamp(), RefreshDataCenterRangesJob::DISPATCH_CLAIM_SECONDS);
    Http::fake(['api.ranetrace.com/*' => Http::response(null, 304)]);

    handleDataCenterRangesJob();

    $this->travel(RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS + 1)->seconds();

    expect(refreshClaimIsHeld())->toBeTrue();

    $this->travel(2)->days();

    expect(DataCenterRanges::downloadedVersion())->toBe('0123456789abcdef')
        ->and(DataCenterRanges::contains('203.0.113.10'))->toBeTrue();
});

test('an answer that the list is current with no downloaded list left asks again within the hour', function (): void {
    $this->freezeTime();
    BatchConfig::cacheStore()->add(RefreshDataCenterRangesJob::DISPATCH_CLAIM_KEY, now()->getTimestamp(), RefreshDataCenterRangesJob::DISPATCH_CLAIM_SECONDS);
    Http::fake(['api.ranetrace.com/*' => Http::response(null, 304)]);

    handleDataCenterRangesJob();

    expect(internalLogText())->toContain('there is no downloaded list to keep');

    $this->travel(RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS)->seconds();

    expect(refreshClaimIsHeld())->toBeFalse();
});

test('a list the cache store refuses to hold without throwing is logged and asked for again within the hour', function (): void {
    $this->freezeTime();
    // As Memcached answers for an item over its size limit.
    useRangesJobCacheStore(new class extends ArrayStore
    {
        public function put($key, $value, $seconds): bool
        {
            return $key === DataCenterRanges::CACHE_KEY ? false : parent::put($key, $value, $seconds);
        }
    });
    BatchConfig::cacheStore()->add(RefreshDataCenterRangesJob::DISPATCH_CLAIM_KEY, now()->getTimestamp(), RefreshDataCenterRangesJob::DISPATCH_CLAIM_SECONDS);
    Http::fake(['api.ranetrace.com/*' => Http::response(dataCenterRangeList(['198.51.100.0/24'], [], 'fedcba9876543210'))]);

    handleDataCenterRangesJob();

    $log = internalLogText();

    expect(DataCenterRanges::downloadedVersion())->toBeNull()
        ->and($log)->toContain('The data center range list could not be written to the cache store {"reason":');

    $this->travel(RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS - 1)->seconds();

    expect(refreshClaimIsHeld())->toBeTrue();

    $this->travel(1)->seconds();

    expect(refreshClaimIsHeld())->toBeFalse();
});

test('an answer that the list is current whose renewal cannot be written logs the write, not a missing list', function (): void {
    $store = new class extends ArrayStore
    {
        public bool $throwsOnPut = false;

        public function put($key, $value, $seconds): bool
        {
            if ($this->throwsOnPut) {
                throw new RuntimeException('cache backend unavailable');
            }

            return parent::put($key, $value, $seconds);
        }
    };
    useRangesJobCacheStore($store);
    storeListAndClaim();
    $store->throwsOnPut = true;
    Http::fake(['api.ranetrace.com/*' => Http::response(null, 304)]);

    handleDataCenterRangesJob();

    $log = internalLogText();

    expect($log)->toContain('The data center range list could not be written to the cache store {"exception":"cache backend unavailable"}')
        ->and($log)->not->toContain('there is no downloaded list to keep');
});

test('an answer without a usable list keeps the current list, asks again within the hour and pauses nothing', function (Closure $answer, string $logged): void {
    $this->freezeTime();
    storeListAndClaim();
    $attempts = 0;
    Http::fake(['api.ranetrace.com/*' => function () use ($answer, &$attempts) {
        $attempts++;

        return $answer();
    }]);
    $pauseManager = app(RanetracePauseManager::class);

    expectNoThrow(handleDataCenterRangesJob(...));

    expect($attempts)->toBe(1)
        ->and(DataCenterRanges::downloadedVersion())->toBe('0123456789abcdef')
        ->and(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
        ->and($pauseManager->getGlobalPause())->toBeNull()
        ->and(internalLogText())->toContain($logged);

    foreach (RanetraceBatchBuffer::TYPES as $type) {
        expect($pauseManager->getFeaturePause($type))->toBeNull();
    }

    $this->travel(RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS - 1)->seconds();

    expect(refreshClaimIsHeld())->toBeTrue();

    $this->travel(1)->seconds();

    expect(refreshClaimIsHeld())->toBeFalse();
})->with([
    'an API without the endpoint' => [fn () => Http::response(['message' => 'Not Found'], 404), 'Data center range list was not refreshed {"status":404'],
    'a rejected key' => [fn () => Http::response(['success' => false, 'error' => ['message' => 'Unauthenticated.']], 401), '"status":401,"message":"Unauthenticated."'],
    'a rate limit' => [fn () => Http::response(['success' => false, 'error' => ['message' => 'Too Many Attempts.']], 429, ['Retry-After' => '60']), '"status":429'],
    'no list yet' => [fn () => Http::response(['success' => false, 'error' => ['message' => 'No list yet.']], 503, ['Retry-After' => '3600']), '"status":503'],
    'a server error' => [fn () => Http::response(['message' => 'Server Error'], 500), '"status":500'],
    'a timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds'), '"status":0,"message":"Operation timed out after 30001 milliseconds"'],
    'a 200 with an HTML body' => [fn () => Http::response('<html><body>Maintenance</body></html>', 200, ['Content-Type' => 'text/html']), '"status":200,"message":"Invalid response format"'],
    'a 200 with an empty body' => [fn () => Http::response('', 200), '"status":200'],
    'a refused list' => [fn () => Http::response(dataCenterRangeList(['198.51.100.0/24'], [], 'NOT-HEX')), 'The version is missing'],
    'a list with one over-broad range' => [fn () => Http::response(dataCenterRangeList(['198.51.100.0/24', '0.0.0.0/0'], [], 'fedcba9876543210')), 'An ipv4 entry is broader than /8'],
]);

test('a cache store that cannot be used makes the job log and return, not throw', function (): void {
    Http::fake(['api.ranetrace.com/*' => Http::response(dataCenterRangeList(['198.51.100.0/24']))]);
    useBatchCacheStoreThatThrows();

    expectNoThrow(handleDataCenterRangesJob(...));

    expect(internalLogText())
        ->toContain('The data center range list could not be written to the cache store')
        ->toContain('The data center range refresh claim could not be shortened');
});

test('a client that throws makes the job log and return, not throw, and ask again within the hour', function (): void {
    $this->freezeTime();
    storeListAndClaim();
    $this->mock(RanetraceApiClient::class)
        ->shouldReceive('fetchDataCenterRanges')
        ->andThrow(new RuntimeException('client exploded'));

    expectNoThrow(handleDataCenterRangesJob(...));

    expect(internalLogText())->toContain('Data center range refresh failed {"exception":"client exploded"}');

    $this->travel(RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS - 1)->seconds();

    expect(refreshClaimIsHeld())->toBeTrue();

    $this->travel(1)->seconds();

    expect(refreshClaimIsHeld())->toBeFalse();
});

test('a job the queue worker ends from outside asks again within the hour', function (): void {
    $this->freezeTime();
    storeListAndClaim();

    (new RefreshDataCenterRangesJob)->failed(new RuntimeException('timed out'));

    $this->travel(RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS)->seconds();

    expect(refreshClaimIsHeld())->toBeFalse();
});

test('the job is tried once', function (): void {
    expect((new RefreshDataCenterRangesJob)->tries)->toBe(1);
});
