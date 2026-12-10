<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Ranetrace\Laravel\Facades\Ranetrace;
use Ranetrace\Laravel\RanetraceServiceProvider;

/**
 * The application is rebuilt the way one with a missing compiled view
 * directory boots: `config/view.php` takes `realpath()` of that directory, so
 * the value is false and building the Blade compiler throws "Please provide a
 * valid cache path." Such an application still answers whatever renders no
 * view, and the package must not take that away by building the compiler at
 * boot.
 */
beforeEach(function (): void {
    $this->configOverrides = [
        'view.compiled' => false,
        // Every surface the package can mount at boot. The suite's defaults
        // switch on the rest.
        'ranetrace.website_analytics.beacon.enabled' => true,
    ];
    $this->reloadApplication();
});

test('the package boots in an application whose blade compiler cannot be built', function (): void {
    expect($this->app->getLoadedProviders())->toHaveKey(RanetraceServiceProvider::class)
        ->and(app()->resolved('blade.compiler'))->toBeFalse()
        ->and(fn () => app('blade.compiler'))
        ->toThrow(InvalidArgumentException::class, 'Please provide a valid cache path.');
});

test('a request that renders no view is answered while the blade compiler cannot be built', function (): void {
    Route::get('/plain-json', fn () => ['ok' => true]);

    $this->getJson('/plain-json')->assertOk()->assertExactJson(['ok' => true]);

    // Through the web group and the page visit middleware the package pushes
    // onto it, which is the stack an application's pages run through.
    $this->get('/test-page')->assertOk()->assertSee('Test Page');

    expect(app()->resolved('blade.compiler'))->toBeFalse();
});

test('an artisan command runs while the blade compiler cannot be built', function (): void {
    $this->artisan('ranetrace:status')->assertSuccessful();

    expect(app()->resolved('blade.compiler'))->toBeFalse();
});

test('the error such an application reports is captured while the blade compiler cannot be built', function (): void {
    config(['ranetrace.errors.queue' => false]);

    try {
        app('blade.compiler');
    } catch (InvalidArgumentException $exception) {
        Ranetrace::report($exception);
    }

    expect(onlyBufferedItem('errors')['message'])->toBe('Please provide a valid cache path.')
        ->and(app()->resolved('blade.compiler'))->toBeFalse();
});
