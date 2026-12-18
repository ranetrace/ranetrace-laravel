<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Ranetrace\Laravel\Jobs\RefreshDataCenterRangesJob;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;

test('a run dispatches one data center range refresh on the batch queue', function (): void {
    Bus::fake();
    Config::set('ranetrace.batch.queue_name', 'ranetrace-batches');

    $this->artisan('ranetrace:work')
        ->expectsOutput('Dispatched data center range refresh job.')
        ->assertSuccessful();

    Bus::assertDispatchedTimes(RefreshDataCenterRangesJob::class, 1);
    Bus::assertDispatched(RefreshDataCenterRangesJob::class, fn (RefreshDataCenterRangesJob $job): bool => $job->queue === 'ranetrace-batches');
});

test('the refresh follows a queue route that sends the batch job to another connection', function (): void {
    Bus::fake();
    useTwoQueueConnections();
    Queue::route(SendBatchToRanetraceJob::class, 'ranetrace', 'redis');

    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertDispatched(
        RefreshDataCenterRangesJob::class,
        fn (RefreshDataCenterRangesJob $job): bool => $job->connection === 'redis' && $job->queue === 'ranetrace',
    );
})->skip(withoutQueueRoutes(...), QUEUE_ROUTES_SKIP_REASON);

test('runs within a day of the last refresh dispatch none, and the first run after it dispatches one', function (): void {
    $this->freezeTime();
    Bus::fake();

    $this->artisan('ranetrace:work')->assertSuccessful();
    $this->travel(RefreshDataCenterRangesJob::DISPATCH_CLAIM_SECONDS - 1)->seconds();
    $this->artisan('ranetrace:work')->doesntExpectOutput('Dispatched data center range refresh job.')->assertSuccessful();

    Bus::assertDispatchedTimes(RefreshDataCenterRangesJob::class, 1);

    $this->travel(1)->seconds();
    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertDispatchedTimes(RefreshDataCenterRangesJob::class, 2);
});

test('runs per type dispatch one refresh between them', function (): void {
    Bus::fake();

    foreach (RanetraceBatchBuffer::TYPES as $type) {
        $this->artisan('ranetrace:work', ['--type' => $type])->assertSuccessful();
    }

    Bus::assertDispatchedTimes(RefreshDataCenterRangesJob::class, 1);
});

test('a claim the job shortened lets the next refresh go out an hour later', function (): void {
    $this->freezeTime();
    Bus::fake();

    $this->artisan('ranetrace:work')->assertSuccessful();
    BatchConfig::cacheStore()->put(RefreshDataCenterRangesJob::DISPATCH_CLAIM_KEY, now()->getTimestamp(), RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS);
    $this->travel(RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS)->seconds();
    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertDispatchedTimes(RefreshDataCenterRangesJob::class, 2);
});

test('without an ingest key no refresh is dispatched', function (?string $key): void {
    Bus::fake();
    Config::set('ranetrace.key', $key);

    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertNotDispatched(RefreshDataCenterRangesJob::class);
})->with('missing ingest keys');

test('no refresh is dispatched while nothing would read the list', function (string $key, mixed $value): void {
    Bus::fake();
    Config::set($key, $value);

    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertNotDispatched(RefreshDataCenterRangesJob::class);
    Bus::assertDispatchedTimes(SendHeartbeatToRanetraceJob::class, 1);
})->with([
    'website analytics off' => ['ranetrace.website_analytics.enabled', false],
    'the data center filter off' => ['ranetrace.website_analytics.bot_detection.exclude_data_center_ips', false],
]);

test('under a global pause no refresh is dispatched', function (): void {
    Bus::fake();
    app(RanetracePauseManager::class)->setGlobalPause(900, '401');

    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertNotDispatched(RefreshDataCenterRangesJob::class);
});

test('with the master switch off no refresh is dispatched', function (): void {
    Bus::fake();
    Config::set('ranetrace.enabled', false);

    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertNotDispatched(RefreshDataCenterRangesJob::class);
});

test('a refresh that cannot be dispatched leaves the run successful and logs why', function (): void {
    Bus::shouldReceive('dispatch')
        ->with(Mockery::type(RefreshDataCenterRangesJob::class))
        ->once()
        ->andThrow(new RuntimeException('queue backend unavailable'));
    Bus::shouldReceive('dispatch')->with(Mockery::type(SendHeartbeatToRanetraceJob::class));

    $this->artisan('ranetrace:work')
        ->doesntExpectOutput('Dispatched data center range refresh job.')
        ->assertSuccessful();

    expect((string) file_get_contents(InternalLogger::todaysFile()))
        ->toContain('Data center range refresh job could not be dispatched {"exception":"queue backend unavailable"}');
});

test('a refresh that could not be dispatched is tried again an hour later', function (): void {
    $this->freezeTime();
    $attempts = 0;
    Bus::shouldReceive('dispatch')
        ->with(Mockery::type(RefreshDataCenterRangesJob::class))
        ->andReturnUsing(function () use (&$attempts): never {
            $attempts++;

            throw new RuntimeException('queue backend unavailable');
        });
    Bus::shouldReceive('dispatch')->with(Mockery::type(SendHeartbeatToRanetraceJob::class));

    $this->artisan('ranetrace:work')->assertSuccessful();
    $this->travel(RefreshDataCenterRangesJob::RETRY_CLAIM_SECONDS - 1)->seconds();
    $this->artisan('ranetrace:work')->assertSuccessful();

    expect($attempts)->toBe(1);

    $this->travel(1)->seconds();
    $this->artisan('ranetrace:work')->assertSuccessful();

    expect($attempts)->toBe(2);
});

test('a cache store that cannot claim the refresh leaves the run successful', function (): void {
    Bus::fake();
    useBatchCacheStoreWhoseAddThrows();

    $this->artisan('ranetrace:work')->assertSuccessful();

    Bus::assertNotDispatched(RefreshDataCenterRangesJob::class);
});
