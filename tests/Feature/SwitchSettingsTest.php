<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Ranetrace\Laravel\Jobs\HandleErrorJob;
use Ranetrace\Laravel\Jobs\HandleEventJob;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Ranetrace;
use Ranetrace\Laravel\Support\CoreConfig;

/*
 * The settings that switch something on or off. `env()` turns the words true
 * and false into booleans and leaves every other word a string, which PHP takes
 * for true: `RANETRACE_LOGGING_ENABLED=off` would switch logging on.
 */

test('a feature is on for true and 1, and off for everything else', function (mixed $configured, bool $isOn): void {
    Bus::fake();
    Config::set('ranetrace.logging.enabled', $configured);

    Log::channel('ranetrace')->error('a line');

    expect(Bus::dispatched(HandleLogJob::class))->toHaveCount($isOn ? 1 : 0);
})->with([
    'true' => [true, true],
    'the string true' => ['true', true],
    'true in another case' => ['TRUE', true],
    'the integer 1' => [1, true],
    'the string 1' => ['1', true],
    'false' => [false, false],
    'the string false' => ['False', false],
    'the integer 0' => [0, false],
    'the string 0' => ['0', false],
    'null' => [null, false],
    'blank' => ['', false],
    'whitespace' => [' ', false],
    'off' => ['off', false],
    'no' => ['no', false],
    'disabled' => ['disabled', false],
    'on' => ['on', false],
    'yes' => ['yes', false],
    'another number' => [2, false],
    'an array' => [['true'], false],
]);

test('a word that is not true or false switches off a feature that is on by default', function (): void {
    Queue::fake();
    Config::set('ranetrace.errors.enabled', 'on');

    app(Ranetrace::class)->report(new RuntimeException('the application broke'));

    Queue::assertNothingPushed();
});

test('a queue setting that is not true or false runs the capture job at once', function (string $feature, string $job, Closure $capture): void {
    Queue::fake();
    Config::set("ranetrace.{$feature}.queue", 'off');

    $capture();

    expect(Queue::pushed($job)->sole()->connection)->toBe('sync');
})->with([
    'errors' => ['errors', HandleErrorJob::class, fn () => app(Ranetrace::class)->report(new RuntimeException('the application broke'))],
    'events' => ['events', HandleEventJob::class, fn () => app(Ranetrace::class)->trackEvent('user_signed_up')],
    'logging' => ['logging', HandleLogJob::class, fn () => Log::channel('ranetrace')->error('a line')],
]);

test('a dashboard setting that is not true or false registers no dashboard', function (): void {
    $this->configOverrides = ['ranetrace.dashboard.enabled' => 'off'];
    $this->reloadApplication();

    expect(Route::has('ranetrace.dashboard'))->toBeFalse();
});

test('the browser script does not capture console errors for a word that is not true or false', function (): void {
    Config::set('ranetrace.javascript_errors.capture_console_errors', 'off');

    expect(view('ranetrace::error-tracker')->render())->toContain('"captureConsoleErrors":false');
});

test('the dashboard shows a feature the config leaves out as capture reads it', function (): void {
    $this->app['env'] = 'local';
    Config::set('ranetrace.errors', []);
    Config::set('ranetrace.events.enabled', 'off');

    $panel = preg_replace('/\s+/', ' ', strip_tags((string) $this->get('/ranetrace')->assertOk()->getContent()));

    expect($panel)->toContain('Errors On Events Off');
});

test('the shared core is handed each switch as the boolean it is read as', function (): void {
    Config::set('ranetrace.errors.capture_source', 'off');
    Config::set('ranetrace.errors.capture_user_email', 'TRUE');
    Config::set('ranetrace.internal_logging', ['enabled' => 'on']);

    $config = CoreConfig::make();

    expect($config->get('errors.capture_source'))->toBeFalse()
        ->and($config->get('errors.capture_user_email'))->toBeTrue()
        ->and($config->get('internal_logging.enabled'))->toBeFalse()
        ->and($config->get('internal_logging.stderr_fallback'))->toBeTrue();
});

// --- saying so ---

test('a work run names each switch and its word, once an hour, also when the word switched the package off', function (): void {
    Bus::fake();
    // An hour later is the same day, so the same file.
    $this->travelTo(today()->setTime(12, 0));
    Config::set('ranetrace.enabled', 'on');
    Config::set('ranetrace.website_analytics.bot_detection.require_client_hints', 'yes');

    $this->artisan('ranetrace:work');
    $this->artisan('ranetrace:work');

    $master = "RANETRACE_ENABLED is 'on', which is not true or false, so it counts as false";
    $clientHints = "RANETRACE_WEBSITE_ANALYTICS_REQUIRE_CLIENT_HINTS is 'yes', which is not true or false, so it counts as false";
    expect(mb_substr_count(internalLogText(), $master, 'UTF-8'))->toBe(1)
        ->and(mb_substr_count(internalLogText(), $clientHints, 'UTF-8'))->toBe(1);

    $this->travel(1)->hours();
    $this->artisan('ranetrace:work');

    expect(mb_substr_count(internalLogText(), $master, 'UTF-8'))->toBe(2);
});

test('a work run says nothing about switches that are true, false or blank', function (): void {
    Bus::fake();
    Config::set('ranetrace.errors.enabled', 'TRUE');
    Config::set('ranetrace.errors.queue', '0');
    Config::set('ranetrace.events.queue', '');
    Config::set('ranetrace.logging.queue', null);
    Config::set('ranetrace.website_analytics', []);

    $this->artisan('ranetrace:work');

    expect(internalLogText())->not->toContain('which is not true or false');
});

test('status names a switch with another word, also the one that silenced the internal log', function (): void {
    $sentence = "RANETRACE_INTERNAL_LOGGING_ENABLED is 'on', which is not true or false, so it counts as false";

    expect(statusOutput())->not->toContain('which is not true or false')
        ->and(statusJson()['config']['switch_warnings'])->toBe([]);

    Config::set('ranetrace.internal_logging.enabled', 'on');

    expect(statusOutput())->toContain("! {$sentence}\n")
        ->and(statusJson()['config']['switch_warnings'])->toBe([$sentence]);
});

test('status survives a word that is not text it can print', function (): void {
    Config::set('ranetrace.errors.enabled', "\xff<error>");

    expect(statusOutput())->toContain("RANETRACE_ERRORS_ENABLED is '?<error>'")
        ->and(statusJson()['config']['switch_warnings'])->toHaveCount(1);
});

test('a feature test command names the word that switched the package off', function (): void {
    Config::set('ranetrace.enabled', 'on');

    [, $output] = artisanRun('ranetrace:test-errors');

    expect($output)->toContain("⚠ Ranetrace is disabled (RANETRACE_ENABLED is 'on', which is not true or false, so it counts as false), so nothing is captured.");
});
