<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Ranetrace\Laravel\Dashboard\DashboardData;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;

beforeEach(function (): void {
    // The dashboard's default gate allows the local environment.
    $this->app['env'] = 'local';
});

test('the dashboard renders the shell and every panel', function (): void {
    $response = $this->get('/ranetrace');

    $response->assertOk();
    expect($response->getContent())
        ->toContain('Ranetrace')
        ->toContain('Checks')
        ->toContain('Configuration')
        ->toContain('Pipeline buffers')
        ->toContain('Pauses')
        ->toContain('Registered surfaces')
        ->toContain('Failed jobs (24h)')
        ->toContain('Environment')
        ->toContain('Internal log')
        // health badge: empty buffers + key configured in tests => healthy
        ->toContain('Healthy')
        // links to the externally-served, version-busted assets (CSP-clean)
        ->toContain('ranetrace.css?v=')
        ->toContain('ranetrace.js?v=');
});

test('the dashboard links out to the hosted Ranetrace dashboard', function (): void {
    Config::set('ranetrace.dashboard.hosted_url', 'https://example.test/captured');

    expect($this->get('/ranetrace')->getContent())
        ->toContain('https://example.test/captured')
        ->toContain('View captured data');
});

test('the header says no heartbeat was sent yet while none was accepted', function (): void {
    expect($this->get('/ranetrace')->assertOk()->getContent())
        ->toContain('<span>Last heartbeat <b>No heartbeat sent yet</b></span>');
});

test('an hours old heartbeat leaves the health badge healthy', function (): void {
    $this->freezeTime();
    recordHeartbeatSecondsAgo(5 * 3600);

    expect($this->get('/ranetrace')->assertOk()->getContent())
        ->toContain('<span>Last heartbeat <b>5h 0m ago</b></span>')
        ->toContain('rt-badge rt-badge--ok')
        ->toContain('Healthy')
        ->not->toContain('Issues detected');
});

test('the pauses panel shows the time left in the units the status command uses', function (): void {
    // A pause is stored without its fraction of a second, so frozen between two
    // seconds it may read as one second less.
    $this->freezeSecond();
    app(RanetracePauseManager::class)->setFeaturePause('errors', 2 * 3600 + 5 * 60, '429');

    expect($this->get('/ranetrace')->assertOk()->getContent())
        ->toContain('<span class="rt-kv__val">2h 5m</span>');
});

test('the buffers panel names both limits of a buffer', function (): void {
    Config::set('ranetrace.batch.max_buffer_size', 1500);

    expect($this->get('/ranetrace')->assertOk()->getContent())
        ->toContain('Capacity 1,500 items or '.(RanetraceBatchBuffer::MAX_BUFFER_BYTES / 1_000_000).' MB/feature');
});

test('the checks panel renders remediation text for a failing check', function (): void {
    Config::set('ranetrace.key', null);

    expect($this->get('/ranetrace')->getContent())
        ->toContain('API key is missing')
        ->toContain('Set RANETRACE_KEY');
});

test('the dashboard surfaces live state: a pause and a stalled buffer', function (): void {
    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, '429');
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    // Age the buffered item past the drain window so it reads as stalled.
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();

    $response = $this->get('/ranetrace');

    $response->assertOk();
    expect($response->getContent())
        ->toContain('Rate limited') // 429 reason explanation
        ->toContain('Drain stalled'); // buffered item overdue, never drained
});

test('the dashboard says a pause came from answers that are not the API\'s', function (): void {
    app(RanetracePauseManager::class)->setFeaturePause('events', 900, 'unrecognised');

    $this->get('/ranetrace')->assertOk()->assertSee('The answers did not come from the Ranetrace API');
});

test('a feature paused and not sending gets the paused note, without the hint about the worker', function (): void {
    $this->freezeTime();
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    app(RanetracePauseManager::class)->setFeaturePause('events', 900, 'network');

    $html = $this->get('/ranetrace')->assertOk()->getContent();

    expect($html)
        ->toContain("Paused: buffered items aren't being sent.")
        ->toContain('rt-buffer__note rt-buffer__note--bad')
        ->toContain('Paused and not sending: events')
        ->toContain('rt-badge rt-badge--bad')
        ->not->toContain('Drain stalled: buffered items')
        ->not->toContain('Stalled drains usually mean the worker');
});

test('a stalled feature beside a paused one keeps the worker hint and each its own note', function (): void {
    $this->freezeTime();
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);
    app(RanetraceBatchBuffer::class)->addItem('errors', ['message' => 'a']);
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    app(RanetracePauseManager::class)->setFeaturePause('events', 900, 'network');

    $html = $this->get('/ranetrace')->assertOk()->getContent();

    expect(mb_substr_count($html, "Paused: buffered items aren't being sent."))->toBe(1)
        ->and(mb_substr_count($html, "Drain stalled: buffered items aren't being sent."))->toBe(1)
        ->and($html)->toContain('Stalled drains usually mean the worker')
        ->and($html)->toContain('Run <code>php artisan ranetrace:status</code> to see why: it reads your schedule, which this page cannot.')
        ->and($html)->not->toContain('is scheduled every minute');
});

test('the health badge reads Issues detected while a drain is stalled', function (): void {
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();

    expect($this->get('/ranetrace')->getContent())
        ->toContain('rt-badge rt-badge--bad')
        ->toContain('Issues detected')
        ->not->toContain('rt-badge rt-badge--ok');
});

test('the page speaks its warnings and its log panel with no em-dash anywhere', function (): void {
    // The house writing rule keeps the dash out of anything the package says.
    // Same arrangement as the live-state test above, so the drain-stalled
    // warning and the 429 pause reason both render.
    app(RanetracePauseManager::class)->setFeaturePause('errors', 900, '429');
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    // Age the buffered item past the drain window so it reads as stalled.
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();

    // No log fixture: this test's storage directory (see TestCase) starts
    // empty, so the log panel renders its empty state and no line an earlier
    // run wrote can carry a dash into the sweep below.
    $response = $this->get('/ranetrace');

    $response->assertOk();

    // Every config and environment value is set here, so the page renders no
    // empty-value marker and the whole of it can be swept for the character.
    expect($response->getContent())
        ->toContain('<title>Ranetrace diagnostics</title>')
        ->toContain("Drain stalled: buffered items aren't being sent.")
        ->toContain('Internal log: warnings and errors')
        ->toContain('Rate limited, auto-resumes')
        ->toContain('No recent warnings or errors, or the internal log file isn’t present yet.')
        ->not->toContain("\u{2014}");
});

test('the configuration panel names the batch cache store and queue it was given', function (): void {
    $html = view('ranetrace::dashboard.panels._config', [
        'status' => ['config' => ['cache_driver' => 'redis', 'cache_driver_is_app_default' => false, 'queue_name' => 'ranetrace', 'queue_landing' => 'ranetrace', 'queue_connection' => config('queue.default')]],
    ])->render();

    expect(dashboardPanelValue($html, 'Cache driver'))->toBe('redis')
        ->and(dashboardPanelValue($html, 'Batch queue'))->toBe('ranetrace');
});

test('the configuration panel names a setting that is off because of the word it holds', function (): void {
    config()->set('ranetrace.logging.enabled', 'on');

    $panel = fn (): string => view('ranetrace::dashboard.panels._config', ['status' => app(DashboardData::class)->collectStatus()])->render();

    expect($panel())->toContain(e("RANETRACE_LOGGING_ENABLED is 'on', which is not true or false, so it counts as false"));

    config()->set('ranetrace.logging.enabled', true);

    expect($panel())->not->toContain('which is not true or false');
});

test('the environment panel reads unknown for every value it was not given', function (): void {
    $html = view('ranetrace::dashboard.panels._environment')->render();

    foreach (['App environment', 'Laravel', 'PHP', 'Queue connection', 'Cache store'] as $label) {
        expect(dashboardPanelValue($html, $label))->toBe('unknown');
    }

    expect(dashboardPanelValue($html, 'Package'))->toBe('dev')
        ->and($html)->not->toContain("\u{2014}");
});

test('a freshly buffered item is shown as waiting, not stalled', function (): void {
    // The exact false-positive reported in production: an item placed in the
    // buffer and waiting for the next ranetrace:work run must not read as stalled.
    app(RanetraceBatchBuffer::class)->addItem('events', ['event_name' => 'e1']);

    $response = $this->get('/ranetrace');

    $response->assertOk();
    expect($response->getContent())->not->toContain('Drain stalled');
});

test('the dashboard degrades to 200 (never 500) when the cache store is unavailable', function (): void {
    // A bogus store name makes every cache read throw; DashboardData catches
    // each and degrades to a safe default, so the page must still render.
    Config::set('ranetrace.batch.cache_driver', 'does-not-exist');

    $this->get('/ranetrace')
        ->assertOk()
        ->assertSee('Ranetrace');
});

test('a fresh install (no API key) renders without 500-ing', function (): void {
    Config::set('ranetrace.key', null);

    $response = $this->get('/ranetrace');

    $response->assertOk();
    expect($response->getContent())->toContain('Missing'); // API key pill
});

test('the dashboard is forbidden in production but its assets are not gated', function (): void {
    $this->app['env'] = 'production';

    // Data route stays behind the gate.
    $this->get('/ranetrace')->assertForbidden();

    // Assets serve publicly (no secrets) so the page stays CSP-clean.
    $css = $this->get('/ranetrace/ranetrace.css');
    $css->assertOk();
    expect($css->headers->get('Content-Type'))->toContain('text/css');
    expect($css->headers->get('Cache-Control'))->toContain('max-age=31536000');

    $js = $this->get('/ranetrace/ranetrace.js');
    $js->assertOk();
    expect($js->headers->get('Content-Type'))->toContain('javascript');
    expect($js->headers->get('Cache-Control'))->toContain('immutable');
});

test('the rendered page carries no inline style or script (CSP-clean)', function (): void {
    $html = $this->get('/ranetrace')->getContent();

    expect($html)
        ->not->toContain('<style')
        ->not->toContain('style=')
        ->not->toMatch('/<script(?![^>]*\bsrc=)/'); // only external <script src=...>
});

test('the health badge reads issues detected for an enabled app with no ingest key', function (): void {
    Config::set('ranetrace.key', null);

    expect($this->get('/ranetrace')->getContent())
        ->toContain('rt-badge--bad')
        ->toContain('Issues detected')
        ->not->toContain('rt-badge--ok');
});

test('the health badge and the checks agree for a disabled app with no ingest key', function (): void {
    Config::set('ranetrace.enabled', false);
    Config::set('ranetrace.key', null);

    expect($this->get('/ranetrace')->getContent())
        ->toContain('rt-badge--ok')
        ->toContain('Healthy')
        ->not->toContain('Issues detected')
        ->not->toContain('failing')
        ->toContain('Ranetrace is disabled, so nothing new is captured');
});
