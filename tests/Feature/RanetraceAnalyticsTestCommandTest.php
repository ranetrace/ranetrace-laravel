<?php

declare(strict_types=1);

use Illuminate\Bus\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Jaybizzle\CrawlerDetect\CrawlerDetect;
use Ranetrace\Laravel\Analytics\BotSignals;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Analytics\Middleware\TrackPageVisit;
use Ranetrace\Laravel\Analytics\VisitDataCollector;
use Ranetrace\Laravel\Jobs\HandlePageVisitJob;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;

/**
 * @return array<string, mixed>
 */
function dispatchedTestVisit(): array
{
    $visitData = null;

    Bus::assertDispatched(HandlePageVisitJob::class, function (HandlePageVisitJob $job) use (&$visitData): bool {
        $visitData = $job->getVisitData();

        return true;
    });

    return $visitData;
}

beforeEach(function (): void {
    Bus::fake();
    // The bus is faked, so no job runs. On a connection that runs a job at
    // once the command counts what its own run buffered, finds nothing and
    // fails, so these tests sit on one that hands the job to a worker.
    Config::set('queue.default', 'database');
    Config::set('ranetrace.website_analytics.enabled', true);
    Config::set('ranetrace.key', 'test-key');
});

test('ranetrace:test-analytics dispatches a visit with the keys the middleware builds, in the same order', function (): void {
    $this->artisan('ranetrace:test-analytics')->assertSuccessful();

    $collectorKeys = array_keys(VisitDataCollector::collect(Request::create('/')));

    expect(array_keys(dispatchedTestVisit()))
        ->toBe([...$collectorKeys, 'human_probability_score', 'human_probability_reasons']);
});

test('ranetrace:test-analytics names the browser and device a real desktop Chrome visit names', function (): void {
    Config::set('app.url', 'https://example.com');

    $this->artisan('ranetrace:test-analytics')->assertSuccessful();

    $visitData = dispatchedTestVisit();

    expect($visitData['browser_name'])->toBe('Chrome')
        ->and($visitData['device_type'])->toBe('desktop')
        ->and($visitData['path'])->toBe('/ranetrace-test-analytics');
});

test('ranetrace:test-analytics dispatches a visit whose human score clears min_human_score', function (): void {
    $this->artisan('ranetrace:test-analytics')->assertSuccessful();

    $visitData = dispatchedTestVisit();

    expect($visitData['human_probability_score'])
        ->toBeGreaterThanOrEqual((int) config('ranetrace.website_analytics.min_human_score'))
        ->and($visitData['human_probability_reasons'])->toContain(
            'Modern browser security headers present',
            'User-Agent Client Hints (Sec-CH-UA) present',
        );
});

test('ranetrace:test-analytics still clears min_human_score once repeated runs trip the request frequency penalty', function (): void {
    foreach (range(1, 12) as $run) {
        $this->artisan('ranetrace:test-analytics')->assertSuccessful();
    }

    $scores = [];

    Bus::assertDispatched(HandlePageVisitJob::class, function (HandlePageVisitJob $job) use (&$scores): bool {
        $scores[] = $job->getVisitData();

        return true;
    });

    $lastVisit = end($scores);

    expect($scores)->toHaveCount(12)
        ->and($lastVisit['human_probability_reasons'])->toContain('High request frequency detected')
        ->and($lastVisit['human_probability_score'])
        ->toBeGreaterThanOrEqual((int) config('ranetrace.website_analytics.min_human_score'));
});

test('ranetrace:test-analytics sends a user agent the middleware would not filter as a bot', function (): void {
    // The queued visit holds the raw user agent only under the debug switch.
    Config::set('ranetrace.website_analytics.debug.preserve_user_agent', true);

    $this->artisan('ranetrace:test-analytics')->assertSuccessful();

    $userAgent = dispatchedTestVisit()['user_agent'];
    $matchedPatterns = array_filter(
        BotSignals::SUSPICIOUS_USER_AGENT_PATTERNS,
        static fn (string $pattern): bool => mb_stripos($userAgent, $pattern) !== false,
    );

    expect((new CrawlerDetect)->isCrawler($userAgent))->toBeFalse()
        ->and($matchedPatterns)->toBe([]);
});

test('ranetrace:test-analytics dispatches no beacon handles even when the beacon is enabled', function (): void {
    Config::set('ranetrace.website_analytics.beacon.enabled', true);

    $this->artisan('ranetrace:test-analytics')->assertSuccessful();

    expect(dispatchedTestVisit())->not->toHaveKeys(['view_token', 'held_until', 'verified_human']);
});

test('ranetrace:test-analytics dispatches a visit on every run, since the middleware throttle does not apply', function (): void {
    $this->artisan('ranetrace:test-analytics')->assertSuccessful();
    $this->artisan('ranetrace:test-analytics')->assertSuccessful();

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 2);
});

test('ranetrace:test-analytics keeps the test path whatever app.url holds', function (string $appUrl): void {
    Config::set('app.url', $appUrl);

    $this->artisan('ranetrace:test-analytics')->assertSuccessful();

    $visitData = dispatchedTestVisit();

    expect($visitData['path'])->toBe('/ranetrace-test-analytics');
})->with([
    'empty' => '',
    'without a scheme' => 'example.com',
    'port' => 'http://example.test:8080',
    'trailing slash' => 'https://example.com/',
    'sub-path' => 'https://example.com/app',
]);

test('ranetrace:test-analytics queues its visit when the analytics queue is on, like the middleware', function (): void {
    $this->artisan('ranetrace:test-analytics')
        ->expectsOutputToContain('queued')
        ->assertSuccessful();

    Bus::assertNotDispatchedSync(HandlePageVisitJob::class);
});

test('ranetrace:test-analytics buffers its visit at once when the analytics queue is off, like the middleware', function (): void {
    Config::set('ranetrace.website_analytics.queue', false);
    Bus::swap(app(Dispatcher::class));

    $this->artisan('ranetrace:test-analytics')
        ->expectsOutputToContain('✅ Test page visit buffered for Ranetrace.')
        ->expectsOutputToContain('To send it now, run: php artisan ranetrace:work')
        ->doesntExpectOutputToContain('Test page visit sent to Ranetrace')
        ->assertSuccessful();

    expect(app(RanetraceBatchBuffer::class)->count('page_visits'))->toBe(1);
});

test('ranetrace:test-analytics is a no-op when analytics is disabled', function (): void {
    Config::set('ranetrace.website_analytics.enabled', false);

    $this->artisan('ranetrace:test-analytics')->assertSuccessful();

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('ranetrace:test-analytics names the list this machine copied and the last download apart', function (): void {
    $this->freezeTime();
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24', '198.51.100.0/24'], ['2001:db8:1::/48']));
    DataCenterRanges::contains('203.0.113.10');
    $this->travel(3)->hours();
    DataCenterRanges::renew();
    $this->travel(2)->hours();

    $this->artisan('ranetrace:test-analytics')
        ->expectsOutputToContain('Exclude data center addresses')
        ->expectsOutputToContain('Downloaded 5 hours ago and copied to this machine: version 0123456789abcdef, 2 IPv4 and 1 IPv6 ranges')
        ->expectsOutputToContain('Version 0123456789abcdef, confirmed current 2 hours ago')
        ->assertSuccessful();
});

test('ranetrace:test-analytics says when this machine copied the bundled data center list and nothing was downloaded', function (): void {
    DataCenterRanges::contains('203.0.113.10');

    $this->artisan('ranetrace:test-analytics')
        ->expectsOutputToContain(' ago and copied to this machine: version ')
        ->expectsOutputToContain('None in the cache store yet (ranetrace:work downloads the list once a day)')
        ->assertSuccessful();
});

test('ranetrace:test-analytics reads the bundled data center list from the package and makes no copy on a machine that has none', function (): void {
    $this->artisan('ranetrace:test-analytics')
        ->expectsOutputToContain(' ago and read from the package (this machine has no copy yet): version ')
        ->assertSuccessful();

    expect(file_exists(localDataCenterCopyPath()))->toBeFalse();
});

test('ranetrace:test-analytics gives the age of the data center list in the unit that fits it', function (int $seconds, string $age): void {
    $this->freezeTime();
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24']));
    DataCenterRanges::contains('203.0.113.10');
    $this->travel($seconds)->seconds();

    $this->artisan('ranetrace:test-analytics')
        ->expectsOutputToContain("Downloaded {$age} ago and copied to this machine: version 0123456789abcdef, 1 IPv4 and 0 IPv6 ranges")
        ->assertSuccessful();
})->with([
    'two days' => [2 * 86400, '2 days'],
    'five minutes' => [5 * 60, '5 minutes'],
]);

test('ranetrace:test-analytics says when data center addresses are not excluded', function (): void {
    Config::set('ranetrace.website_analytics.bot_detection.exclude_data_center_ips', false);

    [$exitCode, $output] = artisanRun('ranetrace:test-analytics');

    expect($exitCode)->toBe(0)
        ->and($output)->toMatch('/Exclude data center addresses\s*\|\s*❌ No/u')
        ->not->toContain('Data center list')
        ->not->toContain('Drops visits from the cloud data center networks');
});

test('ranetrace:test-analytics lists the data center filter last among the bot filters while it is on', function (): void {
    [$exitCode, $output] = artisanRun('ranetrace:test-analytics');

    expect($exitCode)->toBe(0)
        ->and($output)->toContain("Drops visits from the cloud data center networks on Ranetrace's list")
        ->and(mb_strpos($output, 'Drops visits from'))->toBeGreaterThan(mb_strpos($output, 'Requests scored as "bot" are excluded'));
});

test('ranetrace:test-analytics names the throttle window the middleware uses', function (mixed $configured, string $shown): void {
    Config::set('ranetrace.website_analytics.throttle_seconds', $configured);

    [$exitCode, $output] = artisanRun('ranetrace:test-analytics');

    expect($exitCode)->toBe(0)
        ->and($output)->toMatch('/Throttle\s*\|\s*'.preg_quote($shown, '/').'\s*\|/');
})->with([
    'a number' => ['60', '60 seconds'],
    'blank' => ['', '30 seconds'],
    'zero' => ['0', 'Off, every view counts'],
]);

test('ranetrace:test-analytics leaves a blank excluded path out of the list, as the middleware does', function (): void {
    Config::set('ranetrace.website_analytics.excluded_paths', ['', 'admin']);

    [$exitCode, $output] = artisanRun('ranetrace:test-analytics');

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('1 path(s)')
        ->toContain('/admin/*')
        ->not->toContain('//*');
});

test('ranetrace:test-analytics names the configured user agent limits among the bot filters', function (): void {
    Config::set('ranetrace.website_analytics.user_agent', ['min_length' => '20', 'max_length' => '800']);

    [$exitCode, $output] = artisanRun('ranetrace:test-analytics');

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Drops user agents under 20 or over 800 characters');
});

test('ranetrace:test-analytics lists the country and the beacon\'s answer as tracked only while each is on', function (bool $isOn): void {
    Config::set('ranetrace.website_analytics.country.enabled', $isOn);
    Config::set('ranetrace.website_analytics.beacon.enabled', $isOn);

    [$exitCode, $output] = artisanRun('ranetrace:test-analytics');

    expect($exitCode)->toBe(0)
        ->and(str_contains($output, 'The two-letter code Cloudflare puts on the request'))->toBe($isOn)
        ->and(str_contains($output, 'Whether the beacon on the page answered'))->toBe($isOn);
})->with(['on' => [true], 'off' => [false]]);

test('ranetrace:test-analytics names only bots of the package\'s own list as examples of it', function (): void {
    [, $output] = artisanRun('ranetrace:test-analytics');
    preg_match('/Extra bot list\s*\|\s*(.+?), etc\./', $output, $matches);
    $listedBots = (new ReflectionClassConstant(TrackPageVisit::class, 'DEFAULT_BOT_USER_AGENTS'))->getValue();

    expect($matches[1] ?? '')->not->toBe('')
        ->and(array_diff(explode(', ', $matches[1]), $listedBots))->toBe([]);
});

test('ranetrace:test-analytics names the minimum score and the client hint version floor the middleware uses', function (string $score, string $version, string $shownScore, string $shownHints): void {
    Config::set('ranetrace.website_analytics.min_human_score', $score);
    Config::set('ranetrace.website_analytics.bot_detection.modern_browser_min_version', $version);

    [$exitCode, $output] = artisanRun('ranetrace:test-analytics');

    expect($exitCode)->toBe(0)
        ->and($output)->toMatch('/Minimum human score\s*\|\s*'.$shownScore.'\s*\|/')
        ->toMatch('/Client hints required\s*\|\s*✅ '.$shownHints.'\s*\|/u');
})->with([
    'set' => ['50', '120', '50', 'From Chrome and Edge 120'],
    'blank' => ['', '', '70', 'From Chrome and Edge 100'],
    'zero' => ['0', '0', '0', 'From Chrome and Edge 0'],
]);

test('ranetrace:test-analytics says when client hints are not required', function (): void {
    Config::set('ranetrace.website_analytics.bot_detection.require_client_hints', false);

    [, $output] = artisanRun('ranetrace:test-analytics');

    expect($output)->toMatch('/Client hints required\s*\|\s*❌ No\s*\|/u');
});
