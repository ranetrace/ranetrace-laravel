<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Psr\Log\LoggerInterface;
use Ranetrace\Php\JavaScript\CaptureScript;

beforeEach(function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => true,
    ]);
});

/**
 * What a rendered capture script is recognised by.
 *
 * `ranetrace/ranetrace-php` ships the script minified, so every comment and every
 * local name in it is gone: the marker has to be something minification keeps.
 * This is the public API the script hangs on `window`, which is a property path
 * rather than a local name, is unique to this script, and reads the same in the
 * minified and the unminified spelling.
 */
function captureScriptMarker(): string
{
    return 'window.Ranetrace.captureError';
}

/**
 * The runtime config object the rendered snippet carries.
 *
 * The variable the config is assigned to is a one-letter name in the minified
 * script, and a different esbuild version may spell it differently, so the
 * literal is located by the script around it instead: a probe render gives the
 * exact prefix and suffix the substitution sits between, whatever the minifier
 * called things.
 *
 * @return array<string, mixed>
 */
function renderedTrackerConfig(string $html): array
{
    [$before, $after] = explode(
        '{"ranetraceProbe":true}',
        CaptureScript::withConfig(['ranetraceProbe' => true]),
        2,
    );

    $start = mb_strpos($html, $before);

    expect($start)->not->toBeFalse('the rendered output does not carry the capture script');

    $start += mb_strlen($before);
    $end = mb_strpos($html, $after, $start);

    expect($end)->not->toBeFalse('the capture script is truncated after the config literal');

    return json_decode(mb_substr($html, $start, $end - $start), true, 512, JSON_THROW_ON_ERROR);
}

test('error tracker view renders to valid output', function (): void {
    // `view(...)` alone does not compile the Blade template;
    // only render() does. A directive/PHP syntax error in the view (e.g. the
    // un-compiled `<script@if` nonce conditional) surfaces here as a
    // ViewException and would 500 every host page using the snippet.
    $html = view('ranetrace::error-tracker')->render();

    expect($html)
        ->toContain(captureScriptMarker())
        // Both capture listeners are registered. The event names are string
        // literals and the method is a property on `window`, so these read the
        // same minified and unminified; the quoting around them does not.
        ->toContain('window.addEventListener(')
        ->toContain('unhandledrejection')
        ->not->toContain('@if')
        ->not->toContain('@endif');
});

/**
 * The script itself lives once, in `ranetrace/ranetrace-php`. This view is a
 * wrapper: if its logic ever comes back inline, the two copies drift again and
 * the relays start validating different payloads. The source file, not the
 * rendered output, is what this asserts on.
 */
test('the view carries no copy of the capture script', function (string $marker): void {
    $source = (string) file_get_contents(__DIR__.'/../../resources/views/error-tracker.blade.php');

    expect($source)->not->toContain($marker);
})->with([
    'addEventListener(',
    'KEEPALIVE_SIZE_LIMIT',
    'function sendError(',
    'window.Ranetrace',
]);

test('the view pulls the script from the shared php sdk', function (): void {
    $source = (string) file_get_contents(__DIR__.'/../../resources/views/error-tracker.blade.php');

    expect($source)->toContain('\Ranetrace\Php\JavaScript\CaptureScript::withConfig(');
});

test('the config block carries the laravel route and configured values', function (): void {
    config([
        'ranetrace.javascript_errors.sample_rate' => 0.25,
        'ranetrace.javascript_errors.capture_console_errors' => true,
        'ranetrace.javascript_errors.max_breadcrumbs' => 5,
        'ranetrace.javascript_errors.ignored_errors' => ['Only this one'],
    ]);

    expect(renderedTrackerConfig(view('ranetrace::error-tracker')->render()))
        ->toMatchArray([
            'endpoint' => route('ranetrace.javascript-errors.store'),
            'enabled' => true,
            'sampleRate' => 0.25,
            'captureConsoleErrors' => true,
            'maxBreadcrumbs' => 5,
            'ignoredErrors' => ['Only this one'],
        ]);
});

/**
 * `RANETRACE_JAVASCRIPT_ERRORS_SAMPLE_RATE=` left empty arrives as an empty
 * string. Cast to a float it is zero, and the script then sends nothing while
 * the route, which reads the same value, would take every report.
 */
test('the script is handed the sample rate as the core\'s SampleRate reads it', function (mixed $configured, float $rate): void {
    config(['ranetrace.javascript_errors.sample_rate' => $configured]);

    expect(renderedTrackerConfig(view('ranetrace::error-tracker')->render())['sampleRate'])->toBe($rate);
})->with([
    'an empty string' => ['', 1.0],
    'null' => [null, 1.0],
    'a word' => ['half', 1.0],
    'a numeric string' => ['0.25', 0.25],
    'zero, the off switch' => [0, 0.0],
    'below zero' => [-1, 0.0],
    'above one' => [3, 1.0],
]);

/**
 * `RANETRACE_JAVASCRIPT_ERRORS_MAX_BREADCRUMBS=` left empty arrives as an
 * empty string. Cast to an int it is zero, and the script then keeps no
 * breadcrumbs while the route, which reads the same value, keeps twenty.
 */
test('the script is handed the breadcrumb count as the core\'s MaxBreadcrumbs reads it', function (mixed $configured, int $count): void {
    config(['ranetrace.javascript_errors.max_breadcrumbs' => $configured]);

    expect(renderedTrackerConfig(view('ranetrace::error-tracker')->render())['maxBreadcrumbs'])->toBe($count);
})->with([
    'an empty string' => ['', 20],
    'null' => [null, 20],
    'a word' => ['many', 20],
    'a numeric string' => ['5', 5],
    'a number' => [8, 8],
]);

/**
 * In the browser an empty pattern is found in every message, which silences
 * every error, and an entry that is not a string throws inside the script. A
 * value that is not a list is a mistake rather than a wish to ignore nothing,
 * which only an empty list says. The view hands the value over as
 * configured, for the core to read the way the route does: a cast there
 * would turn `false` into `[false]`, and so into no patterns at all.
 */
test('the script is handed the ignore list as the route reads it', function (mixed $configured, array $patterns): void {
    config(['ranetrace.javascript_errors.ignored_errors' => $configured]);

    expect(renderedTrackerConfig(view('ranetrace::error-tracker')->render())['ignoredErrors'])->toBe($patterns);
})->with([
    'entries that are no pattern' => [['', null, 404, ['nested'], 'Only this one'], ['Only this one']],
    'false' => [false, Ranetrace\Php\Config::DEFAULT_IGNORED_JAVASCRIPT_ERRORS],
    'a number' => [5, Ranetrace\Php\Config::DEFAULT_IGNORED_JAVASCRIPT_ERRORS],
    'null' => [null, Ranetrace\Php\Config::DEFAULT_IGNORED_JAVASCRIPT_ERRORS],
    'a string' => ['ResizeObserver', Ranetrace\Php\Config::DEFAULT_IGNORED_JAVASCRIPT_ERRORS],
    'an empty list, which ignores nothing' => [[], []],
]);

test('the config block defaults to the ignore list shared with ranetrace-php', function (): void {
    $config = renderedTrackerConfig(view('ranetrace::error-tracker')->render());

    expect($config['ignoredErrors'])
        ->toBe(Ranetrace\Php\Config::DEFAULT_IGNORED_JAVASCRIPT_ERRORS)
        ->and($config['sampleRate'])->toBe(1.0)
        ->and($config['captureConsoleErrors'])->toBeFalse()
        ->and($config['maxBreadcrumbs'])->toBe(20);
});

/**
 * This relay sits behind the `web` group's CSRF middleware, so the snippet has to
 * hand the script a token: without it every captured error is rejected with a 419.
 */
test('the snippet carries the csrf token and the script sends it as a header', function (): void {
    session()->put('_token', 'test-csrf-token');

    $html = view('ranetrace::error-tracker')->render();

    // The header name is a string literal, so it survives minification; the
    // `requestHeaders[...] = config.csrfToken` line around it does not, both
    // names being locals the minifier renames.
    expect(renderedTrackerConfig($html)['csrfToken'])->toBe('test-csrf-token')
        ->and($html)->toContain('X-CSRF-TOKEN');
});

test('ranetraceErrorTracking directive renders the snippet into a host page', function (): void {
    $html = Blade::render('<html><head>@ranetraceErrorTracking</head><body></body></html>');

    expect($html)
        ->toContain(captureScriptMarker())
        ->toContain('<script');
});

test('error tracker view renders nothing when feature is disabled', function (): void {
    config(['ranetrace.javascript_errors.enabled' => false]);

    expect(mb_trim(view('ranetrace::error-tracker')->render()))->toBe('');
});

test('error tracker script tag includes nonce when a CSP nonce is set', function (): void {
    Vite::useCspNonce('test-nonce-value');

    $html = view('ranetrace::error-tracker')->render();

    expect($html)->toContain('nonce="test-nonce-value"');
});

/*
 * The human-verification beacon rides the same directive as the error script,
 * on its own flag and on this view having been handed a token by the capture
 * middleware. The two are independent: either, both or neither can render.
 */

/**
 * The runtime config object the rendered beacon carries.
 *
 * @return array<string, mixed>
 */
function renderedBeaconConfig(string $html): array
{
    preg_match('/var config = (\{.*\});/', $html, $matches);

    return json_decode($matches[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
}

/**
 * What a rendered beacon is recognised by.
 *
 * The notes explaining the beacon are Blade comments and never reach the page,
 * so the marker is a line of the beacon's own code: the visibility gate, which
 * nothing else in this output has.
 */
function beaconMarker(): string
{
    return "document.visibilityState !== 'visible'";
}

/**
 * Render the directive's view with (or without) a view token on the request,
 * which is how the capture middleware hands one to the beacon.
 */
function renderWithViewToken(?string $token): string
{
    if ($token !== null) {
        request()->attributes->set('ranetrace_view_token', $token);
    }

    return view('ranetrace::error-tracker')->render();
}

test('the beacon renders with its endpoint, token and a keepalive post', function (): void {
    config(['ranetrace.website_analytics.beacon.enabled' => true]);

    $token = '3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d';
    $html = renderWithViewToken($token);

    expect($html)
        ->toContain(beaconMarker())
        // keepalive lets the post survive a navigation away from the page.
        ->toContain('keepalive: true')
        ->and(renderedBeaconConfig($html))
        ->toMatchArray([
            'endpoint' => route('ranetrace.analytics.verify'),
            'token' => $token,
            // No delay by default: a delay is a minimum time on page, and a
            // visitor who leaves before it elapses would be reported unverified.
            'delayMs' => 0,
        ]);
});

test('the beacon starts at once when a published config omits the delay', function (): void {
    registerWithPublishedConfig([
        ...config('ranetrace'),
        'website_analytics' => [...config('ranetrace.website_analytics'), 'beacon' => ['enabled' => true]],
    ]);

    expect(renderedBeaconConfig(renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d'))['delayMs'])
        ->toBe(0);
});

test('the beacon starts at once, retries once the page is shown and posts on leaving', function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => false,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    $html = renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    // The browser tests prove the timing; these pin the three hooks it rests
    // on, so a render-only run catches the script sliding back to waiting for
    // `load` (a de facto minimum time on page) or giving up on a hidden tab.
    expect($html)
        ->not->toContain("'load'")
        ->toContain("'visibilitychange'")
        ->toContain("'pagehide'");
});

test('the beacon delay comes from config', function (): void {
    config([
        'ranetrace.website_analytics.beacon.enabled' => true,
        'ranetrace.website_analytics.beacon.delay_ms' => 4000,
    ]);

    expect(renderedBeaconConfig(renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d'))['delayMs'])
        ->toBe(4000);
});

test('the beacon carries the csrf token, since its route sits behind the web group', function (): void {
    config(['ranetrace.website_analytics.beacon.enabled' => true]);
    session()->put('_token', 'test-csrf-token');

    $html = renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    expect(renderedBeaconConfig($html)['csrfToken'])->toBe('test-csrf-token')
        ->and($html)->toContain("'X-CSRF-TOKEN': config.csrfToken");
});

test('the beacon renders nothing without a view token', function (): void {
    config(['ranetrace.website_analytics.beacon.enabled' => true]);

    // No token means no visit is waiting to be verified, so there is nothing to
    // post back about.
    expect(renderWithViewToken(null))->not->toContain(beaconMarker());
});

test('the beacon renders nothing while its flag is off, token or not', function (): void {
    config(['ranetrace.website_analytics.beacon.enabled' => false]);

    expect(renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d'))
        ->not->toContain(beaconMarker());
});

test('the beacon renders on its own when javascript error tracking is off', function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => false,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    $html = renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    expect($html)
        ->toContain(beaconMarker())
        ->not->toContain(captureScriptMarker());
});

test('both scripts render when both flags are on', function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    $html = renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    expect($html)
        ->toContain(captureScriptMarker())
        ->toContain(beaconMarker())
        // Two separate script elements, not one wrapping both. Closing tags are
        // what is counted, because the shared capture script can mention an
        // opening one in prose without opening anything.
        ->and(mb_substr_count($html, '</script>'))->toBe(2);
});

test('the beacon script tag includes the nonce when a CSP nonce is set', function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => false,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);
    Vite::useCspNonce('test-nonce-value');

    expect(renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d'))
        ->toContain('nonce="test-nonce-value"');
});

test('a token that tries to close the script tag cannot break out of it', function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => false,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    // The route validates the token as a uuid, so this value can never come
    // back from a browser; the escaping is the second line, and the one that
    // holds if the attribute is ever set from somewhere else.
    $html = renderWithViewToken('</script><script>alert(1)</script>');

    // The config object is printed through @json, which escapes the angle
    // brackets, so the payload stays inside the string literal it landed in and
    // the page still holds exactly one script element.
    expect(mb_substr_count($html, '<script'))->toBe(1)
        ->and(mb_substr_count($html, '</script>'))->toBe(1)
        ->and($html)->not->toContain('alert(1)</script>');
});

test('the directive renders the beacon into a host page', function (): void {
    config(['ranetrace.website_analytics.beacon.enabled' => true]);
    request()->attributes->set('ranetrace_view_token', '3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    // Install stays one line: the beacon needs no directive of its own.
    expect(Blade::render('<html><body>@ranetraceErrorTracking</body></html>'))
        ->toContain(beaconMarker());
});

/*
 * The directive is registered when the Blade compiler is built, not when the
 * package boots, so the package never builds the compiler itself. It has to be
 * there whichever of the two came first.
 */

/**
 * Render the directive in a host page no earlier run has compiled.
 *
 * Blade keeps the compiled copy of a rendered string in the skeleton's storage,
 * which every run shares, and a compiled copy has the directive expanded
 * already: it renders the scripts whether or not this application's compiler
 * knows the directive.
 */
function renderDirectiveInUncompiledPage(): string
{
    return Blade::render(
        '<html><body data-run="'.uniqid('', true).'">@ranetraceErrorTracking</body></html>',
        deleteCachedView: true,
    );
}

test('booting the package builds no blade compiler, and the first view that builds one renders the directive', function (): void {
    config(['ranetrace.website_analytics.beacon.enabled' => true]);
    request()->attributes->set('ranetrace_view_token', '3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    expect(app()->resolved('blade.compiler'))->toBeFalse()
        ->and(renderDirectiveInUncompiledPage())
        ->toContain(captureScriptMarker())
        ->toContain(beaconMarker());
});

test('the directive renders when the blade compiler was built before the package booted', function (): void {
    $directivesBeforeBoot = null;

    $this->beforeBoot = function ($app) use (&$directivesBeforeBoot): void {
        $directivesBeforeBoot = $app->make('blade.compiler')->getCustomDirectives();
    };
    $this->reloadApplication();

    config([
        'ranetrace.javascript_errors.enabled' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);
    request()->attributes->set('ranetrace_view_token', '3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    expect($directivesBeforeBoot)->toBeArray()->not->toHaveKey('ranetraceErrorTracking')
        ->and(renderDirectiveInUncompiledPage())
        ->toContain(captureScriptMarker())
        ->toContain(beaconMarker());
});

/*
 * What the two views send to a browser, and what they must not send with it.
 *
 * These scripts are inlined into every page view of every site that installs the
 * package, so every byte of them is paid for by every visitor. The notes
 * explaining them are written for whoever maintains them, and Blade comments keep
 * those notes in the source and out of the output.
 *
 * The shared capture script is a JavaScript file in `ranetrace/ranetrace-php`,
 * not a Blade template, so whatever comments it carries survive into whatever
 * host inlines it. `CaptureScript` serves it minified, without them, so the
 * guards below hold the directive's whole output to no comments, the shared
 * script included.
 */

test('the beacon ships no comments to the browser', function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => false,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    $html = renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    expect($html)->toContain(beaconMarker())
        ->and(commentsIn($html))->toBe([]);
});

/**
 * The directive ships no comment, from either view or from the shared script
 * the error tracker view inlines. Shipped, the notes explaining the capture
 * script would be some 9 KB downloaded by every visitor of every site that
 * installs the package.
 */
test('the directive ships no comments at all', function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);

    $html = renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    expect($html)->toContain(captureScriptMarker())
        ->and(commentsIn($html))->toBe([]);
});

test('neither view renders a comment while its feature is off', function (): void {
    config([
        'ranetrace.javascript_errors.enabled' => false,
        'ranetrace.website_analytics.beacon.enabled' => false,
    ]);

    expect(commentsIn(renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d')))->toBe([]);
});

test('the directive renders no error script while the master switch is off', function (): void {
    // The provider reads the flags at boot to decide whether to mount the relay
    // route, so the app is rebuilt with the master switch off rather than
    // flipped afterwards.
    $this->configOverrides = [
        'ranetrace.enabled' => false,
        'ranetrace.javascript_errors.enabled' => true,
    ];
    $this->reloadApplication();

    $html = Blade::render('<html><body>@ranetraceErrorTracking</body></html>');

    expect($html)->not->toContain(captureScriptMarker())
        ->and($html)->not->toContain('<script');
});

test('a page served through the web group renders neither script while the master switch is off', function (): void {
    // The beacon half needs no gate of its own: its token comes only from the
    // capture middleware, which is neither mounted nor capturing with the
    // master switch off. This walks the real request path to pin that.
    $this->configOverrides = [
        'ranetrace.enabled' => false,
        'ranetrace.javascript_errors.enabled' => true,
        'ranetrace.website_analytics.enabled' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ];
    $this->reloadApplication();

    Route::get('/master-off-page', fn () => Blade::render(
        '<html><body>@ranetraceErrorTracking</body></html>'
    ))->middleware('web');

    $response = $this->withHeaders(humanBrowserHeaders())->get('/master-off-page');

    $response->assertOk();

    expect($response->getContent())
        ->not->toContain(captureScriptMarker())
        ->not->toContain(beaconMarker())
        ->not->toContain('<script');
});

/*
 * A route cache built before a feature was switched on lists no route for its
 * script, while the configuration already asks for it.
 */

/**
 * Boot the application with both features off and then switch them on, so the
 * configuration asks for two scripts whose routes are not registered.
 */
function switchScriptsOnWithoutTheirRoutes(): void
{
    test()->configOverrides = [
        'ranetrace.javascript_errors.enabled' => false,
        'ranetrace.website_analytics.enabled' => false,
    ];
    test()->reloadApplication();

    config([
        'ranetrace.javascript_errors.enabled' => true,
        'ranetrace.website_analytics.enabled' => true,
        'ranetrace.website_analytics.beacon.enabled' => true,
    ]);
}

test('a page renders without the scripts whose routes the route cache does not know', function (): void {
    switchScriptsOnWithoutTheirRoutes();

    expect(mb_trim(renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d')))->toBe('');
});

test('a script left out for its missing route is reported once an hour, with the command that brings it back', function (): void {
    switchScriptsOnWithoutTheirRoutes();

    $warnings = [];
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('warning')->andReturnUsing(function (string $message) use (&$warnings): void {
        $warnings[] = $message;
    });
    Log::shouldReceive('channel')->with('ranetrace_internal')->andReturn($logger);

    renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');
    renderWithViewToken('3f1b0c7e-1f4a-4a2b-9a2f-0d7f1a4b8c9d');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('php artisan route:cache');
});
