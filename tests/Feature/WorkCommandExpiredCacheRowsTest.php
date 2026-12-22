<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Ranetrace\Laravel\Services\ExpiredCacheRows;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\VisitVerificationMark;
use Ranetrace\Laravel\Tests\DatabaseTables;

beforeEach(function (): void {
    $this->freezeTime();
    Bus::fake();
    DatabaseTables::useConnection();
});

/**
 * @param  array<int, string>  $keys
 */
function insertCacheRows(array $keys, int $expiresInSeconds): void
{
    foreach (array_chunk($keys, 500) as $chunk) {
        DB::table('cache')->insert(array_map(fn (string $key): array => [
            'key' => $key,
            'value' => serialize(true),
            'expiration' => now()->getTimestamp() + $expiresInSeconds,
        ], $chunk));
    }
}

test('a work run deletes the expired rows Ranetrace left in the cache table', function (): void {
    DatabaseTables::useCacheStore();
    VisitVerificationMark::put('seen');
    (new RanetraceBatchBuffer)->addItem('events', ['event_name' => 'kept']);

    $this->travel(1)->days();
    $this->artisan('ranetrace:work')->assertSuccessful();

    expect(DB::table('cache')->where('key', 'like', '%visit_verified%')->count())->toBe(0)
        ->and((new RanetraceBatchBuffer)->count('events'))->toBe(1);
});

test('no other row is deleted, however much its key looks like one of Ranetrace', function (string $prefix, array $others): void {
    DatabaseTables::useCacheStore(prefix: $prefix);
    insertCacheRows([$prefix.'ranetrace:mine', ...$others], expiresInSeconds: -1);
    insertCacheRows([$prefix.'ranetrace:live'], expiresInSeconds: 1);

    $this->artisan('ranetrace:work')->assertSuccessful();

    $left = DB::table('cache')->pluck('key')->all();
    expect($left)->toContain($prefix.'ranetrace:live', ...$others)
        ->and(in_array($prefix.'ranetrace:mine', $left, true))->toBeFalse();
})->with([
    'the application\'s own rows' => ['app-cache-', ['app-cache-user:1', 'app-cache-ranetrace', 'app-cache-ranetracer:1', 'ranetrace:1', 'other-app-cache-ranetrace:1']],
    'an underscore in the prefix' => ['my_app_', ['my-app-ranetrace:1', 'myXappXranetrace:1']],
    'a percent sign in the prefix' => ['my%app', ['my-other-appranetrace:1']],
    'the escape character in the prefix' => ['app!_', ['app!xranetrace:1', 'app_ranetrace:1']],
    'another case' => ['app-', ['APP-ranetrace:1', 'app-Ranetrace:1']],
    'no prefix' => ['', ['user:1', 'app-ranetrace:1']],
]);

test('one run deletes a bounded number of rows and the next one goes on', function (): void {
    DatabaseTables::useCacheStore();
    insertCacheRows(array_map(fn (int $n): string => "app-cache-ranetrace:visit_verified:{$n}", range(1, 12_000)), expiresInSeconds: -1);
    $expired = fn (): int => DB::table('cache')->where('key', 'like', '%visit_verified%')->count();

    $this->artisan('ranetrace:work')->assertSuccessful();
    expect($expired())->toBe(2000);

    $this->artisan('ranetrace:work')->assertSuccessful();
    expect($expired())->toBe(2000);

    $this->travel(ExpiredCacheRows::CLAIM_SECONDS)->seconds();
    $this->artisan('ranetrace:work')->assertSuccessful();
    expect($expired())->toBe(0);
});

test('a delete that fails is one warning and leaves the run successful', function (): void {
    DatabaseTables::useCacheStore();
    insertCacheRows(['app-cache-ranetrace:1'], expiresInSeconds: -1);
    DB::statement("create trigger refuse before delete on cache begin select raise(abort, 'no delete today'); end");

    $this->artisan('ranetrace:work')->assertSuccessful();
    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertDispatched(SendHeartbeatToRanetraceJob::class);
    expect(mb_substr_count(internalLogText(), 'Expired cache rows could not be deleted', 'UTF-8'))->toBe(1);
});

test('a store that expires its own keys is left alone', function (): void {
    $this->artisan('ranetrace:work')->assertSuccessful();

    expect(BatchConfig::cacheStore()->has(ExpiredCacheRows::CLAIM_KEY))->toBeFalse();
});
