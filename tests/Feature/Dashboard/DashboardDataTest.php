<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Ranetrace\Laravel\Dashboard\DashboardData;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;

test('collectStatus returns the canonical status structure', function (): void {
    $status = app(DashboardData::class)->collectStatus();

    expect($status)
        ->toHaveKeys(['healthy', 'timestamp', 'pauses', 'buffers', 'drain', 'failed_jobs_last_24h', 'config'])
        ->and($status['healthy'])->toBeTrue()
        ->and($status['pauses'])->toHaveKeys(['global', 'features'])
        ->and($status['buffers'])->toHaveKeys(['total', 'max_per_feature', 'features', 'bytes', 'overflowing'])
        ->and($status['buffers']['features'])->toHaveKeys(RanetraceBatchBuffer::TYPES)
        ->and($status['drain'])->toHaveKeys(['last_batch', 'stalled', 'paused_stalled'])
        ->and($status['config'])->toHaveKeys(['enabled', 'api_key_configured', 'cache_driver', 'queue_name', 'queue_landing', 'queue_connection'])
        ->and($status['config']['api_key_configured'])->toBeTrue();
});

test('the ingest key is reported as present without exposing its value', function (): void {
    Config::set('ranetrace.key', 'ingest-key');

    $config = app(DashboardData::class)->collectStatus()['config'];

    expect($config['api_key_configured'])->toBeTrue()
        ->and($config)->not->toContain('ingest-key');
});

test('no MCP surface is reported now the local server is gone', function (): void {
    // The MCP server is hosted by Ranetrace and its OAuth connection lives with
    // the MCP client, so this application registers nothing for it to introspect.
    $labels = collect(app(DashboardData::class)->registeredSurfaces())->pluck('label');

    expect($labels)->not->toContain('MCP server');
});

test('a numeric-string last-batch timestamp (Redis-style) counts as a recent drain', function (): void {
    // Redis and Memcached return bare numbers as numeric strings, not ints. A
    // buffer holding an overdue item must NOT be reported as stalled when such a
    // timestamp shows a recent successful drain, the production false-positive.
    $buffer = app(RanetraceBatchBuffer::class);
    $buffer->addItem('events', ['event_name' => 'e1']);

    // Age the item past the drain window, then record a *string* drain timestamp
    // for "now", exactly the shape a Redis store hands back.
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    $now = now()->timestamp;
    Cache::store('array')->put(SendBatchToRanetraceJob::LAST_BATCH_PREFIX.'events', (string) $now, 3600);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['last_batch']['events'])->toBe($now)
        ->and($status['drain']['stalled'])->not->toContain('events');
});

test('a heartbeat stamp is read from a numeric string and ignored when it is no number', function (mixed $stored, ?int $expected): void {
    Cache::store('array')->put(SendHeartbeatToRanetraceJob::LAST_SENT_KEY, $stored);

    expect(app(DashboardData::class)->collectStatus()['heartbeat']['last_sent'])->toBe($expected);
})->with([
    'a numeric string, as Redis returns it' => ['1763380000', 1763380000],
    'a word' => ['yesterday', null],
    'an array' => [['at' => 1763380000], null],
]);

test('a buffer left alone for hours is still reported as stalled, with its items dated when they were captured', function (): void {
    // The worker stopped right after its last drain: nothing drains the buffer
    // and nothing writes to it, which is when a buffer that expires would vanish
    // and take the stalled signal with it.
    $this->freezeTime();
    $capturedAt = now()->timestamp;
    $buffer = app(RanetraceBatchBuffer::class);
    $buffer->addItems('events', [['event_name' => 'e1'], ['event_name' => 'e2']]);
    Cache::store('array')->put(SendBatchToRanetraceJob::LAST_BATCH_PREFIX.'events', $capturedAt, 3600);

    $this->travel(2)->hours();

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['stalled'])->toBe(['events'])
        ->and($status['buffers']['features']['events'])->toBe(2)
        ->and(now()->timestamp - $buffer->summary('events')['oldest'])->toBe(2 * 3600);
});

test('the Ranetrace log channel surface reports wired even when logging is disabled', function (): void {
    // The channel is registered unconditionally (so a committed stack that
    // references `ranetrace` stays valid everywhere); the handler short-circuits
    // when disabled. The installation-truth surface must therefore report it as
    // wired regardless of the logging.enabled flag. `note` stays null because
    // `surface()` only surfaces a note when a check is NOT ok.
    $this->configOverrides = ['ranetrace.logging.enabled' => false];
    $this->reloadApplication();

    $surface = collect(app(DashboardData::class)->registeredSurfaces())
        ->firstWhere('label', 'Ranetrace log channel');

    expect($surface)->not->toBeNull()
        ->and($surface['ok'])->toBeTrue()
        ->and($surface['note'])->toBeNull();
});

test('ranetrace:status --json is collectStatus() with the schedule and the reporting diagnosis added', function (): void {
    // Populate state across panels (a pause, a buffered item) so parity is
    // checked against a populated structure, not just an empty baseline.
    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, '429');
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    // Freeze time so the command's `timestamp` and `time_remaining_seconds`
    // (both derived from now()) are identical to the direct service call below.
    $this->freezeTime();

    $commandJson = statusJson();

    $serviceData = app(DashboardData::class)->collectStatus();

    // The command adds the schedule, which only a console process can read,
    // and the diagnosis, which asks the API.
    expect($commandJson)->toHaveKeys(['schedule', 'reporting']);
    unset($commandJson['schedule'], $commandJson['reporting']);

    expect($commandJson)->toEqual($serviceData);
});

test('the capacity of a buffer is reported as a number, whatever the environment holds', function (string $configured, int $expected): void {
    Config::set('ranetrace.batch.max_buffer_size', $configured);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['buffers']['max_per_feature'])->toBe($expected)
        ->and($status['healthy'])->toBeTrue();
})->with([
    'a numeric string' => ['10000', 10000],
    'blank' => ['', 5000],
]);

test('the status reads each buffer once, since a read loads every item in it', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);
    $reads = [];
    Event::listen(function (CacheHit|CacheMissed $event) use (&$reads): void {
        if (str_starts_with($event->key, 'ranetrace:buffer:') && ! str_ends_with($event->key, ':overflow')) {
            $reads[] = Str::afterLast($event->key, ':');
        }
    });

    app(DashboardData::class)->collectStatus();

    expect($reads)->toBe(RanetraceBatchBuffer::TYPES);
});

test('the status carries the size of each buffer in bytes, also of items an older version stored without one', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['blob' => str_repeat('a', 5000)]);
    Cache::store('array')->forever('ranetrace:buffer:logs', [['id' => 'id', 'data' => ['message' => str_repeat('b', 7000)], 'timestamp' => now()->timestamp]]);

    $bytes = app(DashboardData::class)->collectStatus()['buffers']['bytes'];

    expect(array_keys($bytes))->toBe(RanetraceBatchBuffer::TYPES)
        ->and($bytes['events'])->toBeGreaterThan(5000)->toBeLessThan(5500)
        ->and($bytes['logs'])->toBeGreaterThan(7000)->toBeLessThan(7500)
        ->and($bytes['errors'])->toBe(0);
});

test('a buffer at 80 percent of either limit makes the installation unhealthy', function (Closure $fill): void {
    $fill();

    $status = app(DashboardData::class)->collectStatus();

    expect($status['healthy'])->toBeFalse()
        ->and(DashboardData::buffersNearCapacity($status))->toBe(['events'])
        ->and($status['buffers']['overflowing'])->toBe([]);
})->with([
    'items' => [fillTheEventsBufferNearCapacity(...)],
    'bytes' => [fillTheEventsBufferNearItsByteLimit(...)],
]);

test('a buffer just under 80 percent of its size in bytes is healthy', function (): void {
    $under = (int) (RanetraceBatchBuffer::MAX_BUFFER_BYTES * DashboardData::NEAR_CAPACITY_RATIO) - 1000;
    app(RanetraceBatchBuffer::class)->addItem('events', ['blob' => str_repeat('a', $under)]);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['healthy'])->toBeTrue()
        ->and(DashboardData::buffersNearCapacity($status))->toBe([]);
});

test('a buffer that dropped items makes the installation unhealthy until a drain makes room', function (): void {
    overflowTheEventsBuffer();

    $status = app(DashboardData::class)->collectStatus();

    expect($status['buffers']['overflowing'])->toBe(['events'])
        ->and($status['healthy'])->toBeFalse();

    app(RanetraceBatchBuffer::class)->getItems('events', 5);
    $status = app(DashboardData::class)->collectStatus();

    expect($status['buffers']['overflowing'])->toBe([])
        ->and($status['healthy'])->toBeTrue();
});

test('an overflow makes the installation unhealthy however few items are left', function (): void {
    // One item over the size limit empties the buffer, so its flag is all that says so.
    app(RanetraceBatchBuffer::class)->addItem('events', ['blob' => str_repeat('a', RanetraceBatchBuffer::MAX_BUFFER_BYTES)]);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['buffers']['features']['events'])->toBe(0)
        ->and($status['buffers']['overflowing'])->toBe(['events'])
        ->and($status['healthy'])->toBeFalse();
});

test('a cache store that cannot be read reports no overflow and does not throw', function (): void {
    useBatchCacheStoreThatThrows();

    $buffers = app(DashboardData::class)->collectStatus()['buffers'];

    expect($buffers['overflowing'])->toBe([])
        ->and($buffers['bytes'])->toBe(array_fill_keys(RanetraceBatchBuffer::TYPES, 0));
});

test('an enabled installation with no ingest key is unhealthy', function (): void {
    Config::set('ranetrace.key', null);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['healthy'])->toBeFalse()
        ->and($status['config']['enabled'])->toBeTrue()
        ->and($status['config']['api_key_configured'])->toBeFalse();
});

test('a disabled installation is healthy with or without an ingest key', function (?string $key): void {
    Config::set('ranetrace.enabled', false);
    Config::set('ranetrace.key', $key);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['healthy'])->toBeTrue()
        ->and($status['config']['enabled'])->toBeFalse();
})->with([
    'without a key' => [null],
    'with a key' => ['ingest-key'],
]);

test('a missing ingest key does not hide the other reasons a disabled installation is unhealthy', function (): void {
    Config::set('ranetrace.enabled', false);
    Config::set('ranetrace.key', null);
    app(RanetracePauseManager::class)->setGlobalPause(900, '401');

    expect(app(DashboardData::class)->collectStatus()['healthy'])->toBeFalse();
});

test('a stalled drain makes the installation unhealthy, from the second the drain window has passed', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    $this->travel(DashboardData::DRAIN_STALE_SECONDS)->seconds();

    expect(app(DashboardData::class)->collectStatus()['healthy'])->toBeTrue();

    $this->travel(1)->seconds();
    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['stalled'])->toBe(['events'])
        ->and($status['healthy'])->toBeFalse();
});

test('a stalled drain makes a disabled installation unhealthy too, since the worker still sends what was captured', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);
    Config::set('ranetrace.enabled', false);

    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();

    expect(app(DashboardData::class)->collectStatus()['healthy'])->toBeFalse();
});

test('a feature the API paused holding items past the drain window but inside two pauses is not stalled and stays healthy', function (): void {
    app(RanetracePauseManager::class)->setFeaturePause('events', 900, '429');
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['stalled'])->toBe([])
        ->and($status['drain']['paused_stalled'])->toBe([])
        ->and($status['healthy'])->toBeTrue();
});

dataset('pause reasons the API asks for', ['403', '413', '422', '429']);

dataset('pause reasons that follow the retries', [
    'network' => ['network'],
    'a server error' => ['500'],
    'an exception' => ['exception'],
    'an unknown reason' => ['418'],
]);

test('a pause the API asked for excuses its buffer until the oldest item is older than two pauses', function (string $reason): void {
    pauseFeaturesWithItemsWaiting(['events'], $reason, DashboardData::PAUSED_DRAIN_GRACE_SECONDS);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['pauses']['features']['events']['paused'])->toBeTrue()
        ->and($status['drain']['paused_stalled'])->toBe([])
        ->and($status['healthy'])->toBeTrue();
})->with('pause reasons the API asks for');

test('a pause the API asked for no longer excuses a buffer whose oldest item is older than two pauses with no batch in that time', function (string $reason): void {
    pauseFeaturesWithItemsWaiting(['events'], $reason, DashboardData::PAUSED_DRAIN_GRACE_SECONDS + 1);
    recordEventsBatchSecondsAgo(DashboardData::PAUSED_DRAIN_GRACE_SECONDS + 1);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['paused_stalled'])->toBe(['events'])
        ->and($status['drain']['stalled'])->toBe([])
        ->and($status['healthy'])->toBeFalse();
})->with('pause reasons the API asks for');

test('a pause the API asked for still excuses old items while a batch was sent inside two pauses', function (string $reason): void {
    pauseFeaturesWithItemsWaiting(['events'], $reason, DashboardData::PAUSED_DRAIN_GRACE_SECONDS + 1);
    recordEventsBatchSecondsAgo(DashboardData::PAUSED_DRAIN_GRACE_SECONDS);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['paused_stalled'])->toBe([])
        ->and($status['healthy'])->toBeTrue();
})->with('pause reasons the API asks for');

test('a pause that follows the retries excuses nothing past the drain window', function (string $reason): void {
    pauseFeaturesWithItemsWaiting(['events'], $reason, DashboardData::DRAIN_STALE_SECONDS + 1);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['pauses']['features']['events']['paused'])->toBeTrue()
        ->and($status['drain']['paused_stalled'])->toBe(['events'])
        ->and($status['drain']['stalled'])->toBe([])
        ->and($status['healthy'])->toBeFalse();
})->with('pause reasons that follow the retries');

test('a pause that follows the retries leaves the installation healthy inside the drain window', function (string $reason): void {
    pauseFeaturesWithItemsWaiting(['events'], $reason, DashboardData::DRAIN_STALE_SECONDS);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['paused_stalled'])->toBe([])
        ->and($status['healthy'])->toBeTrue();
})->with('pause reasons that follow the retries');

test('a pause that follows the retries leaves old items healthy while a batch was sent inside the drain window', function (string $reason): void {
    pauseFeaturesWithItemsWaiting(['events'], $reason, DashboardData::DRAIN_STALE_SECONDS + 1);
    recordEventsBatchSecondsAgo(DashboardData::DRAIN_STALE_SECONDS);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['paused_stalled'])->toBe([])
        ->and($status['healthy'])->toBeTrue();
})->with('pause reasons that follow the retries');

test('an empty buffer under a feature pause of any reason is healthy', function (string $reason): void {
    $this->freezeTime();
    $this->travel(2)->hours();
    app(RanetracePauseManager::class)->setFeaturePause('events', 900, $reason);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['paused_stalled'])->toBe([])
        ->and($status['drain']['stalled'])->toBe([])
        ->and($status['healthy'])->toBeTrue();
})->with(['403', '413', '422', '429', 'network', '500', 'exception', '418']);

test('under a global pause no feature is reported as stalled, paused or not, and the installation is unhealthy', function (string $reason): void {
    $this->freezeTime();
    $buffer = app(RanetraceBatchBuffer::class);
    $buffer->addItem('events', ['event_name' => 'e1']);
    $buffer->addItem('errors', ['message' => 'a']);

    $this->travel(2)->hours();
    $pauseManager = app(RanetracePauseManager::class);
    $pauseManager->setFeaturePause('events', 900, $reason);
    $pauseManager->setGlobalPause(900, '401');

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['stalled'])->toBe([])
        ->and($status['drain']['paused_stalled'])->toBe([])
        ->and($status['healthy'])->toBeFalse();
})->with(['403', 'network']);

test('a paused feature its pause no longer excuses makes a disabled installation unhealthy too', function (string $reason): void {
    Config::set('ranetrace.enabled', false);
    pauseFeaturesWithItemsWaiting(['events'], $reason, DashboardData::PAUSED_DRAIN_GRACE_SECONDS + 1);

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['paused_stalled'])->toBe(['events'])
        ->and($status['healthy'])->toBeFalse();
})->with(['403', 'network']);

test('a feature whose pause expired falls under the normal rule and counts as stalled, not paused', function (): void {
    $this->freezeTime();
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    storeExpiredFeaturePause('events');
    $status = app(DashboardData::class)->collectStatus();

    expect($status['pauses']['features']['events']['paused'])->toBeFalse()
        ->and($status['drain']['stalled'])->toBe(['events'])
        ->and($status['drain']['paused_stalled'])->toBe([])
        ->and($status['healthy'])->toBeFalse();
});

test('a paused feature and a stalled one are each reported in their own list', function (): void {
    $this->freezeTime();
    $buffer = app(RanetraceBatchBuffer::class);
    $buffer->addItem('events', ['event_name' => 'e1']);
    $buffer->addItem('errors', ['message' => 'a']);

    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    app(RanetracePauseManager::class)->setFeaturePause('events', 900, 'network');

    $status = app(DashboardData::class)->collectStatus();

    expect($status['drain']['stalled'])->toBe(['errors'])
        ->and($status['drain']['paused_stalled'])->toBe(['events']);
});

test('a pause the API asked for is judged on the reason it carries, whatever the remaining time', function (): void {
    // A 429 whose Retry-After outlasts two pauses is still the API asking: the
    // grace is measured from the oldest item, not from the pause.
    $this->freezeTime();
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);
    app(RanetracePauseManager::class)->setFeaturePause('events', 3 * 3600, '429');

    $this->travel(DashboardData::PAUSED_DRAIN_GRACE_SECONDS + 1)->seconds();
    $status = app(DashboardData::class)->collectStatus();

    expect($status['pauses']['features']['events']['paused'])->toBeTrue()
        ->and($status['drain']['paused_stalled'])->toBe(['events'])
        ->and($status['healthy'])->toBeFalse();
});

test('overdue items with a batch sent inside the drain window leave the installation healthy', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    recordEventsBatchSecondsAgo(DashboardData::DRAIN_STALE_SECONDS);

    expect(app(DashboardData::class)->collectStatus()['healthy'])->toBeTrue();
});

test('a duration is printed in its two largest units', function (int $seconds, string $expected): void {
    expect(DashboardData::formatDuration($seconds))->toBe($expected);
})->with([
    [-5, 'expired'],
    [0, 'expired'],
    [45, '45s'],
    [59, '59s'],
    [60, '1m 0s'],
    [125, '2m 5s'],
    [3_599, '59m 59s'],
    [3_600, '1h 0m'],
    [5 * 3_600 + 59, '5h 0m'],
    [86_399, '23h 59m'],
    [86_400, '1d 0h'],
    [2 * 86_400 + 3 * 3_600 + 1_800, '2d 3h'],
    [400 * 86_400, '400d 0h'],
]);
