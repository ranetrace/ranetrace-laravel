<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Analytics;

use Illuminate\Http\Request;
use Ranetrace\Laravel\Support\Core;
use Ranetrace\Laravel\Support\SwitchConfig;
use Ranetrace\Laravel\Utilities\RouteSecretResolver;
use Ranetrace\Php\Support\BrowserIdentity;
use Ranetrace\Php\Support\DeviceType;
use Ranetrace\Php\Support\SecretScrubber;
use Ranetrace\Php\Support\StringLimit;
use Ranetrace\Php\Support\Utf8;

/**
 * Every string a visit takes from the request goes through ranetrace-php's
 * `Utf8` before it is scrubbed or capped. A request is visitor-controlled, and
 * one invalid byte (`/%E9`, a latin1 `Referer`) fails the JSON encode of the
 * batch the visit is sent in.
 */
class VisitDataCollector
{
    /**
     * The longest campaign parameter the page visits endpoint takes, in
     * characters. This and the two limits below are the `max` of their fields
     * in `contract/items/page_visits.json` of `ranetrace/ranetrace-php`, and
     * `tests/Contract/PageVisitConformsTest.php` holds each cut to that file.
     */
    private const int MAX_UTM_LENGTH = 255;

    /**
     * The longest `path` and `referrer` the page visits endpoint takes, in
     * characters. It refuses a visit past either, and a refused visit is lost,
     * so both are cut to their first characters after the scrub: a redaction
     * can lengthen a value, and the visit is worth more than the tail of a URL.
     */
    private const int MAX_PATH_LENGTH = 1_024;

    private const int MAX_REFERRER_LENGTH = 2_048;

    /**
     * @return array{
     *     path: mixed,
     *     user_agent?: string|null,
     *     user_agent_hash: string|null,
     *     referrer: mixed,
     *     device_type: string|null,
     *     browser_name: string|null,
     *     utm_source: string|null,
     *     utm_medium: string|null,
     *     utm_campaign: string|null,
     *     utm_content: string|null,
     *     utm_term: string|null,
     *     country_code: string|null,
     *     session_id_hash: string,
     *     timestamp: string,
     * }
     */
    public static function collect(Request $request): array
    {
        $userAgent = $request->userAgent();
        $parsedPath = parse_url(Utf8::repair($request->fullUrl()), PHP_URL_PATH);
        $path = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';

        // Secrets also live in the PATH (`password/reset/{token}`), where only
        // the resolved route can tell which segment is a secret. This middleware
        // runs in the `web` GROUP, so the route is already available here; when
        // there is none, the list is empty and no path segment is redacted for
        // its route.
        $sensitiveValues = RouteSecretResolver::forRequest($request);

        $scrubber = Core::scrubber();
        $fingerprints = Core::fingerprints();

        // The referrer describes a DIFFERENT request (the page the visitor came
        // from), so the current route says nothing about it. Same-origin
        // navigations send the full URL by default, which is exactly how a live
        // reset token reaches us one page after `/reset-password/{token}` was
        // itself redacted; that URL gets its own route lookup.
        $referrer = Utf8::repairNullable($request->headers->get('referer'));

        return [
            // The page is sent as its path, with no full URL: the API keeps a
            // visit's path and reads no URL for it.
            //
            // Reported decoded, so every spelling of one page (`/login`,
            // `/%6Cogin`) is a single entry rather than an attacker-chosen
            // supply of distinct ones, since the router resolved them all to the
            // same route. Segment scrubbing runs FIRST and on the raw path: the
            // values resolved from the route are compared against rawurldecoded
            // segments, so decoding up front would stop a token that itself
            // contains a `%` from matching. The value pass runs LAST, on the
            // decoded path, so a percent-encoded token is caught in the form
            // it is reported in.
            'path' => self::cut(
                $scrubber->scrubDeep(Utf8::repair(rawurldecode($scrubber->scrubPathSegments($path, $sensitiveValues)))),
                self::MAX_PATH_LENGTH,
            ),
            // The raw user agent only under the debug switch that sends it:
            // the visit is handed to the queue, which stores it until the job
            // runs and keeps it with a failed job.
            ...(SwitchConfig::isOn('ranetrace.website_analytics.debug.preserve_user_agent')
                ? ['user_agent' => Utf8::repairNullable($userAgent)]
                : []),
            'user_agent_hash' => $fingerprints->generateUserAgentHash($userAgent),

            // The URL scrub is applied outside scrubDeep(), which URL-scrubs
            // only a string shaped like a URL, because the header is any
            // string the client sends and has its query scrubbed regardless.
            'referrer' => self::cut($scrubber->scrubDeep($scrubber->scrubUrlPath(
                $scrubber->scrubUrl($referrer),
                RouteSecretResolver::forUrl($referrer)
            )), self::MAX_REFERRER_LENGTH),

            'device_type' => DeviceType::fromUserAgent($userAgent)?->value,
            'browser_name' => self::detectBrowser($userAgent),

            'utm_source' => self::campaignParameter($request, 'utm_source', $scrubber),
            'utm_medium' => self::campaignParameter($request, 'utm_medium', $scrubber),
            'utm_campaign' => self::campaignParameter($request, 'utm_campaign', $scrubber),
            'utm_content' => self::campaignParameter($request, 'utm_content', $scrubber),
            'utm_term' => self::campaignParameter($request, 'utm_term', $scrubber),

            'country_code' => self::countryCode($request),

            // Carbon rather than the generator's own clock, so a host (or a
            // test) that freezes time sees the frozen day boundary.
            'session_id_hash' => $fingerprints->generateSessionIdHash(
                $request->ip(),
                $userAgent,
                now()->format('Y-m-d'),
            ),

            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * A scrubbed string cut to its first $maxLength characters. Anything else,
     * the null of a visit without a referrer included, is returned as it is.
     */
    protected static function cut(mixed $value, int $maxLength): mixed
    {
        return is_string($value) ? StringLimit::cut($value, $maxLength) : $value;
    }

    /**
     * Read a campaign parameter as a scrubbed, bounded string.
     *
     * Query parameters are visitor-controlled: `?utm_source[]=x` yields an
     * array and the value is otherwise unbounded, while the backend refuses
     * an item that violates the schema, losing the visit. Anything that is not
     * a string is dropped rather than shipped.
     */
    protected static function campaignParameter(Request $request, string $key, SecretScrubber $scrubber): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? self::cut($scrubber->scrubDeep(Utf8::repair($value)), self::MAX_UTM_LENGTH) : null;
    }

    /**
     * A user agent that names no browser BrowserIdentity knows is 'Other', while no
     * user agent at all is null: the app keeps "a browser we do not name" apart from "unknown".
     */
    protected static function detectBrowser(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        return BrowserIdentity::fromUserAgent($userAgent)->name ?? 'Other';
    }

    /**
     * The visitor's country as the two capital letters Cloudflare's edge puts
     * in `CF-IPCountry`, or null. The header is believed only on a request that
     * came through a proxy the application trusts: on any other request the
     * visitor could have sent it. `XX` is Cloudflare's "unknown" and `T1` (Tor)
     * is no country, so neither is reported.
     */
    protected static function countryCode(Request $request): ?string
    {
        if (! SwitchConfig::isOn('ranetrace.website_analytics.country.enabled') || ! $request->isFromTrustedProxy()) {
            return null;
        }

        $values = $request->headers->all('CF-IPCountry');

        if (count($values) !== 1 || ! is_string($values[0])) {
            return null;
        }

        $country = mb_trim($values[0], encoding: 'UTF-8');

        // Checked before upper-casing, because Unicode upper-cases some
        // letters outside ASCII into ASCII ones (`ı` to `I`, `ſ` to `S`).
        if (preg_match('/^[A-Za-z]{2}$/D', $country) !== 1) {
            return null;
        }

        $country = mb_strtoupper($country, 'UTF-8');

        return $country === 'XX' ? null : $country;
    }
}
