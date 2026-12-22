---
name: ranetrace-analytics
description: Set up and configure Ranetrace's privacy-first website analytics with bot detection, the opt-in human-verification beacon, the data center address filter, the visitor country from Cloudflare, path filtering, and custom request filters. Use when setting up website analytics, bot detection or the beacon, keeping data center visits out or letting them in, showing the visitor country, excluding paths, or writing a request filter.
---

# Ranetrace website analytics

## How it works

The `TrackPageVisit` middleware is auto-registered on the `web` middleware group when both `RANETRACE_ENABLED` and `RANETRACE_WEBSITE_ANALYTICS_ENABLED` are `true`. No manual middleware registration is needed.

Analytics is privacy-first: no cookies, nothing stored in the browser, no browser fingerprinting (no script probes the canvas, the fonts or the device), and an optional beacon that sends one opaque token and nothing else. That is what lets it run without a cookie banner. Whether a visitor's country still asks for consent depends on more than cookies, so never tell a user that no consent banner is needed: say what the package does and leave that conclusion to them. Visitors are identified only by **salted, one-way HMAC hashes**: a user-agent hash and a daily-rotating session-id hash (IP + user agent + date, keyed by a per-install salt), never raw identifiers and never across sites. The raw IP and user agent are used transiently on the server and are not sent (unless `debug.preserve_user_agent` is enabled for local debugging). The visitor's country is the two-letter code Cloudflare's edge already put on the request; no IP address is looked up or sent for it.

## Configuration

```php
// config/ranetrace.php
'website_analytics' => [
    'enabled' => env('RANETRACE_WEBSITE_ANALYTICS_ENABLED', false),
    'queue' => env('RANETRACE_WEBSITE_ANALYTICS_QUEUE', true),
    'queue_name' => env('RANETRACE_WEBSITE_ANALYTICS_QUEUE_NAME', null), // unset: the connection's default queue
    'timeout' => env('RANETRACE_WEBSITE_ANALYTICS_TIMEOUT', 10),
    'excluded_paths' => [
        'horizon', 'nova', 'telescope', 'admin', 'filament', 'api', 'debugbar',
        'storage', 'livewire', '_debugbar', 'up', 'sanctum', '_ignition',
    ],
    'request_filter' => null,  // Custom filter class (FQCN)
    'user_agent' => [
        'min_length' => env('RANETRACE_WEBSITE_ANALYTICS_UA_MIN_LENGTH', 10),
        'max_length' => env('RANETRACE_WEBSITE_ANALYTICS_UA_MAX_LENGTH', 1000),
    ],
    'throttle_seconds' => env('RANETRACE_WEBSITE_ANALYTICS_THROTTLE_SECONDS', 30),
    'min_human_score' => env('RANETRACE_WEBSITE_ANALYTICS_MIN_HUMAN_SCORE', 70),
    'bot_detection' => [
        'require_client_hints' => env('RANETRACE_WEBSITE_ANALYTICS_REQUIRE_CLIENT_HINTS', true),
        'modern_browser_min_version' => env('RANETRACE_WEBSITE_ANALYTICS_MODERN_BROWSER_MIN_VERSION', 100),
        'exclude_data_center_ips' => env('RANETRACE_WEBSITE_ANALYTICS_EXCLUDE_DATA_CENTER_IPS', true),
    ],
    'beacon' => [
        'enabled' => env('RANETRACE_WEBSITE_ANALYTICS_BEACON_ENABLED', false),
        'wait_seconds' => env('RANETRACE_WEBSITE_ANALYTICS_BEACON_WAIT_SECONDS', 15),
        'delay_ms' => env('RANETRACE_WEBSITE_ANALYTICS_BEACON_DELAY_MS', 0),
        'throttle' => env('RANETRACE_WEBSITE_ANALYTICS_BEACON_THROTTLE', '120,1'),
    ],
    'country' => [
        'enabled' => env('RANETRACE_WEBSITE_ANALYTICS_COUNTRY_ENABLED', true),
    ],
],
```

Keep `RANETRACE_WEBSITE_ANALYTICS_TIMEOUT` at 8 seconds or more. The server takes up to 8 seconds over a batch, and a client that gives up sooner sends a batch again that the server already stored.

## Human-verification beacon

Every filter above reads what a request claims about itself, which an HTTP client can lie about. The beacon asks the other side to prove it: a real browser that ran JavaScript and had the page visible posts one opaque token back, and the visit is reported as verified or not.

Opt in with one env var:

```env
RANETRACE_WEBSITE_ANALYTICS_BEACON_ENABLED=true
```

Then keep `@ranetraceErrorTracking` just before `</body>` in your layout. That directive renders the beacon as well as the JavaScript error script, so a layout that already has it needs nothing else, and a layout that does not needs one line.

How it works: the capture middleware mints a token for the view, hands it to the page, and dispatches the page visit job with a delay of `wait_seconds`. In the browser the beacon starts at once: after one painted animation frame and `delay_ms` (default 0) it checks the page is visible and posts the token to `POST ranetrace/analytics/verify` (rate limited by `beacon.throttle`, in `requests,minutes` form, counted per signed-in user and otherwise per client IP, apart from the rate limits of your own routes). The endpoint leaves a mark in Ranetrace's own cache store. When the job runs it reads that mark and ships the visit with `verified_human` true or false. A visit is never lost to a missing beacon: it is only reported unverified. Ranetrace's traffic pages then show verified visits, and how many were kept out.

Two constraints:

- **It needs a real queue connection.** On a connection that runs jobs at once (`QUEUE_CONNECTION=sync`, `deferred` or `background`), and with `RANETRACE_WEBSITE_ANALYTICS_QUEUE=false`, the visit cannot be held while the beacon answers, so it is sent with no `verified_human` field at all and the page gets no beacon. A job that runs before its hold ended (a `failover` connection falling through to a target that ignores delays, such as `deferred`) sends the visit without the flag as well. The beacon only verifies anything on a real queue connection.
- **Keep it off behind a full-page cache** (Cloudflare cache-everything, a static export). The token is printed into the HTML, so a cached page hands one token to many visitors.

A page that is hidden when the beacon is due (a background tab, a prerender) is waited on, and the beacon posts once it is shown. Leaving the page posts too, once it has been visible, so a non-zero `delay_ms` never drops a visitor who leaves before it elapses. Prerenders and background tabs are filtered by the visibility check, not by the delay, which is why `delay_ms` defaults to 0: a delay is a minimum time on page. One gap remains by design: a page opened in a background tab and first looked at after `wait_seconds` is reported unverified, because the visit job has already run.

`wait_seconds` is how long the visit is held before it is reported; the mark outlives it by a minute so a busy queue running the job late does not read a beacon that did arrive as absent.

## Data center addresses

Headless browsers that run in cloud data centers send real browser headers, run JavaScript and can pass the beacon too. What gives them away is the network they come from, so a visit whose IP address is inside a listed data center range is not captured. It is the last filter a request meets, after the minimum score, and it is on by default.

The list is made by Ranetrace from the networks of large cloud providers. `ranetrace:work` downloads it once a day in a queued job on the batch queue, so it needs what the package already needs: the scheduler running `ranetrace:work` and a queue worker taking its jobs. A download that fails leaves the list in place and is tried again an hour later. The downloaded list goes into Ranetrace's cache store (`RANETRACE_BATCH_CACHE_DRIVER`), which the worker and the web servers must share. Each machine searches its own copy, a file at `storage/framework/cache/ranetrace-data-center-ranges.bin`, without loading it, and checks the cache store for a newer version when that file is more than ten minutes old, so at most one page view in ten minutes on each machine reads the cache store: the version, and the list itself only when it changed. Until the first download reaches a machine, its copy is the snapshot that ships with the package. A machine that cannot write that file searches the snapshot in the package and writes a warning to the internal log once an hour. The visitor's IP address is checked against the list inside the application and is not sent: only the list comes down.

The trade-off: a person browsing through a VPN or a remote desktop hosted on one of the listed cloud networks is not counted. The largest networks consumer VPN services rent and iCloud Private Relay are kept off the list.

It needs the application to see the visitor's real address, which is what `$request->ip()` gives once the proxies in front of the application are trusted (see *Visitor country* below for Cloudflare). Behind a proxy or load balancer the application does not trust, `$request->ip()` is the proxy's address, and the proxy may well run on a listed network. So when a request that did not come from a trusted proxy carries `X-Forwarded-For`, `Forwarded` or `X-Real-IP`, the check is skipped and the visit counted, and the internal log says once an hour that a request carried a forwarding header without coming from a trusted proxy. One visitor behind a proxy of their own sets that off too, so read the line as a reason to check, not as proof. Configure trusted proxies and the check applies again. The cost: a bot that sends one of those headers straight to an application with no proxy in front passes this filter.

A trusted proxy can forward more than one address the application does not trust. The nearest of them may then be another proxy rather than the visitor: Google Cloud's load balancer writes its own address after the visitor's, and so does a CDN in front of a trusted load balancer. Such a proxy runs on a listed network, so the visit is left out only when every one of those addresses is listed. When the nearest is listed and another is not, the visit is counted and the internal log says so once an hour: add that proxy to the trusted proxies, because until then every visitor behind it is seen under its address. A bot in a data center that adds an address of its own to the forwarding header looks the same and is counted too.

Switch it off with:

```env
RANETRACE_WEBSITE_ANALYTICS_EXCLUDE_DATA_CENTER_IPS=false
```

`php artisan ranetrace:test-analytics` shows whether it is on and which list the machine it runs on holds: downloaded or bundled, its version, how many ranges it holds and when it was downloaded or made. A second row names the version the worker last downloaded and when the API last confirmed it. The command only reads: a machine makes and updates its copy on a page visit, so on a machine that serves none it names the bundled snapshot.

## Visitor country

A visit carries the visitor's country as `country_code`, two capital letters such as `NL`, when the application runs behind Cloudflare. Cloudflare's edge looks up the country of every request it forwards and puts it in the `CF-IPCountry` header; the package reads that header and nothing else. There is no IP lookup in the package, so without Cloudflare in front a visit has no country, unless another trusted proxy passes on a header the visitor sent. The package cannot tell Cloudflare from another trusted proxy, so switch the country off (below) on an application behind a trusted proxy that is not Cloudflare.

The header is believed only on a request that reached the application through a proxy it trusts, the same trusted proxy list Laravel uses to find the visitor's IP (`$request->isFromTrustedProxy()`). On an application that is not behind Cloudflare a visitor can send the header themselves, so on a request from an untrusted address the country is left empty. Behind Cloudflare, trust its addresses as proxies, which also gives `$request->ip()` the visitor's address instead of Cloudflare's. Cloudflare changes its ranges now and then, so a list typed into `bootstrap/app.php` goes stale, and a request from a range it misses carries no country. The `ranetrace/laravel-cloudflare` package keeps the list current and trusts it through one middleware in `bootstrap/app.php`:

```php
use Illuminate\Http\Middleware\TrustProxies;
use Ranetrace\LaravelCloudflare\Http\Middleware\TrustCloudflareProxies;

->withMiddleware(function (Middleware $middleware) {
    $middleware->replace(TrustProxies::class, TrustCloudflareProxies::class);
})
```

Install it with `composer require ranetrace/laravel-cloudflare` and schedule its `cloudflare:refresh` command; its `laravel-cloudflare-setup` skill has the steps. Without the package, pass the ranges Cloudflare publishes at https://www.cloudflare.com/ips/ to `$middleware->trustProxies(at: [...])` and keep them current yourself.

Trusting every address (`at: '*'`) believes the header from anyone who reaches the server directly, so use it only when the server accepts no traffic that bypasses Cloudflare. When the application configures no trusted proxies, Laravel itself trusts every address on Laravel Cloud, on Vapor's `on-vapor.com` hosts and on Forge's `on-forge.com` hosts.

The value is checked before it is sent: it must be exactly two letters A to Z after trimming, and is sent in capitals. Cloudflare's `XX` (country unknown) and `T1` (Tor) are sent as no country, and so is anything else malformed. A bad header never drops the visit.

The country is on by default. Switch it off with:

```env
RANETRACE_WEBSITE_ANALYTICS_COUNTRY_ENABLED=false
```

A config published before this setting existed needs no edit: the package lays its own defaults under a published config, so the country is on there too and the env variable above still switches it off. Setting `'country' => ['enabled' => false]` under `website_analytics` in the published file switches it off as well.

## Excluded paths

The `excluded_paths` config array matches the **first URL segment**. To exclude `/admin/users`, add `'admin'` (this excludes all `/admin/*` routes).

The array replaces the default, it does not merge with it: copy the default list from the published config and append your own first segments, for example `'webhooks'` and `'health'`.

## Custom request filters

For advanced filtering logic, implement the `RequestFilter` contract:

```php
use Illuminate\Http\Request;
use Ranetrace\Laravel\Analytics\Contracts\RequestFilter;

class MyRequestFilter implements RequestFilter
{
    public function shouldSkip(Request $request): bool
    {
        // Skip tracking for internal API consumers
        if ($request->header('X-Internal-Client')) {
            return true;
        }

        // Skip tracking for specific IP ranges
        if (str_starts_with($request->ip(), '10.0.')) {
            return true;
        }

        return false;
    }
}
```

Register in config:

```php
'request_filter' => \App\Analytics\MyRequestFilter::class,
```

## Bot detection

The middleware uses a multi-layer bot detection system:
1. **CrawlerDetect library**: comprehensive crawler detection
2. **Extra bot patterns**: additional bots not caught by CrawlerDetect (ChatGPT, Claude, social media crawlers, SEO bots, headless browsers)
3. **Suspicious user agent patterns**: filters curl, wget, python-requests, etc.
4. **Client hint consistency check**: a user agent claiming Chrome or Edge 100 or newer while sending none of the `Sec-Fetch-Site`, `Sec-Fetch-Mode`, `Sec-Fetch-Dest` or `Sec-CH-UA` headers every real Chromium build emits is rejected as a spoofed HTTP client. Set `RANETRACE_WEBSITE_ANALYTICS_REQUIRE_CLIENT_HINTS=false` to switch the check off, or `RANETRACE_WEBSITE_ANALYTICS_MODERN_BROWSER_MIN_VERSION` (default 100) to move the version floor. Older Chromium builds and non-Chromium browsers are never touched by it
5. **Header validation**: requires `Accept-Language`, and an `Accept` header that names `text/html` or `application/xhtml+xml`, so JSON calls and images are not visits. Inertia refreshes of part of a page are not either. A page opened through Livewire's `wire:navigate` counts by its `X-Livewire-Navigate` header instead
6. **Human probability scoring**: analyzes HTTP headers and patterns to score request likelihood of being human (a `Sec-CH-UA` header adds to that score)
7. **Minimum score threshold**: a request scoring below `RANETRACE_WEBSITE_ANALYTICS_MIN_HUMAN_SCORE` (default 70) is not captured. Lower it towards 50 if legitimate visitors on uncommon browsers or behind header-stripping proxies go missing
8. **Data center addresses** (on by default): a request from an IP address in a cloud data center range on Ranetrace's list is not captured. See *Data center addresses* above
9. **Human-verification beacon** (opt-in, off by default): the layers above read what a request claims about itself; the beacon asks a real browser to answer. See *Human-verification beacon* above

## Throttling

Requests from the same IP and the same browser to the same path are throttled to prevent duplicate tracking. Default: 30 seconds between tracked visits per IP, user agent and path. The user agent is part of the key so that people behind one shared IP (an office, a mobile carrier) are counted separately, while a reload by one visitor still counts once. Configure with `RANETRACE_WEBSITE_ANALYTICS_THROTTLE_SECONDS`.

## What gets captured

Each page visit includes:
- Path, referrer, and UTM parameters (source, medium, campaign, term, content)
- Country, as Cloudflare's two-letter code, only from a trusted proxy (see *Visitor country* above)
- Device type (mobile, tablet, desktop, console); an iPad on iPadOS 13 or later is counted as desktop, because its browser sends a Mac user agent
- Browser detection (Chrome, Firefox, Safari, Edge, Opera, etc.)
- Privacy-safe user agent hash and daily-rotating session ID hash
- Human probability score
- `verified_human`, only when the beacon is enabled

## Testing

```bash
php artisan ranetrace:test-analytics
```
