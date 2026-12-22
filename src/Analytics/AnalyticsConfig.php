<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Analytics;

/**
 * The page visit settings whose configured value cannot be used as it is, read
 * in one place so `ranetrace:test-analytics` shows what the middleware does.
 *
 * A value from the environment arrives as a string, and one that is left blank
 * or is not a number means the default.
 */
final class AnalyticsConfig
{
    /**
     * How long one device's views of one path count as a single visit. Zero or
     * less means that every view counts.
     */
    public static function throttleSeconds(): int
    {
        return self::number('throttle_seconds', 30);
    }

    /**
     * The fewest characters a user agent may have for its visit to count.
     */
    public static function minUserAgentLength(): int
    {
        return self::number('user_agent.min_length', 10);
    }

    /**
     * The most characters a user agent may have for its visit to count.
     */
    public static function maxUserAgentLength(): int
    {
        return self::number('user_agent.max_length', 1000);
    }

    private static function number(string $key, int $default): int
    {
        $configured = config("ranetrace.website_analytics.{$key}");

        return is_numeric($configured) ? (int) $configured : $default;
    }
}
