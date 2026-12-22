<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Ranetrace\Laravel\Dashboard\DashboardData;
use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Ranetrace\Laravel\Services\RanetraceApiClient;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;

/*
 * The worker is scheduled as documented, so the schedule section stays quiet
 * in the tests of every other section. RanetraceStatusScheduleTest covers it.
 */
beforeEach(function (): void {
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->runInBackground();
});

test('status reports healthy with empty buffers', function (): void {
    $this->artisan('ranetrace:status')
        ->expectsOutputToContain('✓ Overall status: healthy')
        ->assertSuccessful();
});

test('status reports unhealthy when a buffer is near its own capacity', function (): void {
    fillTheEventsBufferNearCapacity();

    $this->artisan('ranetrace:status')
        ->expectsOutputToContain('✗ Overall status: issues detected')
        ->assertSuccessful();
});

test('a buffer near its size in bytes is named, with how full it is by that limit', function (): void {
    fillTheEventsBufferNearItsByteLimit();

    expect(statusOutput())
        ->toContain('✗ Overall status: issues detected')
        ->toContain('Max per feature: 5000 items or 6 MB')
        ->toMatch('/✗ events +8 items \[█{16}░{4}\]  80%\n/u')
        ->toContain('• Buffers approaching capacity, data may be dropped: events');
});

test('a buffer that is dropping items is named in the text and in --json', function (): void {
    overflowTheEventsBuffer();

    $output = statusOutput();

    expect($output)
        ->toContain('✗ Overall status: issues detected')
        ->toContain("! Buffer full, dropping the oldest items: events\n  Data is lost until a batch is sent and makes room.\n\n")
        ->toContain('• Buffers full, the oldest items are being dropped: events')
        ->toContain('• ranetrace:work is scheduled every minute. Check for a paused feature above')
        ->not->toContain('Buffers approaching capacity')
        ->and(statusJson()['buffers'])->toMatchArray(['overflowing' => ['events']]);
});

test('a full buffer and one that is nearly full are each named on their own line, with the advice once', function (): void {
    overflowTheEventsBuffer();
    app(RanetraceBatchBuffer::class)->addItems('logs', array_fill(0, 8, ['message' => 'line']));

    $output = statusOutput();

    expect($output)
        ->toContain('• Buffers full, the oldest items are being dropped: events')
        ->toContain('• Buffers approaching capacity, data may be dropped: logs')
        ->and(mb_substr_count($output, '• '))->toBe(3);
});

test('status warns about a stalled drain when buffered items wait past the drain window', function (): void {
    $buffer = app(RanetraceBatchBuffer::class);
    $buffer->addItem('events', ['event_name' => 'e1']);

    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();

    $this->artisan('ranetrace:status')
        ->expectsOutputToContain('No recent batch drain')
        ->assertSuccessful();
});

test('status still warns about a stalled drain after hours with no drain and no writes', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    $this->travel(2)->hours();

    $this->artisan('ranetrace:status')
        ->expectsOutputToContain('No recent batch drain for: events')
        ->assertSuccessful();
});

test('a stalled drain is reported as unhealthy, in the text and in --json', function (): void {
    stallTheEventsDrain();

    expect(statusOutput())->toContain('✗ Overall status: issues detected')
        ->not->toContain('✓ Overall status: healthy')
        ->and(statusJson()['healthy'])->toBeFalse();
});

test('status reports the ingest key as configured without naming its value', function (): void {
    Config::set('ranetrace.key', 'ingest-key');

    $this->artisan('ranetrace:status')
        ->expectsOutputToContain('Ingest API key: Configured')
        ->doesntExpectOutputToContain('ingest-key')
        ->assertSuccessful();
});

test('status outputs successfully with the --json flag', function (): void {
    $this->artisan('ranetrace:status', ['--json' => true])
        ->assertSuccessful();
});

test('status renders an active pause without crashing and shows the remaining time', function (): void {
    // time_remaining_seconds is a Carbon 3 float, and formatDuration() takes an
    // int: without the cast an active pause, the exact case the status command
    // exists to report, is a TypeError.
    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, '429');

    $this->artisan('ranetrace:status')
        ->expectsOutputToContain('errors               Paused (reason: 429, remaining: ')
        ->assertSuccessful();
});

test('a feature paused alone shows the guidance for its reason under its row', function (string $reason, string $guidance): void {
    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, $reason);

    $lines = explode("\n", statusOutput());
    $rowIndex = array_key_first(array_filter(
        $lines,
        fn (string $line): bool => str_contains($line, 'errors') && str_contains($line, "(reason: {$reason},"),
    ));

    expect($rowIndex)->not->toBeNull()
        ->and($lines[$rowIndex + 1])->toBe(str_repeat(' ', 25).'→ '.$guidance)
        ->and(implode("\n", $lines))->not->toContain('Recommendations');
})->with([
    '429' => ['429', 'Rate limited, auto-resumes'],
    '413' => ['413', 'Payload too large: client bug, investigate'],
    '422' => ['422', 'Request body rejected as malformed: client bug, investigate'],
    '500' => ['500', 'Ranetrace backend error: check backend health'],
    'a 200 that is not the API\'s' => ['unrecognised', 'The answers did not come from the Ranetrace API: check RANETRACE_BASE_URL and any proxy in between'],
    '403' => ['403', 'Subscription or permission issue: check your subscription and permissions'],
]);

test('the pause guidance prints once when Recommendations also prints', function (): void {
    fillTheEventsBufferNearCapacity();

    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, '429');

    $output = statusOutput();

    expect($output)->toContain('Recommendations')
        ->and(mb_substr_count($output, '→ Rate limited, auto-resumes'))->toBe(1)
        ->and($output)->not->toContain("Feature 'errors' paused");
});

test('a pause with an unknown reason prints no guidance line', function (): void {
    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, '418');

    $output = statusOutput();

    expect($output)->toContain('(reason: 418,')
        ->and($output)->not->toContain('→');
});

test('a pause whose stored reason is not a string is shown with its guidance, not a crash', function (): void {
    // The pause store only writes strings, so this takes an entry another
    // writer or a damaged cache left behind.
    Cache::store('array')->forever('ranetrace.feature.errors.pause', [
        'paused_until' => now()->addMinutes(10)->toIso8601String(),
        'reason' => 429,
    ]);
    Cache::store('array')->forever('ranetrace.feature.events.pause', [
        'paused_until' => now()->addMinutes(10)->toIso8601String(),
        'reason' => ['429'],
    ]);

    $output = statusOutput();

    expect($output)->toContain('errors               Paused (reason: 429, remaining: ')
        ->toContain('→ Rate limited, auto-resumes')
        ->toContain('events               Paused (reason: , remaining: ');
});

test('an expired feature pause shows no guidance', function (): void {
    storeExpiredFeaturePause('errors');

    $output = statusOutput();

    expect($output)->toContain('Pause expired')
        ->and($output)->not->toContain('→');
});

test('a global pause still lists its recommendations', function (): void {
    app(RanetracePauseManager::class)->setGlobalPause(900, '401');

    expect(statusOutput())
        ->toContain('• Check API credentials (401 indicates invalid/revoked key)')
        ->toContain('• Run: php artisan ranetrace:pause-clear --global');
});

test('the --json output carries the feature pause without the guidance, healthy while nothing waits too long', function (): void {
    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, '429');

    $output = statusOutput(['--json' => true]);
    $status = json_decode(mb_trim($output), true);

    expect($status['healthy'])->toBeTrue()
        ->and($status['pauses']['features']['errors'])->toMatchArray(['paused' => true, 'reason' => '429'])
        ->and($status['drain']['paused_stalled'])->toBe([])
        ->and($output)->not->toContain('Rate limited');
});

test('the --json output lists a paused feature its pause no longer excuses and is unhealthy', function (): void {
    pauseFeaturesWithItemsWaiting(['errors']);

    $status = statusJson();

    expect($status['healthy'])->toBeFalse()
        ->and($status['drain']['paused_stalled'])->toBe(['errors'])
        ->and($status['drain']['stalled'])->toBe([]);
});

test('a paused feature its pause no longer excuses gets its own warning block after the drain warning', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);
    pauseFeaturesWithItemsWaiting(['errors', 'logs']);

    $lines = explode("\n", statusOutput());
    $drainIndex = array_search('! No recent batch drain for: events', $lines, true);
    $pausedIndex = array_search('! Paused and not sending: errors, logs', $lines, true);

    expect($drainIndex)->not->toBeFalse()
        ->and($pausedIndex)->not->toBeFalse()
        ->and($lines[$pausedIndex - 1])->toBe('')
        ->and($pausedIndex)->toBeGreaterThan($drainIndex)
        ->and(array_slice($lines, $drainIndex, $pausedIndex - $drainIndex - 1))->toHaveCount(3)
        ->and($lines[$pausedIndex + 1])->toBe('  Buffered items are not being sent to Ranetrace, and have waited longer than one pause explains.')
        ->and($lines[$pausedIndex + 2])->toBe('  The reason is on each feature\'s row under "Feature pause status" above.');
});

test('a paused feature its pause no longer excuses is unhealthy and gets one recommendation, with each feature\'s guidance printed once', function (): void {
    pauseFeaturesWithItemsWaiting(['errors', 'logs']);

    $output = statusOutput();

    expect($output)->toContain('✗ Overall status: issues detected')
        ->toContain('! Paused and not sending: errors, logs')
        ->toContain('Recommendations')
        ->and(mb_substr_count($output, '• Paused and not sending: errors, logs. Fix the reason shown under "Feature pause status". The pause ends by itself, or clear it with: php artisan ranetrace:pause-clear --feature=<type>'))->toBe(1)
        ->and(mb_substr_count($output, '→ Subscription or permission issue: check your subscription and permissions'))->toBe(2)
        ->and($output)->not->toContain('No recent batch drain')
        ->not->toContain('No recent drain for');
});

test('a paused feature inside its grace prints neither the paused warning nor its recommendation', function (): void {
    $this->freezeTime();
    app(RanetraceBatchBuffer::class)->addItem('errors', ['message' => 'a']);
    $this->travel(DashboardData::PAUSED_DRAIN_GRACE_SECONDS)->seconds();
    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, '403');

    expect(statusOutput())->toContain('✓ Overall status: healthy')
        ->not->toContain('Paused and not sending')
        ->not->toContain('Recommendations');
});

test('the status output has no all-caps words besides acronyms', function (): void {
    $healthy = statusOutput();

    Config::set('ranetrace.key', null);
    overflowTheEventsBuffer();
    $pauseManager = app(RanetracePauseManager::class);
    $pauseManager->setGlobalPause(900, '401');
    $pauseManager->setFeaturePause('errors', 900, '429');
    $troubled = statusOutput();

    Cache::store('array')->flush();
    pauseFeaturesWithItemsWaiting(['errors']);
    $paused = statusOutput();

    expect($troubled)->toContain('Recommendations')
        ->and($paused)->toContain('• Paused and not sending: errors.');

    foreach ([$healthy, $troubled, $paused] as $output) {
        expect(allCapsWordsBesidesAcronyms($output))->toBe([]);
    }
});

test('an enabled app with no ingest key is reported as unhealthy, with the key recommendation once', function (): void {
    Config::set('ranetrace.key', null);

    $output = statusOutput();

    expect($output)->toContain('✗ Overall status: issues detected')
        ->and($output)->toContain('Ingest API key: Not configured')
        ->and($output)->toContain('Recommendations')
        ->and(mb_substr_count($output, '• Set RANETRACE_KEY in the environment that reports to Ranetrace (on a server, in its .env). It is the ingest key; the MCP tools use an OAuth connection, held by your MCP client'))->toBe(1)
        ->and($output)->not->toContain('RANETRACE_ENABLED');
});

test('the --json output reports an enabled app with no ingest key as unhealthy', function (): void {
    Config::set('ranetrace.key', null);

    $status = statusJson();

    expect($status['healthy'])->toBeFalse()
        ->and($status['config']['enabled'])->toBeTrue()
        ->and($status['config']['api_key_configured'])->toBeFalse();
});

test('an enabled app with an ingest key stays healthy and prints no enable hint', function (): void {
    $output = statusOutput();

    expect($output)->toContain('✓ Overall status: healthy')
        ->and($output)->toContain('Enabled: Yes')
        ->and($output)->not->toContain('→')
        ->and($output)->not->toContain('Recommendations')
        ->and(statusJson()['healthy'])->toBeTrue();
});

test('a disabled app is healthy and shows how to turn it on under the Enabled row', function (?string $key): void {
    Config::set('ranetrace.enabled', false);
    Config::set('ranetrace.key', $key);

    $output = statusOutput();
    $lines = explode("\n", $output);
    $enabledIndex = array_search('Enabled: No', $lines, true);

    expect($output)->toContain('✓ Overall status: healthy')
        ->and($enabledIndex)->not->toBeFalse()
        ->and($lines[$enabledIndex + 1])->toBe('  → Nothing new is captured. Items already buffered are still sent. Set RANETRACE_ENABLED=true to turn it on')
        ->and(mb_substr_count($output, 'RANETRACE_ENABLED'))->toBe(1)
        ->and($output)->not->toContain('Enable Ranetrace')
        ->and($output)->not->toContain('Recommendations')
        ->and(statusJson()['healthy'])->toBeTrue();
})->with([
    'without a key' => [null],
    'with a key' => ['ingest-key'],
]);

test('a disabled app lists neither the enable hint nor the key in Recommendations when something else is wrong', function (): void {
    Config::set('ranetrace.enabled', false);
    Config::set('ranetrace.key', null);
    app(RanetracePauseManager::class)->setGlobalPause(900, '401');

    $output = statusOutput();

    expect($output)->toContain('✗ Overall status: issues detected')
        ->and($output)->toContain('Recommendations')
        ->and(mb_substr_count($output, 'RANETRACE_ENABLED'))->toBe(1)
        ->and($output)->not->toContain('Enable Ranetrace')
        ->and($output)->not->toContain('• Set RANETRACE_KEY');
});

test('a blank ingest key counts as missing', function (string $key): void {
    Config::set('ranetrace.key', $key);

    $output = statusOutput();

    expect($output)->toContain('✗ Overall status: issues detected')
        ->and($output)->toContain('Ingest API key: Not configured')
        ->and($output)->toContain('• Set RANETRACE_KEY in the environment that reports to Ranetrace (on a server, in its .env)');
})->with([
    'empty' => [''],
    'a space' => [' '],
    'whitespace' => ["\t\n "],
]);

test('an enabled flag left as a string by env() decides health as capture reads it', function (string $enabled, bool $isEnabled): void {
    Config::set('ranetrace.enabled', $enabled);
    Config::set('ranetrace.key', null);

    $status = statusJson();

    expect($status['config']['enabled'])->toBe($isEnabled)
        ->and($status['healthy'])->toBe(! $isEnabled);
})->with([
    'zero' => ['0', false],
    'one' => ['1', true],
]);

test('the --json output has no heartbeat before one is accepted and its time after', function (): void {
    $this->freezeTime();
    Http::fake(['api.ranetrace.com/*' => Http::response(['success' => true], 200)]);

    $before = statusJson();

    (new SendHeartbeatToRanetraceJob)->handle(app(RanetraceApiClient::class));

    $after = statusJson();

    expect($before['heartbeat'])->toBe(['last_sent' => null])
        ->and($after['heartbeat'])->toBe(['last_sent' => now()->timestamp]);
});

test('the text output says no heartbeat was sent until one is, and then how long ago', function (): void {
    $this->freezeTime();

    expect(statusOutput())->toContain("Heartbeat\n─────────────────────────────────────────────────────────────\nNo heartbeat sent yet\n");

    recordHeartbeatSecondsAgo(125);

    expect(statusOutput())
        ->toContain("Heartbeat\n─────────────────────────────────────────────────────────────\nLast sent: 2m 5s ago\n")
        ->not->toContain('No heartbeat sent yet');
});

test('the heartbeat section sits between the schedule and the failed jobs', function (): void {
    expect(statusOutput())->toMatch('/^Schedule\n.*^Heartbeat\n.*^Failed jobs \(last 24h\)\n/ms');
});

test('a heartbeat stamped now or in the future reads as just now', function (int $offset): void {
    $this->freezeTime();
    recordHeartbeatSecondsAgo(-$offset);

    expect(statusOutput())->toContain('Last sent: just now');
})->with([
    'now' => [0],
    'a clock set back' => [30],
]);

test('a heartbeat stamp does not change whether the installation is healthy', function (?string $key, bool $healthy): void {
    Config::set('ranetrace.key', $key);

    $without = statusJson()['healthy'];

    recordHeartbeatSecondsAgo(0);

    $with = statusJson()['healthy'];

    expect($without)->toBe($healthy)
        ->and($with)->toBe($healthy);
})->with([
    'a healthy installation' => ['test-api-key', true],
    'an installation without a key' => [null, false],
]);
