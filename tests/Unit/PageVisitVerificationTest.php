<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Ranetrace\Laravel\Jobs\HandlePageVisitJob;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Support\VisitVerificationMark;

/*
 * The delayed page visit job resolves `verified_human` by reading the mark the
 * beacon endpoint left for its view token. These tests run the job directly and
 * inspect what actually reached the buffer, which is what will reach the wire.
 */

/**
 * Run the job and return the single payload it buffered.
 *
 * @param  array<string, mixed>  $visitData
 * @return array<string, mixed>
 */
function bufferedPageVisit(array $visitData): array
{
    $buffer = new RanetraceBatchBuffer;

    (new HandlePageVisitJob($visitData))->handle($buffer);

    return $buffer->getItems('page_visits', 1)[0]['data'];
}

test('a marked view is buffered as verified, and the mark is consumed', function (): void {
    $token = (string) Str::uuid();
    VisitVerificationMark::put($token);

    $payload = bufferedPageVisit([
        'path' => '/pricing',
        'verified_human' => false,
        'view_token' => $token,
    ]);

    expect($payload['verified_human'])->toBeTrue()
        // The token is a local correlation handle: it must never reach the wire.
        ->and($payload)->not->toHaveKey('view_token')
        // A mark is not left behind per page view.
        ->and(Cache::store('array')->has(VisitVerificationMark::key($token)))->toBeFalse();
});

test('a mark outlives the wait by a minute, also when the wait is left blank', function (): void {
    $this->freezeTime();
    Config::set('ranetrace.website_analytics.beacon.wait_seconds', '');
    VisitVerificationMark::put('view-token');

    $this->travel(15 + 60 - 1)->seconds();

    expect(VisitVerificationMark::isMarked('view-token'))->toBeTrue();

    $this->travel(1)->seconds();

    expect(VisitVerificationMark::isMarked('view-token'))->toBeFalse();
});

test('a marked view whose first attempt could not be buffered is still verified on the retry', function (): void {
    Config::set('ranetrace.batch.lock_wait', 0);
    $token = (string) Str::uuid();
    VisitVerificationMark::put($token);
    $visitData = ['path' => '/pricing', 'verified_human' => false, 'view_token' => $token];

    $lock = Cache::store('array')->lock('ranetrace:buffer:page_visits:lock', 10);
    $lock->acquire();
    $firstAttempt = (new HandlePageVisitJob($visitData))->withFakeQueueInteractions();
    $firstAttempt->handle(new RanetraceBatchBuffer);
    $firstAttempt->assertReleased();
    $lock->release();

    expect(bufferedPageVisit($visitData)['verified_human'])->toBeTrue()
        ->and(Cache::store('array')->has(VisitVerificationMark::key($token)))->toBeFalse();
});

test('a store that fails while the mark is forgotten does not fail the job, whose retry would buffer the visit twice', function (): void {
    $token = (string) Str::uuid();
    Cache::extend('ranetrace-forget-throws', fn () => Cache::repository(new class extends ArrayStore
    {
        public function forget($key): bool
        {
            return str_starts_with($key, 'ranetrace:visit_verified:')
                ? throw new RuntimeException('cache backend unavailable')
                : parent::forget($key);
        }
    }));
    Config::set('cache.stores.forget-throws', ['driver' => 'ranetrace-forget-throws']);
    Config::set('ranetrace.batch.cache_driver', 'forget-throws');
    VisitVerificationMark::put($token);

    expectNoThrow(fn () => (new HandlePageVisitJob(['path' => '/pricing', 'view_token' => $token]))->handle(new RanetraceBatchBuffer));

    expect((new RanetraceBatchBuffer)->count('page_visits'))->toBe(1);
});

test('an unmarked view is buffered as unverified', function (): void {
    $payload = bufferedPageVisit([
        'path' => '/pricing',
        'verified_human' => false,
        'view_token' => (string) Str::uuid(),
    ]);

    expect($payload['verified_human'])->toBeFalse()
        ->and($payload)->not->toHaveKey('view_token');
});

test('a visit carrying no token is buffered untouched', function (): void {
    // The beacon is off: the visit says nothing about verification rather than
    // claiming a false, so the flag must not appear out of nowhere.
    $payload = bufferedPageVisit(['path' => '/pricing']);

    expect($payload)->not->toHaveKey('verified_human')
        ->and($payload)->not->toHaveKey('view_token')
        ->and($payload['path'])->toBe('/pricing');
});

test('a url in the visit data is not buffered, and the path is', function (): void {
    // A job queued by an earlier version of the package still carries one.
    $payload = bufferedPageVisit([
        'url' => 'https://example.com/pricing?token=live-query-secret',
        'path' => '/pricing',
    ]);

    expect($payload)->toBe(['path' => '/pricing']);
});

test('one view mark verifies only its own visit', function (): void {
    $marked = (string) Str::uuid();
    VisitVerificationMark::put($marked);

    $other = bufferedPageVisit([
        'path' => '/other',
        'verified_human' => false,
        'view_token' => (string) Str::uuid(),
    ]);

    $own = bufferedPageVisit([
        'path' => '/own',
        'verified_human' => false,
        'view_token' => $marked,
    ]);

    expect($other['verified_human'])->toBeFalse()
        ->and($own['verified_human'])->toBeTrue();
});

/*
 * The job's backstop for a connection that did not honour the delay. A failover
 * connection passes the middleware's check, but when its first target is down
 * the job falls through to a later one, and Laravel's stock failover ends in
 * `deferred`, which runs it at once. Such a run finds no mark because no
 * beacon has had time to answer, which says nothing about the visitor.
 */

test('an unmarked view whose job runs before the hold ended is buffered with no flag at all', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 1, 1, 10, 0, 0));

    $payload = bufferedPageVisit([
        'path' => '/pricing',
        'verified_human' => false,
        'view_token' => (string) Str::uuid(),
        'held_until' => now()->addSeconds(15)->getTimestamp(),
    ]);

    // Unknown, not false: the app then judges the visit by its score instead
    // of dropping it.
    expect($payload)->not->toHaveKey('verified_human')
        ->and($payload)->not->toHaveKey('view_token')
        ->and($payload)->not->toHaveKey('held_until')
        ->and($payload['path'])->toBe('/pricing');

    $this->travelBack();
});

test('an unmarked view whose job runs once the hold ended is buffered as unverified', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 1, 1, 10, 0, 0));

    $payload = bufferedPageVisit([
        'path' => '/pricing',
        'verified_human' => false,
        'view_token' => (string) Str::uuid(),
        // The same second counts as ended: the queue's own availability is
        // whole seconds, so a job it released on time can run in exactly it.
        'held_until' => now()->getTimestamp(),
    ]);

    expect($payload['verified_human'])->toBeFalse()
        ->and($payload)->not->toHaveKey('held_until');

    $this->travelBack();
});

test('a marked view is verified even when its job runs before the hold ended', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 1, 1, 10, 0, 0));

    $token = (string) Str::uuid();
    VisitVerificationMark::put($token);

    $payload = bufferedPageVisit([
        'path' => '/pricing',
        'verified_human' => false,
        'view_token' => $token,
        'held_until' => now()->addSeconds(15)->getTimestamp(),
    ]);

    expect($payload['verified_human'])->toBeTrue()
        ->and($payload)->not->toHaveKey('held_until');

    $this->travelBack();
});

test('the job reads the mark from the ranetrace store, not the host default', function (): void {
    Config::set('cache.stores.ranetrace_job_test', ['driver' => 'array']);
    Config::set('ranetrace.batch.cache_driver', 'ranetrace_job_test');

    $token = (string) Str::uuid();

    // Written where the endpoint writes it, which is the store the job must read.
    VisitVerificationMark::put($token);

    expect(bufferedPageVisit([
        'path' => '/pricing',
        'verified_human' => false,
        'view_token' => $token,
    ])['verified_human'])->toBeTrue();
});
