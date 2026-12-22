<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Ranetrace\Laravel\Jobs\HandleJavaScriptErrorJob;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Services\RanetraceApiClient;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\ItemSize;

/*
 * An item can take far more memory than its text says: PHP gives every small
 * array 376 bytes, and JSON writes one in two. Anyone can post such an item to
 * the JavaScript error route, and every capture of a type, every drain and the
 * status reads the whole buffer of it.
 */

beforeEach(function (): void {
    // A store that serializes, as every one but `array` does.
    Config::set('cache.stores.memory_test', ['driver' => 'file', 'path' => storage_path('framework/cache/memory-test')]);
    Config::set('ranetrace.batch.cache_driver', 'memory_test');
    File::deleteDirectory(storage_path('framework/cache/memory-test'));
});

afterEach(function (): void {
    File::deleteDirectory(storage_path('framework/cache/memory-test'));
});

/**
 * An array in an array in an array, $levels deep.
 */
function nestedArray(int $levels): array
{
    $nested = [1];

    for ($level = 1; $level < $levels; $level++) {
        $nested = [$nested];
    }

    return $nested;
}

/**
 * The most bytes PHP had to take from the system, over what it had, while
 * $run ran.
 */
function peakMemoryOf(Closure $run): int
{
    gc_collect_cycles();
    gc_mem_caches();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $run();

    return memory_get_peak_usage() - $before;
}

dataset('items that take far more memory than text', [
    'small lists' => [fn (): array => ['context' => array_fill(0, 9_900, [1])]],
    'small objects' => [fn (): array => ['context' => array_fill(0, 6_000, ['a' => 1])]],
    'nested lists' => [fn (): array => ['context' => array_fill(0, 60, nestedArray(400))]],
    'empty lists and short strings' => [fn (): array => ['context' => array_fill(0, 5_000, [[], 'ab'])]],
    'as much text as memory' => [fn (): array => ['context' => array_fill(0, 1_000, [1]), 'message' => str_repeat('x', 45_000)]],
]);

test('a full buffer is read, added to and sent within the memory of a 128 MB process, whatever was posted', function (Closure $post): void {
    $buffer = app(RanetraceBatchBuffer::class);
    $item = (new HandleJavaScriptErrorJob($post()))->bufferedItem();

    foreach (range(1, 15) as $round) {
        $buffer->addItems('javascript_errors', array_fill(0, 10, $item));
    }

    $path = collect(File::allFiles(storage_path('framework/cache/memory-test')))->sortByDesc->getSize()->first()->getPathname();
    $full = storage_path('framework/cache/memory-test-full');
    File::copy($path, $full);
    // Filled up again by the time the batch that failed comes back.
    Http::fake(function () use ($full, $path) {
        File::copy($full, $path);

        return Http::response('', 500);
    });

    $peaks = [
        'read' => peakMemoryOf(fn () => $buffer->summary('javascript_errors')),
        'add' => peakMemoryOf(fn () => $buffer->addItem('javascript_errors', ['message' => 'an ordinary one'])),
        'send' => peakMemoryOf(fn () => (new SendBatchToRanetraceJob('javascript_errors'))->handle(app(RanetraceApiClient::class), $buffer, app(RanetracePauseManager::class))),
    ];
    File::delete($full);

    Http::assertSentCount(1);
    // The framework and the application take the rest.
    expect(max($peaks))->toBeLessThan(95_000_000);
})->with('items that take far more memory than text');

test('an item of the largest size is buffered and sent, however much memory it takes', function (): void {
    fakeAcceptingApi();
    $buffer = app(RanetraceBatchBuffer::class);
    // About 70 KB of JSON.
    $largest = (new HandleJavaScriptErrorJob([
        'context' => array_fill(0, 63, nestedArray(400)),
        'breadcrumbs' => array_fill(0, 25, nestedArray(400)),
    ]))->bufferedItem();
    $buffer->addItems('javascript_errors', [$largest, $largest, ['message' => 'an ordinary one']]);

    foreach (range(1, 3) as $run) {
        (new SendBatchToRanetraceJob('javascript_errors'))->handle(app(RanetraceApiClient::class), $buffer, app(RanetracePauseManager::class));
    }

    $sent = Http::recorded()->flatMap(fn (array $pair): array => $pair[0]->data()['javascript_errors'])->all();
    expect($largest)->toHaveCount(2)
        ->and($sent)->toBe([$largest, $largest, ['message' => 'an ordinary one']])
        ->and($buffer->count('javascript_errors'))->toBe(0);
});

test('an ordinary item counts for its text, so as many fit as before', function (array $item): void {
    $buffer = app(RanetraceBatchBuffer::class);
    $buffer->addItem('logs', $item);

    $stored = mb_strlen(serialize(Cache::store('memory_test')->get('ranetrace:buffer:logs')[0]), '8bit');
    expect($buffer->summary('logs')['bytes'])->toBeGreaterThan($stored - 10)->toBeLessThan($stored + 50);
})->with([
    'a log line' => [['level' => 'error', 'message' => 'Payment for order 1482 failed', 'context' => ['order_id' => 1482, 'user_id' => 42], 'timestamp' => '2026-12-22T10:00:00+00:00', 'channel' => 'stack']],
    'a log line with an order' => [['level' => 'error', 'message' => 'Payment failed', 'context' => ['order' => [
        'id' => 1482, 'total' => 129.95, 'lines' => array_fill(0, 6, ['sku' => 'SKU-1', 'quantity' => 2, 'price' => 9.95]),
    ]], 'timestamp' => '2026-12-22T10:00:00+00:00', 'channel' => 'stack']],
    'an error with frames' => [['message' => 'Boom', 'type' => 'RuntimeException', 'trace' => str_repeat('#1 /app/file.php(12): call()'."\n", 60), 'frames' => array_fill(0, 40, [
        'file' => '/app/Http/Controllers/OrderController.php', 'line' => 12, 'function' => 'store', 'class' => 'App\\Http\\Controllers\\OrderController', 'source' => str_repeat("        return \$order;\n", 11),
    ])]],
]);

test('a buffer that an older version stored is measured again', function (array $olderSize): void {
    Cache::store('memory_test')->forever('ranetrace:buffer:javascript_errors', array_map(fn (int $number): array => [
        'id' => (string) Str::uuid(),
        'data' => ['message' => "error {$number}", 'context' => array_fill(0, 9_900, [1])],
        'timestamp' => now()->timestamp,
        ...$olderSize,
    ], range(1, 14)));
    $buffer = app(RanetraceBatchBuffer::class);

    expect($buffer->summary('javascript_errors')['bytes'])->toBeGreaterThan(RanetraceBatchBuffer::MAX_BUFFER_BYTES);

    $buffer->addItem('javascript_errors', ['message' => 'error 15']);

    $left = array_column(array_column(Cache::store('memory_test')->get('ranetrace:buffer:javascript_errors'), 'data'), 'message');
    expect($buffer->summary('javascript_errors')['bytes'])->toBeLessThanOrEqual(RanetraceBatchBuffer::MAX_BUFFER_BYTES)
        ->and(count($left))->toBeGreaterThan(3)->toBeLessThan(14)
        ->and(end($left))->toBe('error 15');
})->with([
    'without a size' => [[]],
    'with the size of its text' => [['bytes' => 208_000]],
]);

test('the memory of a value is what PHP takes for it once it is read back', function (array $value): void {
    $stored = serialize($value);
    $before = memory_get_usage();
    $readBack = unserialize($stored);
    $taken = memory_get_usage() - $before;
    unset($readBack);

    expect(ItemSize::memory($value))->toBeGreaterThan((int) ($taken * 0.9))->toBeLessThan((int) ($taken * 1.1));
})->with([
    'small lists' => [array_fill(0, 9_900, [1])],
    'nested lists' => [array_fill(0, 60, nestedArray(400))],
    'lists of 9' => [array_fill(0, 2_000, range(1, 9))],
    'lists that take a little more than a page' => [array_fill(0, 300, range(1, 65))],
    'empty lists' => [array_fill(0, 9_900, [])],
    'numbers' => [range(1, 9_900)],
    'numbers with a fraction' => [array_fill(0, 9_900, 1.5)],
    'letters' => [array_fill(0, 9_900, 'a')],
    'short strings' => [array_fill(0, 9_900, 'four')],
    'long strings' => [array_fill(0, 50, str_repeat('x', 1_000))],
    'strings that take a little more than a page' => [array_fill(0, 50, str_repeat('x', 4_100))],
    'one long string' => [[str_repeat('x', 70_000)]],
    'objects with short keys' => [array_fill(0, 5_000, ['a' => 1])],
    'objects with long keys' => [array_fill(0, 2_000, ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'is_active' => true])],
]);
