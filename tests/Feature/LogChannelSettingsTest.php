<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Support\InternalLogger;

/*
 * Laravel builds a log channel the first time something is logged to it. When
 * that fails it writes the line to its emergency log instead, the host's own
 * laravel.log unless configured otherwise, with a stack trace beside it.
 */

beforeEach(function (): void {
    Config::set('logging.channels.emergency.path', storage_path('logs/emergency.log'));
});

/**
 * Boot the package with one value of a config block replaced, as an
 * environment variable would.
 */
function registerWithSetting(string $block, string $key, mixed $value): void
{
    registerWithPublishedConfig([...config('ranetrace'), $block => [...config("ranetrace.{$block}"), $key => $value]]);

    Log::forgetChannel('ranetrace');
    Log::forgetChannel('ranetrace_internal');
}

test('the internal log is written, and the emergency log is not, whatever its number of days holds', function (mixed $configured, int $days): void {
    registerWithSetting('internal_logging', 'days', $configured);

    InternalLogger::warning('a diagnostic line');

    expect(internalLogText())->toContain('a diagnostic line')
        ->and(storage_path('logs/emergency.log'))->not->toBeFile()
        ->and(config('logging.channels.ranetrace_internal.days'))->toBe($days);
})->with([
    'blank' => ['', 14],
    'null' => [null, 14],
    'text' => ['many', 14],
    'a numeric string' => ['30', 30],
    // Monolog keeps every file for a maximum of zero.
    'zero' => ['0', 0],
]);

test('a blank level of the internal log is debug, and a level that is set is used', function (?string $configured, bool $isDebugWritten): void {
    registerWithSetting('internal_logging', 'level', $configured);

    InternalLogger::debug('a debug line');
    InternalLogger::warning('a warning line');

    expect(str_contains(internalLogText(), 'a debug line'))->toBe($isDebugWritten)
        ->and(internalLogText())->toContain('a warning line')
        ->and(storage_path('logs/emergency.log'))->not->toBeFile();
})->with([
    'blank' => ['', true],
    'null' => [null, true],
    'warning' => ['warning', false],
]);

/**
 * A stack of one file of the host and the `ranetrace` channel.
 */
function logStackWithRanetrace(): void
{
    Config::set('logging.channels.host', ['driver' => 'single', 'path' => storage_path('logs/host.log')]);
    Config::set('logging.channels.mixed', ['driver' => 'stack', 'channels' => ['host', 'ranetrace']]);
}

test('a stack with the ranetrace channel sends to Ranetrace from notice up when its level is left blank', function (?string $configured): void {
    Bus::fake();
    logStackWithRanetrace();
    Config::set('logging.channels', Arr::except(config('logging.channels'), 'ranetrace'));
    registerWithSetting('logging', 'level', $configured);

    Log::channel('mixed')->info('a routine line');
    Log::channel('mixed')->notice('a notable line');

    $sent = Bus::dispatched(HandleLogJob::class)->map(fn (HandleLogJob $job): string => $job->getLogData()['message'])->all();

    expect($sent)->toBe(['a notable line'])
        ->and(storage_path('logs/emergency.log'))->not->toBeFile();
})->with(['blank' => [''], 'null' => [null]]);

test('a ranetrace channel the host defined keeps its own level, and takes the package\'s when it leaves it blank', function (?string $hostLevel, array $sentLevels): void {
    Bus::fake();
    logStackWithRanetrace();
    Config::set('logging.channels.ranetrace', ['driver' => 'ranetrace', 'level' => $hostLevel]);
    registerWithSetting('logging', 'level', 'warning');

    foreach (['info', 'warning', 'error'] as $level) {
        Log::channel('mixed')->log($level, 'a line');
    }

    $sent = Bus::dispatched(HandleLogJob::class)->map(fn (HandleLogJob $job): string => $job->getLogData()['level'])->all();

    expect($sent)->toBe($sentLevels)
        ->and(storage_path('logs/emergency.log'))->not->toBeFile();
})->with([
    'its own level' => ['error', ['error']],
    'blank' => ['', ['warning', 'error']],
    'null' => [null, ['warning', 'error']],
]);
