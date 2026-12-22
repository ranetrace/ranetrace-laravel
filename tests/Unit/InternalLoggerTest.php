<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ranetrace\Laravel\Facades\Ranetrace;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Tests\DatabaseTables;

/**
 * What PHP's error log gets from $log while the internal channel fails with
 * $channelError.
 */
function errorLogWhileTheChannelFails(string $channelError, Closure $log): string
{
    $errorLog = (string) tempnam(sys_get_temp_dir(), 'ranetrace-error-log-');
    $previous = ini_set('error_log', $errorLog);

    Log::shouldReceive('channel')->with('ranetrace_internal')->andThrow(new RuntimeException($channelError));

    try {
        $log();

        return (string) file_get_contents($errorLog);
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
        @unlink($errorLog);
    }
}

/*
 * When the internal channel itself fails, the line goes to PHP's error log
 * instead. Its context is diagnostics about a capture failure, which is often
 * exactly a value JSON cannot encode, so one such value must not cost the rest.
 */
test('the stderr fallback keeps the context when one value in it cannot be encoded', function (): void {
    $written = errorLogWhileTheChannelFails('channel down', function (): void {
        InternalLogger::error('Something failed', ['type' => 'logs', 'ratio' => INF, 'name' => "Jos\xE9"]);
    });

    expect($written)->toContain('[Ranetrace Internal ERROR] Something failed')
        ->toContain('"type":"logs"')
        ->toContain('Channel Error: channel down');
});

/*
 * The message of a failed query holds every value it was to write, which for
 * a `database` cache store is the whole buffer.
 */
test('a long string in the context is cut, at any depth, and nothing else is', function (): void {
    $long = str_repeat('x', 100_000);

    InternalLogger::error('A query failed', [
        'exception' => $long,
        'nested' => ['deeper' => [$long, 'kept']],
        'exact' => str_repeat('y', 1000),
        'count' => 7,
        'missing' => null,
    ]);

    $cut = str_repeat('x', 1000).'...';
    expect(internalLogText())->toContain((string) json_encode([
        'exception' => $cut,
        'nested' => ['deeper' => [$cut, 'kept']],
        'exact' => str_repeat('y', 1000),
        'count' => 7,
        'missing' => null,
    ]));
});

test('the stderr fallback cuts a long string in the context and a long channel error', function (): void {
    $written = errorLogWhileTheChannelFails(str_repeat('c', 100_000), function (): void {
        InternalLogger::error('A query failed', ['nested' => ['exception' => str_repeat('x', 100_000)]]);
    });

    expect($written)->toContain('"exception":"'.str_repeat('x', 1000).'..."')
        ->toContain('Channel Error: '.str_repeat('c', 1000)."...\n")
        ->and(mb_strlen($written))->toBeLessThan(3000);
});

test('an error the database cache store refuses to save costs the internal log one short line', function (): void {
    DatabaseTables::useConnection();
    DatabaseTables::useCacheStore();
    Config::set('ranetrace.errors.queue', false);
    (new RanetraceBatchBuffer)->addItem('errors', ['message' => str_repeat('x', 500_000)]);
    DB::statement("create trigger refuse before insert on cache begin select raise(abort, 'the value is too long'); end");

    Ranetrace::report(new RuntimeException('the application broke'));

    expect(internalLogText())->toContain('Failed to capture exception')
        ->and(mb_strlen(internalLogText()))->toBeLessThan(3000);
});
