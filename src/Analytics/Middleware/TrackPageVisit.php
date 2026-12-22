<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Analytics\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Str;
use Jaybizzle\CrawlerDetect\CrawlerDetect;
use Ranetrace\Laravel\Analytics\AnalyticsConfig;
use Ranetrace\Laravel\Analytics\BotSignals;
use Ranetrace\Laravel\Analytics\Contracts\RequestFilter;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Analytics\HumanProbabilityScorer;
use Ranetrace\Laravel\Analytics\PageRequest;
use Ranetrace\Laravel\Analytics\VisitDataCollector;
use Ranetrace\Laravel\Jobs\HandlePageVisitJob;
use Ranetrace\Laravel\Ranetrace;
use Ranetrace\Laravel\Services\CaptureDispatcher;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\Core;
use Ranetrace\Laravel\Support\HourlyWarning;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Support\ScriptRoute;
use Ranetrace\Laravel\Support\SwitchConfig;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TrackPageVisit
{
    /**
     * Default bot/crawler user-agent substrings to filter. The middleware
     * matches case-insensitively (`mb_stripos`). Users can add their own via
     * `ranetrace.website_analytics.extra_bot_user_agents` (merged with these
     * defaults at request time).
     *
     * @var array<int, string>
     */
    protected const array DEFAULT_BOT_USER_AGENTS = [
        'SaaSHub',
        'Mozilla/5.0 (compatible; InternetMeasurement/1.0; +https://internet-measurement.com/)',
        'ALittle Client',
        'Applebot',
        'Baiduspider',
        'BingPreview',
        'Bytespider',
        'CCBot',
        'ChatGPT-User',
        'Claude-Web',
        'ClaudeBot',
        'DataForSeoBot',
        'DotBot',
        'Facebot',
        'facebookexternalhit',
        'GPTBot',
        'ia_archiver',
        'ImagesiftBot',
        'LinkedInBot',
        'MJ12bot',
        'PetalBot',
        'Pinterestbot',
        'SemrushBot',
        'Slackbot',
        'Slurp',
        'TelegramBot',
        'Twitterbot',
        'WhatsApp',
        'YandexBot',
        'Amazon CloudFront',
        'HeadlessChrome',
        'Puppeteer',
        'Playwright',
        'PhantomJS',
        'Electron',
        'Cypress',
        'nightwatch',
        'ZoominfoBot',
        'ahrefsbot',
        'DuckDuckBot',
        'Screaming Frog',
        'serpstatbot',
        'MojeekBot',
    ];

    /**
     * Headers a proxy adds when it forwards a request.
     *
     * @var list<string>
     */
    private const array FORWARDING_HEADERS = ['X-Forwarded-For', 'Forwarded', 'X-Real-IP'];

    /**
     * Held for an hour after the warning about an untrusted proxy.
     */
    private const string UNTRUSTED_PROXY_WARNING_CLAIM_KEY = 'ranetrace:data_center_ranges:untrusted_proxy_warned';

    /**
     * Held for an hour after the warning about a listed address that may be a
     * proxy.
     */
    private const string LISTED_PROXY_WARNING_CLAIM_KEY = 'ranetrace:data_center_ranges:listed_proxy_warned';

    /**
     * Held for an hour after the warning about a request filter that cannot
     * be used, one for each cause.
     */
    private const string MISSING_FILTER_WARNING_CLAIM_KEY = 'ranetrace:request_filter:missing_warned';

    private const string WRONG_FILTER_TYPE_WARNING_CLAIM_KEY = 'ranetrace:request_filter:wrong_type_warned';

    /**
     * Per-worker cache of the CrawlerDetect instance: the library's internal
     * data structures are non-trivial to construct, and the middleware runs on
     * every request. One instance per worker is plenty.
     */
    private static ?CrawlerDetect $crawlerDetect = null;

    /**
     * The visit a request produces, before any beacon handle is added.
     *
     * Public so `ranetrace:test-analytics` builds its test visit through this
     * same step: a key added here reaches the test visit too.
     *
     * @param  array{score: int, reasons: array<int, string>}  $humanScore  The answer of HumanProbabilityScorer::score() for the same request.
     * @return array<string, mixed>
     */
    public static function buildVisitData(Request $request, array $humanScore): array
    {
        $visitData = VisitDataCollector::collect($request);
        $visitData['human_probability_score'] = $humanScore['score'];
        $visitData['human_probability_reasons'] = $humanScore['reasons'];

        return $visitData;
    }

    public function handle(Request $request, Closure $next): Response
    {
        // The middleware sits in every web request's path. It MUST NEVER throw
        // back into the host application, since a failure here would 500 every
        // page. Per the package's Core Rule, capture is wrapped and the
        // request continues regardless.
        try {
            $this->captureVisit($request);
        } catch (Throwable $e) {
            InternalLogger::error('Failed to capture page visit', [
                'exception' => $e->getMessage(),
            ]);
        }

        return $next($request);
    }

    /**
     * Decide whether the request is a trackable page view and, if so, buffer it.
     *
     * The skips below fall into two groups, deliberately kept apart:
     *
     * - Correctness/safety skips (this method, in code): rules the package owns
     *   and must be able to fix for every installation. They are NOT expressed
     *   as `excluded_paths` entries, because a published config freezes that
     *   list (the service provider takes a published list whole), so anything
     *   added there upstream never reaches an app that published the config.
     * - App-owned preferences (`website_analytics.excluded_paths`): which of
     *   *their* sections a host does not want in analytics. Editable, and the
     *   package never depends on an entry being present.
     */
    private function captureVisit(Request $request): void
    {
        if (! Ranetrace::isCaptureEnabled('website_analytics')) {
            return;
        }

        // Page-view analytics is GET-only by design. This structurally excludes
        // form submissions, broadcasting/auth calls and Livewire updates
        // without relying on any path matching. Background requests that are
        // GETs as well are told apart by their headers, in PageRequest.
        if (! $request->isMethod('GET')) {
            return;
        }

        // Defense-in-depth for Livewire GETs: Livewire 4 serves its endpoint
        // from /livewire-{hash}/update (the hash derives from APP_KEY), so no
        // static path can match it. The header is read directly because this
        // package does not depend on Livewire and must never reference its
        // classes.
        if ($request->headers->has('X-Livewire')) {
            return;
        }

        if ($this->isRanetraceDashboardRequest($request)) {
            return;
        }

        $userAgent = $request->userAgent();
        if (! $userAgent) {
            return;
        }

        if ($request->header('X-Client-Mode') === 'passive') {
            return;
        }

        // decodedPath(), not path(): the router matches on the rawurldecoded
        // path, so `/%61dmin/users` reaches the `admin` handler while
        // `$request->path()` still reports `%61dmin/users` and would miss the
        // exclusion. Both are already trimmed of a leading slash.
        $firstSegment = mb_strtolower(explode('/', $request->decodedPath())[0], encoding: 'UTF-8');

        if (in_array($firstSegment, AnalyticsConfig::excludedPaths(), true)) {
            return;
        }

        if ($this->requestFilter()?->shouldSkip($request)) {
            return;
        }

        $userAgentLength = mb_strlen($userAgent, encoding: 'UTF-8');
        if ($userAgentLength < AnalyticsConfig::minUserAgentLength() || $userAgentLength > AnalyticsConfig::maxUserAgentLength()) {
            return;
        }

        if (BotSignals::suspiciousPatternIn($userAgent) !== null) {
            return;
        }

        // CrawlerDetect is cached per-worker: its internal data structures
        // are non-trivial to construct and this runs on every request.
        self::$crawlerDetect ??= new CrawlerDetect;
        if (self::$crawlerDetect->isCrawler($userAgent)) {
            return;
        }

        $extraBots = array_merge(
            self::DEFAULT_BOT_USER_AGENTS,
            AnalyticsConfig::extraBotUserAgents(),
        );

        foreach ($extraBots as $botUserAgent) {
            if (mb_stripos($userAgent, $botUserAgent, encoding: 'UTF-8') !== false) {
                return;
            }
        }

        // A user agent claiming a recent Chromium build that sends none of the
        // headers such a build always emits (Sec-Fetch-* / Sec-CH-UA) is almost
        // certainly a spoofed HTTP client. Reject it before scoring.
        if ($this->claimsModernChromiumWithoutClientHints($request, $userAgent)) {
            return;
        }

        // Real browsers almost always send Accept-Language, and only a request
        // for a page is a visit. Checked before scoring, which counts the
        // request towards the frequency penalty of its address: a page's own
        // background requests would otherwise cost the next page view its visit.
        if (! $request->header('Accept-Language') || ! PageRequest::isForPage($request)) {
            return;
        }

        $humanScore = HumanProbabilityScorer::score($request);

        if ($humanScore['score'] < AnalyticsConfig::minHumanScore()) {
            return;
        }

        // Last, so the list is read only for a request every other filter let
        // through: a headless browser in a cloud data center passes them all.
        if (SwitchConfig::isOn('ranetrace.website_analytics.bot_detection.exclude_data_center_ips')) {
            if ($this->seemsBehindUntrustedProxy($request)) {
                $this->warnAboutUntrustedProxy();
            } elseif ($this->comesFromDataCenter($request)) {
                return;
            }
        }

        $visitData = self::buildVisitData($request, $humanScore);

        // Throttle to one capture per IP + user agent + path per
        // throttle_seconds window. Cache::add is atomic (put-if-absent), so
        // concurrent requests can't both pass a check-then-set race. The key is
        // NOT time-bucketed: the TTL alone defines the window, so
        // throttle_seconds works for any value (a minute bucket would silently
        // cap it at ~60s).
        // The collector reports a decoded path, which is what makes this key
        // sound: `/login`, `/%6Cogin` and `/%6cogin` all route to the same
        // handler and share ONE bucket, where keying on the raw request line
        // would hand an attacker an unlimited supply of distinct keys for a
        // single URL.
        // The user-agent hash separates devices behind one IP: an office or a
        // mobile carrier's NAT puts many people on one address, and keyed on
        // IP + path alone, everyone opening the same page within the window
        // would count as one visit. One device reloading still sends the same user
        // agent, so a reload still counts once. The collector's salted hash is
        // reused rather than the raw header being hashed again here.
        // The whole key is hashed with that salt as well: the other two parts
        // travel with the visit, so an unsalted hash would give the address
        // away to anyone trying every IPv4 address against it.
        $cacheKey = 'ranetrace:visit:'.Core::fingerprints()->hash(
            $request->ip().'|'.
            $visitData['user_agent_hash'].'|'.
            $visitData['path']
        );

        // A store refuses to add a key that has already expired, so a window of
        // zero has to skip the throttle rather than reach it.
        $throttleSeconds = AnalyticsConfig::throttleSeconds();

        if ($throttleSeconds > 0 && ! BatchConfig::cacheStore()->add($cacheKey, true, now()->addSeconds($throttleSeconds))) {
            return;
        }

        $this->dispatchVisit($request, $visitData);
    }

    /**
     * The host's own request filter, or null when none is configured or the
     * configured one cannot be used. A filter that cannot be used is reported
     * rather than thrown: a mistake in it must not cost the visit.
     */
    private function requestFilter(): ?RequestFilter
    {
        $filterClass = config('ranetrace.website_analytics.request_filter');

        if (! $filterClass) {
            return null;
        }

        if (! is_string($filterClass) || ! class_exists($filterClass)) {
            HourlyWarning::write(
                self::MISSING_FILTER_WARNING_CLAIM_KEY,
                'Configured request_filter is not a class that exists; ignoring it',
                ['filter' => is_string($filterClass) ? $filterClass : get_debug_type($filterClass)],
            );

            return null;
        }

        $filter = app($filterClass);

        if (! $filter instanceof RequestFilter) {
            HourlyWarning::write(
                self::WRONG_FILTER_TYPE_WARNING_CLAIM_KEY,
                'Configured request_filter does not implement RequestFilter; ignoring it',
                ['filter' => $filterClass],
            );

            return null;
        }

        return $filter;
    }

    /**
     * Dispatch the captured visit, and when the human-verification beacon is
     * enabled, give this view a token for the beacon to post back.
     *
     * The mechanism is one delayed job and one cache key. The job is delayed by
     * `beacon.wait_seconds`, the beacon endpoint marks the token as seen while
     * it waits, and the job reads that mark to decide `verified_human`. The
     * visit is sent either way, so a browser that never answers costs a flag
     * rather than a visit.
     *
     * The job reads a MARK rather than the visit being parked and sent by
     * whoever gets to it first. A parked visit needs a store holding every
     * pending visit, a lock so the beacon and a sweep cannot send the same one
     * twice, and a sweep to flush the ones whose beacon never arrived. A mark
     * needs one cache key with a TTL, and nothing has to be swept.
     *
     * @param  array<string, mixed>  $visitData
     */
    private function dispatchVisit(Request $request, array $visitData): void
    {
        $captures = app(CaptureDispatcher::class);
        $job = new HandlePageVisitJob($visitData);

        // With the beacon on, three paths still lead to a visit that carries no
        // `verified_human` field at all, rather than a false one, and to a view
        // with no token (so the directive renders no beacon for it). In each of
        // them no beacon can answer while the visit is held:
        //
        // - `website_analytics.queue` is off: the job runs inline, before the
        //   response has even left the server.
        // - the connection the job goes to runs jobs at once (`sync`, and
        //   `deferred` and `background`, which inherit its `later()` and so
        //   ignore the delay): the job would read an absent mark every time
        //   and report every visit unverified.
        // - the route the beacon posts to is not registered, as with a route
        //   cache built before analytics was switched on: the page then
        //   carries no beacon.
        //
        // A fourth case cannot be seen from here: a connection that only turns
        // out not to delay once the job lands (a failover falling through to
        // `deferred`). The job catches that one itself, from `held_until`.
        if (! SwitchConfig::isOn('ranetrace.website_analytics.queue')) {
            $captures->dispatch($job, isQueued: false);

            return;
        }

        $isHeld = SwitchConfig::isOn('ranetrace.website_analytics.beacon.enabled')
            && $this->canHoldVisit($job)
            && ScriptRoute::isRegistered('ranetrace.analytics.verify');

        if (! $isHeld) {
            // Dispatched onto the host's own connection even when it runs jobs
            // at once, so `deferred` and `background` keep their semantics.
            $captures->dispatch($job, isQueued: true);

            return;
        }

        $token = (string) Str::uuid();

        // The `@ranetraceErrorTracking` directive reads this attribute to
        // render the beacon for this view.
        $request->attributes->set('ranetrace_view_token', $token);

        // One instant for both the delay and the moment the job is told the
        // hold ends, so a job the queue released on time never looks early.
        $heldUntil = now()->addSeconds(AnalyticsConfig::beaconWaitSeconds());

        $visitData['verified_human'] = false;
        $visitData['view_token'] = $token;

        // A local handle like the token, never a field: the job compares it with
        // the clock to tell a run the connection did not delay (a failover that
        // fell through to a target that runs jobs at once) from a beacon that
        // never came. See HandlePageVisitJob::handle().
        $visitData['held_until'] = $heldUntil->getTimestamp();

        $captures->dispatch((new HandlePageVisitJob($visitData))->delay($heldUntil), isQueued: true);
    }

    /**
     * Whether the connection the visit job will be dispatched on honours a
     * delay, which is what the beacon needs to have time to answer.
     *
     * The connection is resolved the way the bus dispatcher resolves it, by
     * `BatchConfig::jobConnectionName()`, which follows a queue route the host
     * registered for the job. The check is on the resolved instance rather
     * than on the configured driver name, because `DeferredQueue` and
     * `BackgroundQueue` both extend `SyncQueue` and inherit the `later()` that
     * ignores the delay, so one instanceof also covers any future driver built
     * the same way. Resolving is not an extra cost: the queue manager caches
     * the instance and the dispatch reuses it, and a connection that cannot be
     * resolved would have failed the dispatch anyway (inside the capture
     * try/catch in handle()).
     *
     * This is decided before the dispatch, so it can only judge what the
     * connection is, not where a job will land. A `failover` connection
     * resolves to FailoverQueue and passes, yet when its first target is down
     * the job falls through to a later one, and Laravel's own stock failover
     * ends in `deferred`. The backstop for such connections, whose delay
     * cannot be known up front, is in the job: it compares `held_until` with
     * the clock and sends a visit it ran early with no `verified_human` field.
     * This check stays because it is what keeps a beacon off the page on a
     * connection that is known never to delay.
     */
    private function canHoldVisit(HandlePageVisitJob $job): bool
    {
        return ! app('queue')->connection(BatchConfig::jobConnectionName($job)) instanceof SyncQueue;
    }

    /**
     * Whether `$request->ip()` is most likely a proxy's address rather than
     * the visitor's, in which case the data center check is skipped and the
     * visit counted.
     *
     * A request that did not come from a trusted proxy but carries a
     * forwarding header was most likely forwarded by a proxy or load balancer
     * the application does not trust, so `$request->ip()` is that proxy. Such
     * a proxy often runs on a cloud network on the list (CloudFront and API
     * Gateway share AWS's ranges, and a load balancer on Azure, Hetzner or
     * DigitalOcean is no different), and the check would then drop every
     * visit of the application. Skipping it has a known cost: a bot that sends
     * one of these headers straight to an application without a proxy passes
     * this filter. That harm is smaller than dropping every visit of an
     * application whose trusted proxies are not configured.
     */
    private function seemsBehindUntrustedProxy(Request $request): bool
    {
        if ($request->isFromTrustedProxy()) {
            return false;
        }

        foreach (self::FORWARDING_HEADERS as $header) {
            if ($request->headers->has($header)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every address the request may have come from is in a data
     * center.
     *
     * `$request->ips()` holds one address, unless a trusted proxy forwarded
     * more than one that the application does not trust. The nearest of
     * those, which is `$request->ip()`, may then be a proxy the application
     * was never told to trust rather than the visitor: Google Cloud's load
     * balancer writes its own address after the visitor's, and so does a CDN
     * in front of a trusted load balancer. Such a proxy runs on a listed
     * network, so judging the visit by it alone would drop every visit of
     * the application. A visit is left out only when all of them are listed,
     * which still catches a bot in a data center behind such a proxy.
     *
     * A request whose nearest address is listed while another is not is
     * counted, with a warning: it is that proxy with a visitor behind it, or
     * a bot in a data center that put an address of its own in the forwarding
     * header, and the two look the same. Letting that bot pass is the cost,
     * the one `seemsBehindUntrustedProxy()` names.
     */
    private function comesFromDataCenter(Request $request): bool
    {
        $addresses = $request->ips();

        if (! DataCenterRanges::contains(array_shift($addresses))) {
            return false;
        }

        if (array_all($addresses, static fn (?string $address): bool => DataCenterRanges::contains($address))) {
            return true;
        }

        $this->warnAboutListedProxy();

        return false;
    }

    private function warnAboutListedProxy(): void
    {
        HourlyWarning::write(
            self::LISTED_PROXY_WARNING_CLAIM_KEY,
            'A trusted proxy forwarded more than one address the application does not trust, and the nearest is in a data center while another is not, so the visit was counted. If the nearest is a proxy in front of the application, add it to the trusted proxies: until then every visitor behind it is seen under its address. A bot that adds an address of its own to the forwarding header looks the same',
        );
    }

    private function warnAboutUntrustedProxy(): void
    {
        HourlyWarning::write(
            self::UNTRUSTED_PROXY_WARNING_CLAIM_KEY,
            'A request carried a forwarding header without coming from a trusted proxy, so its address was not checked against the data center list. If the application sits behind a proxy, configure its trusted proxies. A visitor behind a proxy of their own sends such a header too',
        );
    }

    /**
     * Whether the request targets Ranetrace's own diagnostics dashboard.
     *
     * The dashboard prefix is configurable, so it cannot be expressed as a
     * static `excluded_paths` entry. The route-name check is the primary
     * signal (this runs as `web` group middleware, so the route is already
     * resolved) and the path comparison covers edge wiring where no route
     * matched. When a dashboard domain is configured, the path comparison only
     * applies on that host: the same path on the main domain is a legitimate
     * page of the host application.
     */
    private function isRanetraceDashboardRequest(Request $request): bool
    {
        if ($request->routeIs('ranetrace.*')) {
            return true;
        }

        $prefix = mb_trim((string) config('ranetrace.dashboard.path', 'ranetrace'), '/', encoding: 'UTF-8');

        if ($prefix === '') {
            return false;
        }

        $domain = config('ranetrace.dashboard.domain');

        if (is_string($domain) && $domain !== '' && $request->getHost() !== $domain) {
            return false;
        }

        return $request->is($prefix) || $request->is($prefix.'/*');
    }

    /**
     * Detect a spoofed modern-Chromium request: the user agent claims a recent
     * Chrome or Edge build, but the request carries none of the fetch-metadata
     * (Sec-Fetch-*) or User-Agent Client Hint (Sec-CH-UA) headers those builds
     * always send. Real browsers emit at least one of these on a navigation, so
     * their total absence on a recent-Chromium claim is a high-confidence sign
     * of an HTTP client wearing a fake user agent.
     *
     * Controlled by `website_analytics.bot_detection.*`. Scoped to Chrome/Edge
     * at or above `modern_browser_min_version` to avoid penalising older or
     * non-Chromium browsers that legitimately omit these headers.
     */
    private function claimsModernChromiumWithoutClientHints(Request $request, string $userAgent): bool
    {
        if (! SwitchConfig::isOn('ranetrace.website_analytics.bot_detection.require_client_hints')) {
            return false;
        }

        // `Edg/` is Chromium-based Edge; Chrome reports `Chrome/`.
        if (! preg_match('/(?:Chrome|Edg)\/(\d+)/', $userAgent, $matches)) {
            return false;
        }

        if ((int) $matches[1] < AnalyticsConfig::modernBrowserMinVersion()) {
            return false;
        }

        $hasFetchMetadata = $request->header('sec-fetch-site')
            || $request->header('sec-fetch-mode')
            || $request->header('sec-fetch-dest');

        $hasClientHints = (bool) $request->header('sec-ch-ua');

        return ! $hasFetchMetadata && ! $hasClientHints;
    }
}
