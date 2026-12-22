<?php

declare(strict_types=1);

use Ranetrace\Laravel\Analytics\HumanProbabilityScorer;
use Ranetrace\Laravel\Support\Core;

test('it scores typical browser request as human', function (): void {
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
    $request->headers->set('Accept', 'text/html,application/xhtml+xml');
    $request->headers->set('Accept-Language', 'en-US,en;q=0.9');
    $request->headers->set('Accept-Encoding', 'gzip, deflate, br');
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    expect($result)->toHaveKeys(['score', 'classification', 'reasons']);
    expect($result['score'])->toBeGreaterThanOrEqual(50);
    expect($result['classification'])->toBeIn(['likely_human', 'possibly_human']);
});

test('it scores suspicious user agents as bot', function (): void {
    $suspiciousAgents = [
        'curl/7.68.0',
        'python-requests/2.25.1',
        'Postman Runtime/7.26.8',
        'bot/1.0',
        'crawler',
    ];

    foreach ($suspiciousAgents as $agent) {
        $request = Illuminate\Http\Request::create('/', 'GET');
        $request->headers->set('User-Agent', $agent);
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        $result = HumanProbabilityScorer::score($request);

        expect($result['score'])->toBeLessThan(50);
    }
});

test('it does not take a Cubot phone for a bot, and still takes a bot that names one', function (): void {
    $cubotPhone = 'Mozilla/5.0 (Linux; Android 13; CUBOT P80) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Mobile Safari/537.36';
    $reasonsFor = static function (string $userAgent): array {
        $request = Illuminate\Http\Request::create('/', 'GET');
        $request->headers->set('User-Agent', $userAgent);
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        return HumanProbabilityScorer::score($request)['reasons'];
    };

    expect($reasonsFor($cubotPhone))->not->toContain('User agent contains suspicious term: bot')
        ->and($reasonsFor($cubotPhone.' (compatible; ExampleBot/1.0)'))->toContain('User agent contains suspicious term: bot');
});

test('a browser on a less common platform scores what the same browser scores on a common one', function (string $userAgent, string $commonUserAgent, array $headers): void {
    $scoreOf = static function (string $userAgent) use ($headers): int {
        $request = Illuminate\Http\Request::create('/', 'GET');
        $request->headers->replace(['User-Agent' => $userAgent, 'Accept-Language' => 'nl-NL,nl;q=0.9', ...$headers]);

        return HumanProbabilityScorer::score($request)['score'];
    };

    expect($scoreOf($userAgent))->toBe($scoreOf($commonUserAgent))->toBeGreaterThanOrEqual(70);
})->with([
    'Chrome on ChromeOS' => [
        'Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
        fn (): array => chromePageHeaders(),
    ],
    'Firefox on FreeBSD' => [
        'Mozilla/5.0 (X11; FreeBSD amd64; rv:128.0) Gecko/20100101 Firefox/128.0',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0',
        fn (): array => firefoxAndSafariPageHeaders(),
    ],
    'Firefox on OpenBSD' => [
        'Mozilla/5.0 (X11; OpenBSD amd64; rv:128.0) Gecko/20100101 Firefox/128.0',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0',
        fn (): array => firefoxAndSafariPageHeaders(),
    ],
    'the browser inside an iPhone app' => [
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22B83 Instagram 357.0.0.30.107 (iPhone15,2; iOS 18_1; nl_NL; nl; scale=3.00; 1179x2556; 662354125)',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
        fn (): array => firefoxAndSafariPageHeaders(),
    ],
    'the browser inside an iPhone app, on an iOS that sends no Sec-Fetch headers' => [
        'Mozilla/5.0 (iPhone; CPU iPhone OS 15_8 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 15_8 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/15.6 Mobile/15E148 Safari/604.1',
        fn (): array => array_diff_key(firefoxAndSafariPageHeaders(), array_flip(['Sec-Fetch-Site', 'Sec-Fetch-Mode', 'Sec-Fetch-Dest'])),
    ],
    'the browser inside an iPad app, which calls itself a Mac' => [
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko)',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
        fn (): array => firefoxAndSafariPageHeaders(),
    ],
    'the browser inside an iPad app that adds its own name' => [
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22B83 Pinterest/13.2',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
        fn (): array => firefoxAndSafariPageHeaders(),
    ],
]);

test('a Mac without a browser engine behind it still scores below a browser', function (string $userAgent): void {
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->replace(['User-Agent' => $userAgent, 'Accept-Language' => 'nl-NL,nl;q=0.9', ...firefoxAndSafariPageHeaders()]);

    expect(HumanProbabilityScorer::score($request)['score'])->toBeLessThan(70);
})->with([
    'no engine' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
    'an engine without the rest' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15',
]);

test('a page opened through wire:navigate scores what the same request with an HTML Accept header scores', function (): void {
    $scoreOf = static function (array $headers): array {
        $request = Illuminate\Http\Request::create('/', 'GET');
        $request->headers->replace([...humanBrowserHeaders(), ...$headers]);

        return HumanProbabilityScorer::score($request);
    };

    $page = $scoreOf([]);

    expect($scoreOf(['Accept' => '*/*', 'X-Livewire-Navigate' => '1']))->toBe($page)
        ->and($scoreOf(['X-Livewire-Navigate' => '1']))->toBe($page)
        ->and($scoreOf(['Accept' => '*/*'])['score'])->toBe($page['score'] - 15);
});

test('it penalizes missing user agent', function (): void {
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->remove('User-Agent');
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    expect($result['score'])->toBeLessThan(50);
    expect($result['reasons'])->toContain('Missing user agent');
});

test('it rewards valid referrer', function (): void {
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/91.0');
    $request->headers->set('Referer', 'https://google.com');
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    expect($result['reasons'])->toContain('Request includes a referrer');
});

test('it rewards common browser headers', function (): void {
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0');
    $request->headers->set('Accept', 'text/html');
    $request->headers->set('Accept-Language', 'en-US');
    $request->headers->set('Accept-Encoding', 'gzip');
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    expect($result['reasons'])->toContain('Request contains typical browser headers');
});

test('it rewards cookies', function (): void {
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0');
    $request->headers->set('Cookie', 'session=abc123');
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    expect($result['reasons'])->toContain('Request includes cookies');
});

test('it rewards User-Agent Client Hints', function (): void {
    $withoutHints = Illuminate\Http\Request::create('/', 'GET');
    $withoutHints->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0');
    $withoutHints->server->set('REMOTE_ADDR', '127.0.0.1');

    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0');
    $request->headers->set('Sec-CH-UA', '"Chromium";v="120", "Google Chrome";v="120"');
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    expect($result['reasons'])->toContain('User-Agent Client Hints (Sec-CH-UA) present');

    // The reward has to move the number too: the middleware gates on the score,
    // not on the reason list.
    expect($result['score'])->toBeGreaterThan(HumanProbabilityScorer::score($withoutHints)['score']);
});

test('score is always between 0 and 100', function (): void {
    $userAgents = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/91.0',
        'curl/7.68.0',
        'bot crawler spider',
        '',
        str_repeat('a', 1000),
    ];

    foreach ($userAgents as $ua) {
        $request = Illuminate\Http\Request::create('/', 'GET');
        if ($ua) {
            $request->headers->set('User-Agent', $ua);
        }
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        $result = HumanProbabilityScorer::score($request);

        expect($result['score'])->toBeGreaterThanOrEqual(0);
        expect($result['score'])->toBeLessThanOrEqual(100);
    }
});

test('it classifies scores correctly', function (): void {
    // This test indirectly verifies classification by checking score ranges
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/91.0');
    $request->headers->set('Accept', 'text/html');
    $request->headers->set('Accept-Language', 'en');
    $request->headers->set('Accept-Encoding', 'gzip');
    $request->headers->set('Cookie', 'test=1');
    $request->headers->set('Referer', 'https://google.com');
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    // With all positive signals, should be likely_human
    expect($result['classification'])->toBe('likely_human');
});

test('it penalizes very short user agents', function (): void {
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'abc'); // Very short
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    expect($result['reasons'])->toContain('User agent suspiciously short');
});

test('it penalizes very long user agents', function (): void {
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', str_repeat('a', 600));
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $result = HumanProbabilityScorer::score($request);

    expect($result['reasons'])->toContain('User agent suspiciously long');
});

test('it never writes to the host session', function (): void {
    $session = new Illuminate\Session\Store('test', new Illuminate\Session\ArraySessionHandler(120));

    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->setLaravelSession($session);
    $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/91.0');
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    HumanProbabilityScorer::score($request);

    expect($session->all())->toBe([]);
});

/*
 * The request-frequency penalty is meant for more than 10 requests from one IP
 * within one minute. A counter given a fresh one-minute expiry on every request
 * only resets after a full quiet minute: an IP that keeps coming back at least
 * once a minute would take the penalty on every request after its eleventh,
 * which drops real visitors on a shared IP.
 */

/**
 * Score one request from the given IP and say whether it took the penalty.
 */
function tookFrequencyPenalty(string $ip): bool
{
    $request = Illuminate\Http\Request::create('/', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
    $request->server->set('REMOTE_ADDR', $ip);

    return in_array('High request frequency detected', HumanProbabilityScorer::score($request)['reasons'], true);
}

test('an IP that keeps returning within a minute is not penalised once its window has passed', function (): void {
    Illuminate\Support\Facades\Cache::flush();
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 1, 1, 10, 0, 0));

    // Thirty requests ten seconds apart: each within a minute of the previous,
    // never more than six inside any one minute.
    $penalised = [];

    for ($request = 1; $request <= 30; $request++) {
        if (tookFrequencyPenalty('198.51.100.20')) {
            $penalised[] = $request;
        }

        $this->travel(10)->seconds();
    }

    expect($penalised)->toBe([]);

    $this->travelBack();
});

test('more than eleven requests inside one minute are still penalised from the twelfth', function (): void {
    Illuminate\Support\Facades\Cache::flush();
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 1, 1, 10, 0, 0));

    $penalised = [];

    for ($request = 1; $request <= 13; $request++) {
        if (tookFrequencyPenalty('198.51.100.21')) {
            $penalised[] = $request;
        }

        $this->travel(2)->seconds();
    }

    expect($penalised)->toBe([12, 13]);

    // The window is fixed from its first request, so the next one opens fresh.
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 1, 1, 10, 1, 1));

    expect(tookFrequencyPenalty('198.51.100.21'))->toBeFalse();

    $this->travelBack();
});

test('a counter that lost its expiry is given one back rather than counting forever', function (): void {
    Illuminate\Support\Facades\Cache::flush();
    $this->travelTo(Illuminate\Support\Carbon::create(2026, 1, 1, 10, 0, 0));

    // What an increment leaves behind when the window expired between the
    // add() and the increment(): the stores recreate the key with no expiry.
    $store = Illuminate\Support\Facades\Cache::store(config('ranetrace.batch.cache_driver'));
    $counter = 'ranetrace:request_frequency:'.Core::fingerprints()->hash('198.51.100.22');
    $store->forget($counter);
    $store->increment($counter, 0);

    tookFrequencyPenalty('198.51.100.22');

    $this->travel(61)->seconds();

    expect($store->has($counter))->toBeFalse();

    $this->travelBack();
});

/**
 * What Chrome sends when a page is typed into the address bar, besides its
 * user agent and language.
 *
 * @return array<string, string>
 */
function chromePageHeaders(): array
{
    return [
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
        'Accept-Encoding' => 'gzip, deflate, br, zstd',
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Dest' => 'document',
        'Sec-CH-UA' => '"Chromium";v="140", "Not=A?Brand";v="24", "Google Chrome";v="140"',
    ];
}

/**
 * The same for Firefox and for WebKit, the engine of Safari and of the
 * browsers inside iPhone apps. Neither sends client hints.
 *
 * @return array<string, string>
 */
function firefoxAndSafariPageHeaders(): array
{
    return [
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Encoding' => 'gzip, deflate, br, zstd',
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Dest' => 'document',
    ];
}
