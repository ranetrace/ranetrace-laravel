<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Throwable;

/**
 * A warning whose cause repeats on every page view, written at most once an
 * hour through a claim in the package's cache store.
 *
 * A store that cannot hold the claim costs the warning, never the request:
 * without the claim the warning would be written on every page view.
 */
final class HourlyWarning
{
    public const int SECONDS = 3600;

    /**
     * @param  array<string, mixed>  $context
     */
    public static function write(string $claimKey, string $message, array $context = []): void
    {
        try {
            if (! BatchConfig::cacheStore()->add($claimKey, now()->getTimestamp(), self::SECONDS)) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        InternalLogger::warning($message, $context);
    }
}
