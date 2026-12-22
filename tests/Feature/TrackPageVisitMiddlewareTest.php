<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Analytics\Middleware\TrackPageVisit;
use Ranetrace\Laravel\Jobs\HandlePageVisitJob;

test('it tracks page visits for normal requests', function (): void {
    Bus::fake();

    $response = $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/91.0',
    ])->get('/');

    $response->assertStatus(200);

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it does not track crawler visits', function (): void {
    Bus::fake();
    letEveryScoreThrough();

    visitFrom('203.0.113.7', ['User-Agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']);

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it does not track requests without user agent', function (): void {
    Bus::fake();
    letEveryScoreThrough();
    config(['ranetrace.website_analytics.user_agent.min_length' => 0]);

    visitFrom('203.0.113.7', ['User-Agent' => '']);

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it respects excluded paths configuration', function (): void {
    Bus::fake();

    // Real routes, so the request reaches the middleware: a routeless path
    // 404s during routing and would pass this test with the exclusion check
    // deleted entirely.
    Route::get('/admin/dashboard', fn () => response('OK'))
        ->middleware(['web', TrackPageVisit::class]);
    Route::get('/api/users', fn () => response('OK'))
        ->middleware(['web', TrackPageVisit::class]);

    config(['ranetrace.website_analytics.excluded_paths' => ['admin', 'api']]);

    $this->withHeaders(humanBrowserHeaders())->get('/admin/dashboard')->assertStatus(200);

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    $this->withHeaders(humanBrowserHeaders())->get('/api/users')->assertStatus(200);

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    $this->withHeaders(humanBrowserHeaders())->get('/products')->assertStatus(200);

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it excludes the default paths when a published config omits the key', function (): void {
    Bus::fake();

    Route::get('/admin/dashboard', fn () => response('OK'))
        ->middleware(['web', TrackPageVisit::class]);

    $analytics = config('ranetrace.website_analytics');
    unset($analytics['excluded_paths']);
    registerWithPublishedConfig([...config('ranetrace'), 'website_analytics' => $analytics]);

    $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
        'Accept' => 'text/html',
        'Accept-Language' => 'en-US',
    ])->get('/admin/dashboard')->assertStatus(200);

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it excludes a path whose first segment arrives percent-encoded', function (): void {
    Bus::fake();

    // A real route is needed: without one the request 404s during routing and
    // never reaches the middleware, which would pass this test for the wrong
    // reason.
    Route::get('/admin/dashboard', fn () => response('OK'))
        ->middleware(['web', TrackPageVisit::class]);

    config(['ranetrace.website_analytics.excluded_paths' => ['admin']]);

    $headers = humanBrowserHeaders();

    // Routes to the same excluded handler; $request->path() would still read
    // `%61dmin/dashboard` and miss the exclusion list.
    $this->withHeaders($headers)->get('/%61dmin/dashboard')->assertStatus(200);

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it tracks allowed paths', function (): void {
    Bus::fake();

    config(['ranetrace.website_analytics.excluded_paths' => ['admin']]);

    $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/91.0',
    ])->get('/products');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it filters suspicious user agents', function (): void {
    Bus::fake();
    letEveryScoreThrough();

    $suspiciousAgents = [
        'curl/7.68.0',
        'python-requests',
        'Postman Runtime',
        'test',
        'ab', // Too short
        'Go-http-client/1.1',
        'axios/0.21.1',
        'HeadlessChrome/91.0',
        'Puppeteer/10.0',
    ];

    foreach ($suspiciousAgents as $agent) {
        visitFrom('203.0.113.7', ['User-Agent' => $agent]);
    }

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it includes human probability score', function (): void {
    Bus::fake();

    $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/91.0',
        'Accept' => 'text/html',
        'Accept-Language' => 'en-US',
    ])->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class, function ($job): bool {
        return isset($job->getVisitData()['human_probability_score'])
            && isset($job->getVisitData()['human_probability_reasons']);
    });
});

test('it throttles duplicate visits', function (): void {
    Bus::fake();

    $headers = humanBrowserHeaders();

    // First request
    $this->withHeaders($headers)->get('/test-page');
    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    // Second request within throttle window
    $this->withHeaders($headers)->get('/test-page');
    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1); // Still just 1
});

test('it captures two devices behind one IP on the same path within the window', function (): void {
    Bus::fake();

    // An office or a carrier NAT puts many people behind one address. Keying
    // the throttle on IP + path alone counted all of them as one visitor.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeaders(humanBrowserHeaders())
        ->get('/test-page')
        ->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeaders(browserHeadersWithUserAgent(
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.5; rv:128.0) Gecko/20100101 Firefox/128.0'
        ))
        ->get('/test-page')
        ->assertOk();

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 2);

    // The same device reloading is still one visit.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeaders(humanBrowserHeaders())
        ->get('/test-page')
        ->assertOk();

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 2);
});

test('it throttles encoded variants of one path into a single bucket', function (): void {
    Bus::fake();

    $headers = humanBrowserHeaders();

    $this->withHeaders($headers)->get('/test-page')->assertStatus(200);
    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    // Same page, re-encoded request line: the router rawurldecodes and matches
    // the same route, so this must not open a fresh throttle bucket.
    $this->withHeaders($headers)->get('/%74est-page')->assertStatus(200);
    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    // Lowercase hex is a third spelling of the same request.
    $this->withHeaders($headers)->get('/%74est-%70age')->assertStatus(200);
    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);
});

test('no cache key of a visit holds the visitor\'s address, or a hash of it that can be made without the salt', function (): void {
    Bus::fake();
    $keys = [];
    Event::listen(function (KeyWritten $event) use (&$keys): void {
        $keys[] = $event->key;
    });

    visitFrom('203.0.113.7');

    // The user agent hash and the path travel with the visit, so a key made
    // from the address and those two alone could be matched by trying every
    // IPv4 address.
    $visit = Bus::dispatched(HandlePageVisitJob::class)->first()->getVisitData();
    $unsalted = md5('203.0.113.7|'.$visit['user_agent_hash'].'|'.$visit['path']);
    $prefixes = array_map(static fn (string $key): string => Str::beforeLast($key, ':'), $keys);

    expect($prefixes)->toContain('ranetrace:request_frequency', 'ranetrace:visit')
        ->and(implode("\n", $keys))
        ->not->toContain('203.0.113.7')
        ->not->toContain($unsalted);
});

test('it keeps throttling across a minute boundary within the throttle window', function (): void {
    Bus::fake();
    config(['ranetrace.website_analytics.throttle_seconds' => 120]);

    $headers = humanBrowserHeaders();

    // Pin to 10 seconds before a minute boundary.
    $this->travelTo(Carbon::create(2026, 1, 1, 10, 0, 50));
    $this->withHeaders($headers)->get('/test-page');
    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    // 30s later, now in the NEXT minute, but still inside the 120s window.
    // A per-minute key bucket would reset here and dispatch again.
    $this->travelTo(Carbon::create(2026, 1, 1, 10, 1, 20));
    $this->withHeaders($headers)->get('/test-page');
    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    $this->travelBack();
});

test('the throttle window follows a number set in the environment, which arrives as a string, and is 30 seconds for anything else', function (mixed $configured, int $seconds): void {
    Bus::fake();
    $this->freezeTime();
    config(['ranetrace.website_analytics.throttle_seconds' => $configured]);

    visitFrom('203.0.113.7');
    $this->travel($seconds - 1)->seconds();
    visitFrom('203.0.113.7');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    $this->travel(1)->seconds();
    visitFrom('203.0.113.7');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 2);
})->with([
    'a numeric string' => ['60', 60],
    'blank' => ['', 30],
    'null' => [null, 30],
    'text' => ['soon', 30],
]);

test('a throttle window of zero or less counts every view', function (mixed $configured): void {
    Bus::fake();
    config(['ranetrace.website_analytics.throttle_seconds' => $configured]);

    visitFrom('203.0.113.7');
    visitFrom('203.0.113.7');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 2);
})->with([
    'zero from the environment' => ['0'],
    'zero' => [0],
    'a negative number' => ['-5'],
]);

test('a user agent length limit that is blank or not a number gives the default limits', function (mixed $configured): void {
    Bus::fake();
    config(['ranetrace.website_analytics.user_agent' => ['min_length' => $configured, 'max_length' => $configured]]);

    visitFrom('203.0.113.7');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    // One over the default maximum, which is the only thing it is refused for.
    $longUserAgent = ['User-Agent' => mb_str_pad(humanBrowserHeaders()['User-Agent'], 1001, ' x')];
    visitFrom('203.0.113.7', $longUserAgent);

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    config(['ranetrace.website_analytics.user_agent.max_length' => 1001]);
    visitFrom('203.0.113.7', $longUserAgent);

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 2);
})->with([
    'blank' => [''],
    'null' => [null],
    'text' => ['long'],
]);

test('a user agent length limit set in the environment, which arrives as a string, is used', function (): void {
    Bus::fake();
    $length = mb_strlen(humanBrowserHeaders()['User-Agent']);

    config(['ranetrace.website_analytics.user_agent.max_length' => (string) ($length - 1)]);
    visitFrom('203.0.113.7');

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    config(['ranetrace.website_analytics.user_agent.max_length' => (string) $length]);
    visitFrom('203.0.113.7');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);
});

test('it does not track when analytics is disabled', function (): void {
    Bus::fake();

    visitFrom('203.0.113.7');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    // Switched off after boot, so the middleware is still on the route and has
    // to read the setting itself.
    config(['ranetrace.website_analytics.enabled' => false]);
    visitFrom('203.0.113.8');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);
});

test('it skips internal requests', function (): void {
    Bus::fake();

    visitFrom('203.0.113.7');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    visitFrom('203.0.113.8', ['X-Client-Mode' => 'passive']);

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);
});

test('it filters requests without Accept-Language header', function (): void {
    Bus::fake();
    letEveryScoreThrough();

    // Create a request without Accept-Language
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
    $request->headers->set('Accept', 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8');

    // Remove the default Accept-Language header that Laravel adds
    $request->headers->remove('Accept-Language');

    // Verify no Accept-Language header
    expect($request->header('Accept-Language'))->toBeNull();

    $middleware = new TrackPageVisit;
    $response = $middleware->handle($request, function ($req) {
        return response('OK');
    });

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    $request->headers->set('Accept-Language', 'en-US');
    $middleware->handle($request, fn () => response('OK'));

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it filters requests with generic Accept header', function (): void {
    Bus::fake();

    $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
        'Accept' => '*/*',
        'Accept-Language' => 'en-US',
    ])->get('/');

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('only a request for an HTML page is a visit', function (array $headers, bool $isVisit): void {
    Bus::fake();
    letEveryScoreThrough();

    visitFrom('203.0.113.7', $headers);

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, $isVisit ? 1 : 0);
})->with([
    'a browser prefetch' => [['Sec-Purpose' => 'prefetch'], true],
    'an XHTML page' => [['Accept' => 'application/xhtml+xml'], true],
    'an HTML page named last and in capitals' => [['Accept' => 'application/xml;q=0.9, TEXT/HTML ;q=0.8'], true],
    'an Inertia page visit' => [['Accept' => 'text/html, application/xhtml+xml', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia' => 'true'], true],
    'an Inertia refresh of named props' => [[
        'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'Orders',
        'X-Inertia-Partial-Data' => 'orders',
    ], false],
    'an Inertia refresh of all but the named props' => [[
        'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'Orders',
        'X-Inertia-Partial-Except' => 'statistics',
    ], false],
    'a JSON call' => [['Accept' => 'application/json, text/plain, */*', 'X-Requested-With' => 'XMLHttpRequest'], false],
    'an image' => [['Accept' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8'], false],
    'a type that only starts like HTML' => [['Accept' => 'text/html-fragment'], false],
]);

test('a page opened through wire:navigate is a visit', function (array $headers): void {
    Bus::fake();

    visitFrom('203.0.113.7', ['Accept' => '*/*', 'X-Livewire-Navigate' => '1', ...$headers]);

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);
})->with([
    // What headless Chrome 159 and macOS WebKit sent for a click on such a link.
    'from Chrome' => [[
        'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
        'Sec-CH-UA' => '"Google Chrome";v="159", "Not/A)Brand";v="8", "Chromium";v="159"',
        'Sec-Fetch-Site' => 'same-origin',
        'Sec-Fetch-Mode' => 'cors',
        'Sec-Fetch-Dest' => 'empty',
        'Accept-Encoding' => 'gzip, deflate, br, zstd',
        'Referer' => 'https://example.com/',
    ]],
    'from Safari' => [[
        'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
        'Sec-Fetch-Site' => 'same-origin',
        'Sec-Fetch-Mode' => 'cors',
        'Sec-Fetch-Dest' => 'empty',
        'Accept-Encoding' => 'gzip, deflate, br, zstd',
        'Referer' => 'https://example.com/',
    ]],
    'from Livewire 3, which sends the header without a value' => [['X-Livewire-Navigate' => '']],
]);

test('the wire:navigate header stands in for the HTML one and for no other check', function (array $headers): void {
    Bus::fake();
    letEveryScoreThrough();

    visitFrom('203.0.113.7', ['Accept' => '*/*', 'X-Livewire-Navigate' => '1', ...$headers]);

    Bus::assertNotDispatched(HandlePageVisitJob::class);
})->with([
    'a bot user agent' => [['User-Agent' => 'Mozilla/5.0 (compatible; ExampleBot/1.0)']],
    'a crawler user agent' => [['User-Agent' => 'Mozilla/5.0 (compatible; Yahoo! Slurp; http://help.yahoo.com/help/us/ysearch/slurp)']],
    'no Accept-Language header' => [['Accept-Language' => '']],
    'a modern Chrome without client hints' => [['User-Agent' => chromeUserAgent(140)]],
    'an Accept header for something else' => [['Accept' => 'application/json']],
    'no Accept header' => [['Accept' => '']],
    'a Livewire update' => [['X-Livewire' => '1']],
]);

test('a wire:navigate request that scores as a bot is not a visit', function (): void {
    Bus::fake();

    visitFrom('203.0.113.7', ['Accept' => '*/*', 'X-Livewire-Navigate' => '1', 'User-Agent' => 'SomeHttpClient/1.0 (no browser named here)']);

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('a request the header checks refuse does not count towards the request frequency of its address', function (string $header, string $value): void {
    Bus::fake();

    // Enough to put the frequency penalty on the page view after them, which
    // would take it under the minimum score.
    for ($request = 1; $request <= 12; $request++) {
        visitFrom('203.0.113.7', [$header => $value]);
    }

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class);
})->with([
    'a generic Accept header, as a background fetch sends' => ['Accept', '*/*'],
    'no Accept header' => ['Accept', ''],
    'no Accept-Language header' => ['Accept-Language', ''],
]);

test('it tracks requests with proper browser headers', function (): void {
    Bus::fake();

    $this->withHeaders(humanBrowserHeaders() + ['Accept-Encoding' => 'gzip, deflate, br'])->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it ignores a misconfigured request_filter that does not implement RequestFilter', function (): void {
    Bus::fake();

    // A class that exists but does NOT implement the RequestFilter contract.
    config(['ranetrace.website_analytics.request_filter' => stdClass::class]);

    $this->withHeaders(humanBrowserHeaders())->get('/test-page')->assertStatus(200);

    // The bad filter is skipped (not invoked), so capture proceeds normally.
    // Before the instanceof guard this threw and the visit was never dispatched.
    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('a request_filter that cannot be used is reported at most once an hour, and the visits are captured', function (mixed $filter, string $warning): void {
    $this->freezeTime();
    Bus::fake();
    config(['ranetrace.website_analytics.request_filter' => $filter]);
    $warnings = static fn (): int => mb_substr_count(internalLogText(), $warning);

    visitFrom('203.0.113.7');
    visitFrom('203.0.113.8');

    expect($warnings())->toBe(1);
    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 2);

    $this->travel(3600)->seconds();
    visitFrom('203.0.113.9');

    expect($warnings())->toBe(2);
})->with([
    'a class that does not exist' => ['App\\Analytics\\MistypedFilter', 'request_filter is not a class that exists'],
    'a class of the wrong type' => [stdClass::class, 'request_filter does not implement RequestFilter'],
    'a class and a method' => [['App\\Analytics\\Filter', 'handle'], 'request_filter is not a class that exists'],
]);

test('a blank request_filter is no filter, and nothing is reported', function (?string $filter): void {
    Bus::fake();
    config(['ranetrace.website_analytics.request_filter' => $filter]);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class);
    expect(internalLogText())->not->toContain('request_filter');
})->with(['null' => [null], 'empty' => ['']]);

test('the middleware never lets a capture failure 500 the request (failure isolation)', function (): void {
    Bus::fake();

    // A valid RequestFilter whose shouldSkip() throws mid-capture, simulating an
    // unexpected fault inside captureVisit().
    config(['ranetrace.website_analytics.request_filter' => ThrowingRequestFilterFixture::class]);

    $response = $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
        'Accept' => 'text/html',
        'Accept-Language' => 'en-US',
    ])->get('/test-page');

    // The throw is swallowed by the middleware's try/catch; the user still gets
    // their page (no 500) and nothing is dispatched.
    $response->assertStatus(200);
    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('the queued and the buffered visit carry no raw IP or user agent, only the hash of the user agent', function (): void {
    Bus::fake();

    $this->withHeaders([
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
        'Accept' => 'text/html',
        'Accept-Language' => 'en-US',
    ])->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class, function ($job): bool {
        $raw = $job->getVisitData();

        // handle() buffers filterPayload($visitData); replicate that to inspect
        // exactly what reaches the buffer/API.
        $filterPayload = new ReflectionMethod($job, 'filterPayload');
        $buffered = $filterPayload->invoke($job, $raw);

        return ! array_key_exists('ip', $raw)
            && ! array_key_exists('ip', $buffered)
            && ! array_key_exists('user_agent', $raw)
            && ! array_key_exists('user_agent', $buffered)
            && array_key_exists('user_agent_hash', $raw)
            && array_key_exists('user_agent_hash', $buffered);
    });
});

test('the queued and the buffered visit carry the raw user agent while the debug switch preserves it', function (): void {
    Bus::fake();
    config(['ranetrace.website_analytics.debug.preserve_user_agent' => true]);

    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36';

    $this->withHeaders([
        'User-Agent' => $userAgent,
        'Accept' => 'text/html',
        'Accept-Language' => 'en-US',
    ])->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class, function ($job) use ($userAgent): bool {
        $raw = $job->getVisitData();
        $buffered = (new ReflectionMethod($job, 'filterPayload'))->invoke($job, $raw);

        return ($raw['user_agent'] ?? null) === $userAgent
            && ($buffered['user_agent'] ?? null) === $userAgent;
    });
});

test('it filters AI bot user agents', function (): void {
    Bus::fake();
    letEveryScoreThrough();

    $aiBots = [
        'GPTBot/1.0',
        'ClaudeBot/1.0',
        'ChatGPT-User/1.0',
        'Claude-Web/1.0',
    ];

    foreach ($aiBots as $bot) {
        visitFrom('203.0.113.7', ['User-Agent' => $bot]);
    }

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it tracks a Cubot phone, whose brand name contains bot, and filters a bot that names one', function (): void {
    Bus::fake();
    $cubotPhone = 'Mozilla/5.0 (Linux; Android 13; CUBOT P80) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Mobile Safari/537.36';

    visitFrom('203.0.113.7', ['User-Agent' => $cubotPhone.' (compatible; ExampleBot/1.0)']);

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7', ['User-Agent' => $cubotPhone]);

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('a blank entry in the extra bot list matches no visitor, and the entries beside it still do', function (mixed $entries): void {
    Bus::fake();
    config(['ranetrace.website_analytics.extra_bot_user_agents' => $entries]);

    visitFrom('203.0.113.7');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);

    visitFrom('203.0.113.7', ['User-Agent' => humanBrowserHeaders()['User-Agent'].' CustomMonitor/2']);

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);
})->with([
    'empty' => [['', 'custommonitor/']],
    'whitespace' => [[' ', 'custommonitor/']],
    'null' => [[null, 'custommonitor/']],
]);

test('a blank entry in the excluded paths does not exclude the home page', function (?string $blank): void {
    Bus::fake();
    config(['ranetrace.website_analytics.excluded_paths' => [$blank, 'products']]);

    $this->withHeaders(humanBrowserHeaders())->get('/products')->assertOk();

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class);
})->with(['empty' => [''], 'null' => [null]]);

test('it filters headless browser user agents', function (): void {
    Bus::fake();
    letEveryScoreThrough();

    $headlessBrowsers = [
        'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/91.0.4472.124 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36 Puppeteer',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36 Playwright',
    ];

    foreach ($headlessBrowsers as $browser) {
        visitFrom('203.0.113.7', ['User-Agent' => $browser]);
    }

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it rejects a modern Chrome user agent that sends no client hint headers', function (): void {
    Bus::fake();

    // A current Chrome user agent with none of the Sec-Fetch / Sec-CH-UA headers
    // a real Chromium build always sends, the hallmark of a spoofed HTTP client.
    $this->withHeaders(browserHeadersWithUserAgent(chromeUserAgent(120)))->get('/');

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it rejects a modern Edge user agent that sends no client hint headers', function (): void {
    Bus::fake();

    // Chromium-based Edge reports both `Chrome/` and `Edg/`, so it is covered by
    // the same rule; the config comment promises Chrome and Edge alike.
    $this->withHeaders(browserHeadersWithUserAgent(edgeUserAgent(120)))->get('/');

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it tracks a modern Chrome user agent that sends client hint headers', function (): void {
    Bus::fake();

    $this->withHeaders(browserHeadersWithUserAgent(chromeUserAgent(120)) + [
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Dest' => 'document',
        'Sec-CH-UA' => '"Not_A Brand";v="8", "Chromium";v="120", "Google Chrome";v="120"',
    ])->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('a single client hint header is enough to clear the check', function (string $header): void {
    Bus::fake();

    // Any one of the four proves the request came from something that speaks
    // fetch metadata. A proxy that forwards only part of the set must not cost a
    // real visitor their visit, and `sec-fetch-dest` earns no scorer bonus, so
    // this is the case a scorer-only check would get wrong.
    $this->withHeaders(browserHeadersWithUserAgent(chromeUserAgent(120)) + [$header => 'document'])->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class);
})->with(['Sec-Fetch-Site', 'Sec-Fetch-Mode', 'Sec-Fetch-Dest', 'Sec-CH-UA']);

test('it tracks a Firefox user agent that never sends client hints', function (): void {
    Bus::fake();

    // Firefox emits no Sec-CH-UA at all. The check is scoped to Chromium
    // precisely so browsers like this are never touched by it.
    $this->withHeaders(browserHeadersWithUserAgent(
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0'
    ))->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('the version floor is inclusive', function (int $version, bool $tracked): void {
    Bus::fake();

    $this->withHeaders(browserHeadersWithUserAgent(chromeUserAgent($version)))->get('/');

    $tracked
        ? Bus::assertDispatched(HandlePageVisitJob::class)
        : Bus::assertNotDispatched(HandlePageVisitJob::class);
})->with([
    'exactly at the floor' => [100, false],
    'one below the floor' => [99, true],
]);

test('the modern browser version floor is read from config', function (): void {
    Bus::fake();
    config(['ranetrace.website_analytics.bot_detection.modern_browser_min_version' => 999]);

    $this->withHeaders(browserHeadersWithUserAgent(chromeUserAgent(120)))->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('the client hint requirement can be disabled via config', function (): void {
    Bus::fake();
    config(['ranetrace.website_analytics.bot_detection.require_client_hints' => false]);

    $this->withHeaders(browserHeadersWithUserAgent(chromeUserAgent(120)))->get('/');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it drops requests below the configured min_human_score', function (): void {
    Bus::fake();
    config(['ranetrace.website_analytics.min_human_score' => 99]);

    // A legitimate-looking browser request that scores well, but below an
    // extreme threshold, proving the gate is honoured.
    $this->withHeaders(humanBrowserHeaders())->get('/');

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it tracks a request that clears a lowered min_human_score but not the default', function (): void {
    Bus::fake();

    // A user agent without the structure the scorer rewards: browser-shaped
    // enough to clear every other filter, but scoring under the default 70.
    $headers = browserHeadersWithUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) NicheBrowser/3.1');

    $this->withHeaders($headers)->get('/test-page');
    Bus::assertNotDispatched(HandlePageVisitJob::class);

    Cache::flush();
    config(['ranetrace.website_analytics.min_human_score' => 50]);

    $this->withHeaders($headers)->get('/test-page');

    Bus::assertDispatched(HandlePageVisitJob::class, function ($job): bool {
        // Under the default threshold, so only the lowered config can explain
        // this dispatch.
        return $job->getVisitData()['human_probability_score'] < 70;
    });
});

test('a minimum score that is blank or not a number is 70, and one of zero keeps every score', function (mixed $configured, bool $isCaptured): void {
    Bus::fake();
    config(['ranetrace.website_analytics.min_human_score' => $configured]);

    // Scores between 0 and 70, and passes every other filter.
    visitFrom('203.0.113.7', ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) NicheBrowser/3.1']);

    $isCaptured
        ? Bus::assertDispatched(HandlePageVisitJob::class)
        : Bus::assertNotDispatched(HandlePageVisitJob::class);
})->with([
    'blank' => ['', false],
    'null' => [null, false],
    'text' => ['high', false],
    'zero' => ['0', true],
]);

test('a version floor that is blank or not a number is 100, and one of zero asks every Chrome for client hints', function (mixed $configured, bool $isCaptured): void {
    Bus::fake();
    config(['ranetrace.website_analytics.bot_detection.modern_browser_min_version' => $configured]);

    visitFrom('203.0.113.7', ['User-Agent' => chromeUserAgent(100)]);

    Bus::assertNotDispatched(HandlePageVisitJob::class);

    visitFrom('203.0.113.7', ['User-Agent' => chromeUserAgent(99)]);

    $isCaptured
        ? Bus::assertDispatched(HandlePageVisitJob::class)
        : Bus::assertNotDispatched(HandlePageVisitJob::class);
})->with([
    'blank' => ['', true],
    'null' => [null, true],
    'text' => ['recent', true],
    'zero' => ['0', false],
]);

test('it does not track non-GET requests even with human browser headers', function (): void {
    Bus::fake();

    // A real browser form POST: everything except the verb looks human.
    captureThroughMiddleware('/contact', 'POST');

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it does not track requests carrying the X-Livewire header', function (): void {
    Bus::fake();

    // Livewire 4 serves /livewire-{hash}/update, so no excluded_paths entry can
    // match it; the header is the only stable signal.
    $this->withHeaders(humanBrowserHeaders() + ['X-Livewire' => '1'])->get('/');

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it does not track visits to the package dashboard', function (): void {
    // Named here because Testbench builds the HTTP kernel at the first request,
    // which puts the kernel's own `web` group over the one the package added
    // its middleware to.
    $this->configOverrides = ['ranetrace.dashboard.middleware' => ['web', TrackPageVisit::class]];
    $this->reloadApplication();

    Bus::fake();

    // Gate-denied (non-local env) still reaches the middleware, where capture
    // runs before $next(), so a 403 hit must not be counted either.
    $this->withHeaders(humanBrowserHeaders())->get('/ranetrace')->assertForbidden();

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it does not track the dashboard when its path is customized', function (): void {
    $this->configOverrides = [
        'ranetrace.dashboard.path' => 'telemetry',
        'ranetrace.dashboard.middleware' => ['web', TrackPageVisit::class],
    ];
    $this->reloadApplication();

    Bus::fake();
    $this->app['env'] = 'local';

    $this->withHeaders(humanBrowserHeaders())->get('/telemetry')->assertOk();

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('it skips the configured dashboard prefix even when no ranetrace route matched', function (): void {
    Bus::fake();

    // Point the dashboard at a path served by an ordinary app route: the
    // secondary path check must still skip it.
    config(['ranetrace.dashboard.path' => 'panel']);

    captureThroughMiddleware('/panel');
    captureThroughMiddleware('/panel/checks');

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('the dashboard path check only applies on the configured dashboard domain', function (): void {
    Bus::fake();

    // With a dedicated dashboard domain, the same path on the app's own domain
    // is a legitimate page and must still be tracked.
    config([
        'ranetrace.dashboard.path' => 'panel',
        'ranetrace.dashboard.domain' => 'telemetry.example.com',
    ]);

    captureThroughMiddleware('/panel');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('it does not track health check or framework machine paths', function (string $path): void {
    Bus::fake();

    captureThroughMiddleware($path);

    Bus::assertNotDispatched(HandlePageVisitJob::class);
})->with([
    'health check' => '/up',
    'sanctum csrf cookie' => '/sanctum/csrf-cookie',
    'ignition' => '/_ignition/health-check',
]);

test('a page outside the machine paths is tracked', function (): void {
    Bus::fake();

    captureThroughMiddleware('/some-marketing-page');

    Bus::assertDispatched(HandlePageVisitJob::class);
});

test('with the beacon on, the visit is delayed and carries the view token unverified', function (): void {
    Bus::fake();
    $this->travelTo(Carbon::create(2026, 1, 1, 10, 0, 0));

    config([
        // A connection that honours a delay. Testbench defaults to `sync`,
        // which cannot hold the visit and so gets no token at all.
        'queue.default' => 'database',
        'ranetrace.website_analytics.queue' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
        'ranetrace.website_analytics.beacon.wait_seconds' => 15,
    ]);

    // The page echoes the attribute the directive reads, so the assertion below
    // can prove the token on the page is the token the job waits on.
    Route::get('/beacon-probe', fn () => response(
        (string) request()->attributes->get('ranetrace_view_token')
    ))->middleware(['web', TrackPageVisit::class]);

    $response = $this->withHeaders(humanBrowserHeaders())->get('/beacon-probe');

    $response->assertOk();
    expect(Str::isUuid($response->getContent()))->toBeTrue();

    Bus::assertDispatched(HandlePageVisitJob::class, function ($job) use ($response): bool {
        $data = $job->getVisitData();

        return $data['verified_human'] === false
            && ($data['view_token'] ?? null) === $response->getContent()
            // The wait window is what gives the browser time to answer; without
            // the delay the job would always read an absent mark.
            && $job->delay->equalTo(now()->addSeconds(15))
            // The job learns when the hold ends, so it can tell a run the
            // connection did not delay from a beacon that never came.
            && ($data['held_until'] ?? null) === now()->addSeconds(15)->getTimestamp();
    });

    $this->travelBack();
});

test('a wait that is blank or not a number holds the visit for 15 seconds, and one of zero does not hold it', function (mixed $configured, int $seconds): void {
    Bus::fake();
    $this->freezeTime();
    config([
        'queue.default' => 'database',
        'ranetrace.website_analytics.beacon.enabled' => true,
        'ranetrace.website_analytics.beacon.wait_seconds' => $configured,
    ]);

    visitFrom('203.0.113.7');

    Bus::assertDispatched(HandlePageVisitJob::class, fn (HandlePageVisitJob $job): bool => $job->delay->equalTo(now()->addSeconds($seconds))
        && $job->getVisitData()['held_until'] === now()->addSeconds($seconds)->getTimestamp());
})->with([
    'blank' => ['', 15],
    'null' => [null, 15],
    'text' => ['short', 15],
    'a numeric string' => ['20', 20],
    'zero' => ['0', 0],
]);

test('with the beacon off, the visit is dispatched without delay and carries no flag', function (): void {
    Bus::fake();

    config(['ranetrace.website_analytics.beacon.enabled' => false]);

    $this->withHeaders(humanBrowserHeaders())->get('/test-page');

    Bus::assertDispatched(HandlePageVisitJob::class, function ($job): bool {
        $data = $job->getVisitData();

        // No beacon means nothing verified either way, so the visit says
        // nothing about it rather than claiming a false.
        return ! array_key_exists('verified_human', $data)
            && ! array_key_exists('view_token', $data)
            && $job->delay === null;
    });
});

test('a sync visit carries no beacon token even with the beacon on', function (): void {
    Bus::fake();

    config([
        'ranetrace.website_analytics.beacon.enabled' => true,
        'ranetrace.website_analytics.queue' => false,
    ]);

    Route::get('/beacon-sync-probe', fn () => response(
        (string) request()->attributes->get('ranetrace_view_token')
    ))->middleware(['web', TrackPageVisit::class]);

    $response = $this->withHeaders(humanBrowserHeaders())->get('/beacon-sync-probe');

    // A sync send runs before the response leaves the server, so there is no
    // beacon to wait for and nothing for the page to carry.
    expect($response->getContent())->toBe('');

    Bus::assertDispatchedSync(HandlePageVisitJob::class, function ($job): bool {
        $data = $job->getVisitData();

        return ! array_key_exists('verified_human', $data)
            && ! array_key_exists('view_token', $data);
    });
});

test('a visit on a connection that runs jobs at once carries no flag and no token even with the beacon on', function (string $driver): void {
    Bus::fake();

    config([
        'queue.connections.immediate' => ['driver' => $driver],
        'queue.default' => 'immediate',
        'ranetrace.website_analytics.queue' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    Route::get('/beacon-immediate-probe', fn () => response(
        (string) request()->attributes->get('ranetrace_view_token')
    ))->middleware(['web', TrackPageVisit::class]);

    $response = $this->withHeaders(humanBrowserHeaders())->get('/beacon-immediate-probe');

    // Such a connection ignores the delay and runs the job before any beacon
    // can arrive, so a token would only ever produce `verified_human: false`.
    expect($response->getContent())->toBe('');

    Bus::assertDispatched(HandlePageVisitJob::class, function ($job): bool {
        $data = $job->getVisitData();

        return ! array_key_exists('verified_human', $data)
            && ! array_key_exists('view_token', $data)
            && $job->delay === null;
    });
})->with([
    'sync' => 'sync',
    // Both extend SyncQueue and inherit the later() that drops the delay.
    'deferred' => 'deferred',
    'background' => 'background',
]);

test('a queue route to a connection that runs jobs at once wins over a delaying default', function (): void {
    Bus::fake();

    config([
        'queue.default' => 'database',
        'queue.connections.immediate' => ['driver' => 'sync'],
        'ranetrace.website_analytics.queue' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    // The bus sends the job where the host routed it, not to the default, so
    // judging the default alone would hand out a token that can never verify.
    app('queue.routes')->set(HandlePageVisitJob::class, connection: 'immediate');

    Route::get('/beacon-routed-probe', fn () => response(
        (string) request()->attributes->get('ranetrace_view_token')
    ))->middleware(['web', TrackPageVisit::class]);

    $response = $this->withHeaders(humanBrowserHeaders())->get('/beacon-routed-probe');

    expect($response->getContent())->toBe('');

    Bus::assertDispatched(HandlePageVisitJob::class, function ($job): bool {
        $data = $job->getVisitData();

        return ! array_key_exists('verified_human', $data)
            && ! array_key_exists('view_token', $data)
            && $job->delay === null;
    });
})->skip(
    fn (): bool => ! app()->bound('queue.routes'),
    'Queue routes arrived in Laravel 13, so on Laravel 12 no host can route the job away from the default.',
);

test('a visit is sent at once and unflagged when the route its beacon posts to is not registered', function (): void {
    // A route cache built before analytics was switched on lists no such
    // route, and the page then carries no beacon to wait for.
    $this->configOverrides = ['ranetrace.website_analytics.enabled' => false];
    $this->reloadApplication();
    Bus::fake();
    config([
        'queue.default' => 'database',
        'ranetrace.website_analytics.enabled' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);
    Route::get('/beacon-routeless-probe', fn () => response(
        (string) request()->attributes->get('ranetrace_view_token')
    ))->middleware(['web', TrackPageVisit::class]);

    $response = $this->withHeaders(humanBrowserHeaders())->get('/beacon-routeless-probe');

    expect($response->assertOk()->getContent())->toBe('');

    Bus::assertDispatched(HandlePageVisitJob::class, function (HandlePageVisitJob $job): bool {
        $data = $job->getVisitData();

        return ! array_key_exists('verified_human', $data)
            && ! array_key_exists('view_token', $data)
            && ! array_key_exists('held_until', $data)
            && $job->delay === null;
    });
});

test('a failover connection that falls through to a target running jobs at once ships no flag', function (): void {
    // Laravel's stock failover is `database` then `deferred`. Here the first
    // target is down for real (the test database has no jobs table) and the
    // second runs the job at once, which a delay check made before the
    // dispatch cannot foresee: the connection resolves to FailoverQueue.
    config([
        'queue.connections.failing_over' => ['driver' => 'failover', 'connections' => ['database', 'sync']],
        'queue.default' => 'failing_over',
        'ranetrace.website_analytics.queue' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    $this->withHeaders(humanBrowserHeaders())->get('/test-page')->assertOk();

    $buffered = (new Ranetrace\Laravel\Services\RanetraceBatchBuffer)->getItems('page_visits', 10);

    // Sent, and unknown rather than false: no beacon has had time to answer.
    expect($buffered)->toHaveCount(1)
        ->and($buffered[0]['data'])->not->toHaveKey('verified_human')
        ->and($buffered[0]['data'])->not->toHaveKey('view_token')
        ->and($buffered[0]['data'])->not->toHaveKey('held_until');
});

test('a throttled repeat visit gets no token, because there is no visit to verify', function (): void {
    Bus::fake();

    config([
        'queue.default' => 'database',
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    Route::get('/beacon-throttle-probe', fn () => response(
        (string) request()->attributes->get('ranetrace_view_token')
    ))->middleware(['web', TrackPageVisit::class]);

    $first = $this->withHeaders(humanBrowserHeaders())->get('/beacon-throttle-probe');
    $second = $this->withHeaders(humanBrowserHeaders())->get('/beacon-throttle-probe');

    expect(Str::isUuid($first->getContent()))->toBeTrue()
        ->and($second->getContent())->toBe('');

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 1);
});

/**
 * A Chrome user agent of the given major version.
 */
function chromeUserAgent(int $majorVersion): string
{
    return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) '
        ."Chrome/{$majorVersion}.0.0.0 Safari/537.36";
}

/**
 * A Chromium-based Edge user agent of the given major version. Real Edge reports
 * `Chrome/` as well as `Edg/`, which is why the check matches either token.
 */
function edgeUserAgent(int $majorVersion): string
{
    return chromeUserAgent($majorVersion)." Edg/{$majorVersion}.0.0.0";
}

test('a visit from a data center address is not captured, and one from just outside its range is', function (string $address, bool $isCaptured): void {
    Bus::fake();
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24'], ['2001:db8:1::/48']));

    visitFrom($address);

    $isCaptured
        ? Bus::assertDispatched(HandlePageVisitJob::class)
        : Bus::assertNotDispatched(HandlePageVisitJob::class);
})->with([
    'an IPv4 address inside the range' => ['203.0.113.10', false],
    'the IPv4 address after the range' => ['203.0.114.0', true],
    'an IPv6 address inside the range' => ['2001:db8:1::5', false],
]);

test('with the data center filter off a visit from a data center address is captured, and no proxy warning is written', function (): void {
    Bus::fake();
    config(['ranetrace.website_analytics.bot_detection.exclude_data_center_ips' => false]);
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24']));

    visitFrom('203.0.113.10');
    visitFrom('203.0.113.11', ['X-Forwarded-For' => '198.51.100.7']);

    Bus::assertDispatchedTimes(HandlePageVisitJob::class, 2);
    expect(internalLogText())->not->toContain('without coming from a trusted proxy');
});

test('before any download a visit from an address in the bundled snapshot is not captured', function (): void {
    Bus::fake();

    visitFrom(TENCENT_CLOUD_ADDRESS);

    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('a visit checked against the data center list carries the address in no field', function (): void {
    Bus::fake();

    visitFrom('198.51.100.7');

    Bus::assertDispatched(HandlePageVisitJob::class, function (HandlePageVisitJob $job): bool {
        expect(json_encode($job->getVisitData()))->not->toContain('198.51.100.7');

        return true;
    });
});

test('the data center list is not read for a request an earlier filter already dropped', function (): void {
    Bus::fake();
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24']));

    config(['ranetrace.website_analytics.min_human_score' => 0]);
    visitFrom('203.0.113.10', ['Accept' => '*/*']);

    expect(is_file(localDataCenterCopyPath()))->toBeFalse();

    // The minimum score is the filter right before the data center check.
    config(['ranetrace.website_analytics.min_human_score' => 101]);
    visitFrom('203.0.113.10');

    expect(is_file(localDataCenterCopyPath()))->toBeFalse();

    config(['ranetrace.website_analytics.min_human_score' => 0]);

    visitFrom('203.0.113.10');

    expect(is_file(localDataCenterCopyPath()))->toBeTrue();
    Bus::assertNotDispatched(HandlePageVisitJob::class);
});

test('behind a proxy the application does not trust a visit from a listed address is counted', function (string $header, string $value): void {
    Bus::fake();
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24']));

    visitFrom('203.0.113.10', [$header => $value]);

    Bus::assertDispatched(HandlePageVisitJob::class);
})->with([
    'X-Forwarded-For' => ['X-Forwarded-For', '198.51.100.7'],
    'Forwarded' => ['Forwarded', 'for=198.51.100.7'],
    'X-Real-IP' => ['X-Real-IP', '198.51.100.7'],
]);

test('through a trusted proxy the forwarded visitor address decides, whatever the proxy\'s own address', function (string $proxy, string $visitor, bool $isCaptured): void {
    Bus::fake();
    TrustProxies::at([$proxy]);
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24']));

    visitFrom($proxy, ['X-Forwarded-For' => $visitor]);

    $isCaptured
        ? Bus::assertDispatched(HandlePageVisitJob::class)
        : Bus::assertNotDispatched(HandlePageVisitJob::class);
})->with([
    'a listed visitor behind a proxy that is not listed' => ['10.0.0.1', '203.0.113.10', false],
    'a visitor who is not listed behind a listed proxy' => ['203.0.113.1', '198.51.100.7', true],
]);

test('through a trusted proxy that forwards a second address the application does not trust, a visit is left out only when both are listed', function (string $forwarded, bool $isCaptured, bool $isWarned): void {
    Bus::fake();
    TrustProxies::at(['10.0.0.1']);
    DataCenterRanges::store(dataCenterRangeList(['192.0.2.0/24', '203.0.113.0/24']));

    visitFrom('10.0.0.1', ['X-Forwarded-For' => $forwarded]);

    $isCaptured
        ? Bus::assertDispatched(HandlePageVisitJob::class)
        : Bus::assertNotDispatched(HandlePageVisitJob::class);

    expect(mb_substr_count(internalLogText(), 'the nearest is in a data center while another is not'))->toBe($isWarned ? 1 : 0);
})->with([
    'a visitor who is not listed, then a listed load balancer' => ['198.51.100.7, 203.0.113.1', true, true],
    'a listed visitor, then a listed load balancer' => ['192.0.2.9, 203.0.113.1', false, false],
    'a listed visitor, then a proxy that is not listed' => ['192.0.2.9, 198.51.100.1', true, false],
]);

test('the warning about a listed address that may be a proxy is written at most once an hour', function (): void {
    $this->freezeTime();
    Bus::fake();
    TrustProxies::at(['10.0.0.1']);
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24']));
    $warnings = static fn (): int => mb_substr_count(internalLogText(), 'the nearest is in a data center while another is not');

    foreach (['198.51.100.7', '198.51.100.8'] as $visitor) {
        visitFrom('10.0.0.1', ['X-Forwarded-For' => "{$visitor}, 203.0.113.1"]);
    }

    expect($warnings())->toBe(1);

    $this->travel(3600)->seconds();

    visitFrom('10.0.0.1', ['X-Forwarded-For' => '198.51.100.9, 203.0.113.1']);

    expect($warnings())->toBe(2);
});

test('the untrusted proxy warning is written at most once an hour', function (): void {
    $this->freezeTime();
    Bus::fake();
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24']));
    $warnings = static fn (): int => mb_substr_count(internalLogText(), 'without coming from a trusted proxy');

    foreach (['203.0.113.10', '203.0.113.11'] as $address) {
        visitFrom($address, ['X-Forwarded-For' => '198.51.100.7']);
    }

    expect($warnings())->toBe(1);

    $this->travel(3600)->seconds();

    visitFrom('203.0.113.12', ['X-Forwarded-For' => '198.51.100.7']);

    expect($warnings())->toBe(2);
});

/**
 * Run one request straight through the middleware. Used where the assertion is
 * about a path or verb the test application has no route for: an unmatched
 * route never reaches group middleware, which would make the test vacuous.
 */
function captureThroughMiddleware(string $uri, string $method = 'GET'): void
{
    $request = Illuminate\Http\Request::create($uri, $method);

    foreach (humanBrowserHeaders() as $name => $value) {
        $request->headers->set($name, $value);
    }

    (new TrackPageVisit)->handle(
        $request,
        fn (): Illuminate\Http\Response => response('OK')
    );
}

/**
 * Keep every score, so that a request can only be refused by the check a test
 * is about. The score takes points off for the same signals, and would refuse
 * the request when that check is gone.
 */
function letEveryScoreThrough(): void
{
    config(['ranetrace.website_analytics.min_human_score' => 0]);
}

/**
 * Request the home page from $address with a real browser's headers, the
 * given ones added or replaced, and check that the page still answers.
 *
 * @param  array<string, string>  $headers
 */
function visitFrom(string $address, array $headers = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $address])
        ->withHeaders([...humanBrowserHeaders(), ...$headers])
        ->get('/')
        ->assertOk();
}

/**
 * A valid RequestFilter whose shouldSkip() always throws, used to prove the
 * middleware's failure isolation (a fault mid-capture must not 500 the request).
 */
class ThrowingRequestFilterFixture implements Ranetrace\Laravel\Analytics\Contracts\RequestFilter
{
    public function shouldSkip(Illuminate\Http\Request $request): bool
    {
        throw new RuntimeException('request_filter exploded mid-capture');
    }
}
