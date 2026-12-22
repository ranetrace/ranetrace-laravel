<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;

/*
 * The buffer is one cache value, so it has to fit what the store takes for one
 * value and what a worker can hold in memory, however few items that is.
 */

beforeEach(function (): void {
    Config::set('ranetrace.batch.max_buffer_size', 100_000);
});

/**
 * One item of about $kilobytes kB, numbered so a test can say which are left.
 *
 * @return array{n: int, message: string}
 */
function itemOfSize(int $number, int $kilobytes = 70): array
{
    return ['n' => $number, 'message' => str_repeat('x', $kilobytes * 1024)];
}

/**
 * @return array<int, int>
 */
function bufferedNumbers(): array
{
    return array_map(
        fn (array $envelope): int => $envelope['data']['n'],
        Cache::store('array')->get('ranetrace:buffer:errors', []),
    );
}

function storedBufferBytes(): int
{
    return mb_strlen(serialize(Cache::store('array')->get('ranetrace:buffer:errors', [])));
}

test('a buffer that is full in bytes drops its oldest items and stays within the limit', function (): void {
    $buffer = new RanetraceBatchBuffer;

    foreach (range(1, 130) as $number) {
        $buffer->addItem('errors', itemOfSize($number));
        expect(storedBufferBytes())->toBeLessThanOrEqual(RanetraceBatchBuffer::MAX_BUFFER_BYTES);
    }

    $left = bufferedNumbers();

    // Full, and not emptier than it has to be.
    expect(storedBufferBytes())->toBeGreaterThan(RanetraceBatchBuffer::MAX_BUFFER_BYTES - 2 * 70 * 1024)
        ->and($left)->toBe(range(130 - count($left) + 1, 130));
});

test('a buffer of many small items is measured with what each item adds to the stored value', function (): void {
    $buffer = new RanetraceBatchBuffer;

    foreach (range(0, 5) as $batch) {
        $buffer->addItems('errors', array_map(fn (int $n): array => ['n' => $n], range(1, 10_000)));
        expect(storedBufferBytes())->toBeLessThanOrEqual(RanetraceBatchBuffer::MAX_BUFFER_BYTES);
    }

    expect(storedBufferBytes())->toBeGreaterThan((int) (RanetraceBatchBuffer::MAX_BUFFER_BYTES * 0.9));
});

test('the internal log says once per cycle that the size was the reason', function (): void {
    $buffer = new RanetraceBatchBuffer;

    foreach (range(1, 130) as $number) {
        $buffer->addItem('errors', itemOfSize($number));
    }

    $log = internalLogText();
    expect(mb_substr_count($log, 'Ranetrace buffer is at its size limit, oldest items dropped'))->toBe(1)
        ->and($log)->toContain('"max_bytes":'.RanetraceBatchBuffer::MAX_BUFFER_BYTES)
        ->and($log)->not->toContain('Ranetrace buffer overflow');

    $buffer->getItems('errors', 1000);
    foreach (range(1, 130) as $number) {
        $buffer->addItem('errors', itemOfSize($number));
    }

    expect(mb_substr_count(internalLogText(), 'Ranetrace buffer is at its size limit, oldest items dropped'))->toBe(2);
});

/**
 * Put a buffer in the store as the version before the size limit wrote it.
 */
function storeBufferWithoutSizes(int $items): void
{
    Cache::store('array')->forever('ranetrace:buffer:errors', array_map(fn (int $number): array => [
        'id' => "id-{$number}",
        'data' => itemOfSize($number),
        'timestamp' => now()->timestamp,
    ], range(1, $items)));
}

test('a buffer that is over the limit at the upgrade shrinks on its next write', function (Closure $write): void {
    storeBufferWithoutSizes(items: 400);

    $write(new RanetraceBatchBuffer);

    $left = bufferedNumbers();
    expect(storedBufferBytes())->toBeLessThanOrEqual(RanetraceBatchBuffer::MAX_BUFFER_BYTES)
        ->and(count($left))->toBeGreaterThan(75)
        ->and(end($left))->toBe(400)
        ->and(Cache::store('array')->get('ranetrace:buffer:errors:overflow'))->toBeTrue();
})->with([
    'an add' => fn (RanetraceBatchBuffer $buffer) => $buffer->addItem('errors', itemOfSize(400)),
    'a take' => fn (RanetraceBatchBuffer $buffer) => $buffer->getItems('errors', 5),
    'a return' => fn (RanetraceBatchBuffer $buffer) => $buffer->returnItems('errors', [['id' => 'id', 'data' => itemOfSize(0), 'timestamp' => 1]]),
]);

test('a buffer from before the size limit that is under it loses nothing', function (): void {
    storeBufferWithoutSizes(items: 50);
    $buffer = new RanetraceBatchBuffer;

    $buffer->addItem('errors', itemOfSize(51));

    expect(array_column(array_column($buffer->getItems('errors', 100), 'data'), 'n'))->toBe(range(1, 51));
});

test('items returned to a buffer that is full in bytes are the first to go', function (): void {
    $buffer = new RanetraceBatchBuffer;
    $buffer->addItems('errors', array_map(itemOfSize(...), range(1, 60)));
    $taken = $buffer->getItems('errors', 60);
    $buffer->addItems('errors', array_map(itemOfSize(...), range(61, 160)));

    $buffer->returnItems('errors', $taken);

    $left = bufferedNumbers();
    expect(storedBufferBytes())->toBeLessThanOrEqual(RanetraceBatchBuffer::MAX_BUFFER_BYTES)
        ->and($left)->toBe(range(160 - count($left) + 1, 160))
        ->and(count($left))->toBeGreaterThan(75);
});
