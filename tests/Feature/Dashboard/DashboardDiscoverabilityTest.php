<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

test('ranetrace:status prints a dashboard hint with the URL', function (): void {
    expect(statusOutput())
        ->toContain('Dashboard:')
        ->toContain(route('ranetrace.dashboard'));
});

test('the dashboard hint is omitted when the dashboard is disabled', function (): void {
    // The route stays registered for this process, but the hint guards on config.
    Config::set('ranetrace.dashboard.enabled', false);

    expect(statusOutput())->not->toContain('Dashboard:');
});

test('the dashboard hint never appears in the --json payload', function (): void {
    expect(statusOutput(['--json' => true]))->not->toContain('Dashboard:');
});

test('the production 403 is a simple forbidden page that leaks no setup instructions', function (): void {
    $this->app['env'] = 'production';

    $response = $this->get('/ranetrace');

    $response->assertForbidden();
    expect($response->getContent())
        ->toContain('Forbidden')
        // An unauthorized visitor is shown nothing about how the gate works.
        ->not->toContain('viewRanetrace')
        ->not->toContain('AppServiceProvider')
        ->not->toContain('Gate::define')
        // CSP-clean: external stylesheet, no inline style/script
        ->toContain('ranetrace.css?v=')
        ->not->toContain('<style')
        ->not->toContain('style=')
        ->not->toMatch('/<script(?![^>]*\bsrc=)/');
});

test('the forbidden page titles itself with no em-dash', function (): void {
    // The house writing rule keeps the dash out of anything the package says,
    // and this title is what an unauthorized visitor reads in their browser tab.
    $this->app['env'] = 'production';

    $response = $this->get('/ranetrace');

    $response->assertForbidden();
    expect($response->getContent())
        ->toContain('<title>Ranetrace diagnostics: Forbidden</title>')
        ->not->toContain("\u{2014}");
});

test('the friendly 403 leaks no secrets', function (): void {
    $this->app['env'] = 'production';
    Config::set('ranetrace.key', 'super-secret-key-value');

    $content = $this->get('/ranetrace')->getContent();

    expect($content)->not->toContain('super-secret-key-value');
});
