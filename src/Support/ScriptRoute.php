<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Illuminate\Support\Facades\Route;

/**
 * Whether the route a browser script posts to is registered.
 *
 * The configuration alone does not answer that: a route cache built before the
 * feature was switched on lists no route for it, and `route()` then throws on
 * every page that carries the script.
 */
final class ScriptRoute
{
    /**
     * Held for an hour after the warning, and shared by both scripts: one
     * command brings back both.
     */
    private const string MISSING_WARNING_CLAIM_KEY = 'ranetrace:script_route:missing_warned';

    public static function isRegistered(string $name): bool
    {
        if (Route::has($name)) {
            return true;
        }

        HourlyWarning::write(
            self::MISSING_WARNING_CLAIM_KEY,
            'A Ranetrace script was left out of the page because the route it posts to is not registered. The route cache is probably older than the setting that switched the feature on: run php artisan route:cache again',
            ['route' => $name],
        );

        return false;
    }
}
