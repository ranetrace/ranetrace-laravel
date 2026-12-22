<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Analytics;

/**
 * The page visit settings whose configured value cannot be used as it is, read
 * in one place so `ranetrace:test-analytics` shows what the middleware does.
 *
 * A number from the environment arrives as a string, and one that is left
 * blank or is not a number means the default.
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

    /**
     * The score a request has to reach for its visit to count.
     */
    public static function minHumanScore(): int
    {
        return self::number('min_human_score', 70);
    }

    /**
     * The Chrome and Edge version from which a request has to carry the
     * headers those browsers always send.
     */
    public static function modernBrowserMinVersion(): int
    {
        return self::number('bot_detection.modern_browser_min_version', 100);
    }

    /**
     * How long a visit is held for the beacon on its page to answer.
     */
    public static function beaconWaitSeconds(): int
    {
        return self::number('beacon.wait_seconds', 15);
    }

    /**
     * The first path segments whose pages are not counted, in lower case. A
     * blank entry is left out: it would match the home page, whose first
     * segment is empty.
     *
     * @return list<string>
     */
    public static function excludedPaths(): array
    {
        return array_map(
            static fn (string $path): string => mb_strtolower($path, encoding: 'UTF-8'),
            self::filledStrings('excluded_paths'),
        );
    }

    /**
     * The host's own additions to the bot list. A blank entry is left out: it
     * is contained in every user agent.
     *
     * @return list<string>
     */
    public static function extraBotUserAgents(): array
    {
        return self::filledStrings('extra_bot_user_agents');
    }

    /**
     * @return list<string>
     */
    private static function filledStrings(string $key): array
    {
        $entries = array_filter((array) config("ranetrace.website_analytics.{$key}"), is_scalar(...));

        return array_values(array_filter(
            array_map(strval(...), $entries),
            static fn (string $entry): bool => mb_trim($entry, encoding: 'UTF-8') !== '',
        ));
    }

    private static function number(string $key, int $default): int
    {
        $configured = config("ranetrace.website_analytics.{$key}");

        return is_numeric($configured) ? (int) $configured : $default;
    }
}
