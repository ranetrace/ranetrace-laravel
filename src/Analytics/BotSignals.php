<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Analytics;

/**
 * Canonical bot / non-browser user-agent signal patterns, shared by the
 * page-visit middleware (hard reject) and the human-probability scorer
 * (score penalty). Both ask `suspiciousPatternIn()`, so the two consumers
 * cannot drift apart.
 *
 * @see Middleware\TrackPageVisit
 * @see HumanProbabilityScorer
 */
final class BotSignals
{
    /**
     * @var array<int, string>
     */
    public const array SUSPICIOUS_USER_AGENT_PATTERNS = [
        'suspicious', 'fake', 'test', 'localhost', 'postman',
        'curl/', 'wget/', 'python-requests', 'empty', 'unknown',
        'clearly-fake', 'not-a-browser',
        'bot', 'crawler', 'spider', 'scrapy',
        'headless', 'HeadlessChrome', 'Puppeteer', 'Playwright', 'Cypress',
        'phantom', 'selenium', 'webdriver', 'automation', 'scripting',
        'Go-http-client', 'libwww-perl', 'Apache-HttpClient', 'http-client', 'http_request',
        'node-fetch', 'axios/', 'okhttp', 'requests/',
        'java/', 'php/', 'ruby', 'perl/',
    ];

    /**
     * The first pattern a user agent contains, in any case, or null when it
     * contains none. The name of the phone brand Cubot is left out of the
     * comparison, because it contains `bot`.
     */
    public static function suspiciousPatternIn(string $userAgent): ?string
    {
        $userAgent = str_ireplace('cubot', '', $userAgent);

        return array_find(
            self::SUSPICIOUS_USER_AGENT_PATTERNS,
            static fn (string $pattern): bool => mb_stripos($userAgent, $pattern, encoding: 'UTF-8') !== false,
        );
    }
}
