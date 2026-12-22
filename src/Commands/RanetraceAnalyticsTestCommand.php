<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Ranetrace\Laravel\Analytics\AnalyticsConfig;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Analytics\HumanProbabilityScorer;
use Ranetrace\Laravel\Analytics\Middleware\TrackPageVisit;
use Ranetrace\Laravel\Jobs\HandlePageVisitJob;
use Ranetrace\Laravel\Services\CaptureDispatcher;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\RunsFeatureTest;
use Ranetrace\Laravel\Support\SwitchConfig;

class RanetraceAnalyticsTestCommand extends Command
{
    use RunsFeatureTest;

    private const string TEST_PATH = '/ranetrace-test-analytics';

    /**
     * The headers desktop Chrome sends when a page is typed into the address
     * bar. The Sec-Fetch and client hint headers among them are what lift the
     * scorer's answer over `min_human_score`, the floor the middleware drops
     * a visit under.
     *
     * @var array<string, string>
     */
    private const array DESKTOP_CHROME_HEADERS = [
        'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
        'Accept-Language' => 'en-US,en;q=0.9',
        'Accept-Encoding' => 'gzip, deflate, br, zstd',
        'Connection' => 'keep-alive',
        'Upgrade-Insecure-Requests' => '1',
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-User' => '?1',
        'Sec-Fetch-Dest' => 'document',
        'Sec-CH-UA' => '"Chromium";v="140", "Not=A?Brand";v="24", "Google Chrome";v="140"',
        'Sec-CH-UA-Mobile' => '?0',
        'Sec-CH-UA-Platform' => '"macOS"',
    ];

    protected $signature = 'ranetrace:test-analytics';

    protected $description = 'Display website analytics configuration and usage instructions';

    public function handle(): int
    {
        $this->info('🔍 Ranetrace website analytics test');
        $this->newLine();

        $throttleSeconds = AnalyticsConfig::throttleSeconds();
        $excludedPaths = AnalyticsConfig::excludedPaths();

        // Display current configuration
        $this->line('📋 <fg=cyan>Current configuration:</>');
        $this->table(
            ['Setting', 'Value'],
            [
                ['Enabled', SwitchConfig::isOn('ranetrace.website_analytics.enabled') ? '✅ Yes' : '❌ No'],
                ['Queue enabled', SwitchConfig::isOn('ranetrace.website_analytics.queue') ? '✅ Yes' : '❌ No'],
                ['Queue name', BatchConfig::describeFeatureQueue('ranetrace.website_analytics')],
                ['Timeout', BatchConfig::timeoutSeconds('ranetrace.website_analytics.timeout').' seconds'],
                ['Throttle', $throttleSeconds > 0 ? $throttleSeconds.' seconds' : 'Off, every view counts'],
                ['User agent min length', AnalyticsConfig::minUserAgentLength()],
                ['User agent max length', AnalyticsConfig::maxUserAgentLength()],
                ['Minimum human score', AnalyticsConfig::minHumanScore()],
                ['Client hints required', SwitchConfig::isOn('ranetrace.website_analytics.bot_detection.require_client_hints')
                    ? '✅ From Chrome and Edge '.AnalyticsConfig::modernBrowserMinVersion()
                    : '❌ No'],
                ['Excluded paths', count($excludedPaths).' path(s)'],
                ['Visitor country from Cloudflare', SwitchConfig::isOn('ranetrace.website_analytics.country.enabled') ? '✅ Yes' : '❌ No'],
                ...$this->dataCenterRows(),
            ]
        );

        $this->newLine();

        $stop = $this->stopBeforeCapture('website_analytics', function (): void {
            $this->warn('⚠️  Website analytics is currently disabled.');
            $this->info('💡 To enable it, set in the environment that reports to Ranetrace (on a server, in its .env):');
            $this->line('   RANETRACE_WEBSITE_ANALYTICS_ENABLED=true');
            $this->newLine();
        });

        if ($stop !== null) {
            return $stop;
        }

        $this->info('✅ Website analytics is enabled and configured!');
        $this->newLine();

        // A synthetic browser request taken through the middleware's own
        // build step, so the test visit carries every key a real one does and
        // names the browser the way a real one is named.
        $request = $this->desktopChromeNavigation();

        $visitData = TrackPageVisit::buildVisitData($request, HumanProbabilityScorer::score($request));

        $buffered = $this->countBuffered('website_analytics', 'page_visits', function () use ($visitData): void {
            app(CaptureDispatcher::class)->dispatch(new HandlePageVisitJob($visitData), SwitchConfig::isOn('ranetrace.website_analytics.queue'));
        });

        if (! $this->reportCapturedOne('website_analytics', 'test page visit', $buffered)) {
            return self::FAILURE;
        }

        $this->newLine();

        // How it works
        $this->line('🚀 <fg=cyan>How it works:</>');
        $this->newLine();
        $this->line('Analytics are automatically tracked via middleware when enabled.');
        $this->line('The <fg=yellow>TrackPageVisit</> middleware is added to the <fg=cyan>web</> middleware group.');
        $this->newLine();

        // What gets tracked
        $this->line('📊 <fg=cyan>What gets tracked:</>');
        $this->table(
            ['Data point', 'Description'],
            [
                ['Path', 'The path of the page, with the route segments that hold a secret redacted'],
                ['Timestamp', 'When the visit occurred (ISO 8601)'],
                ['Referrer', 'Where the visitor came from'],
                ['Device type', 'mobile, tablet, desktop, or console'],
                ['Browser', 'Chrome, Firefox, Safari, Edge, etc.'],
                ['UTM parameters', 'source, medium, campaign, content, term'],
                ...(SwitchConfig::isOn('ranetrace.website_analytics.country.enabled')
                    ? [['Country', 'The two-letter code Cloudflare puts on the request, from a trusted proxy only']]
                    : []),
                ['Session ID (hashed)', 'HMAC-SHA256 (salted) for privacy'],
                ['User agent (hashed)', 'HMAC-SHA256 (salted) for privacy'],
                ['Human probability', 'Bot detection score (0-100, integer)'],
                ...(SwitchConfig::isOn('ranetrace.website_analytics.beacon.enabled')
                    ? [['Human verification', 'Whether the beacon on the page answered']]
                    : []),
            ]
        );

        $this->newLine();

        // Bot detection
        $this->line('🤖 <fg=cyan>Bot detection & filtering:</>');
        $this->table(
            ['Detection method', 'Description'],
            [
                ['User agent length', sprintf('Drops user agents under %d or over %d characters', AnalyticsConfig::minUserAgentLength(), AnalyticsConfig::maxUserAgentLength())],
                ['Suspicious patterns', 'Filters "test", "curl", "wget", "bot", etc.'],
                ['CrawlerDetect library', 'Detects 40+ known bots and crawlers'],
                ['Extra bot list', 'ChatGPT-User, ClaudeBot, Slackbot, Puppeteer, etc.'],
                ['Header validation', 'Requires Accept-Language, validates Accept header'],
                ['Human probability', 'Requests scored as "bot" are excluded'],
                ...(SwitchConfig::isOn('ranetrace.website_analytics.bot_detection.exclude_data_center_ips')
                    ? [['Data center addresses', 'Drops visits from the cloud data center networks on Ranetrace\'s list']]
                    : []),
            ]
        );

        $this->newLine();

        // Excluded paths
        if ($excludedPaths !== []) {
            $this->line('🚫 <fg=cyan>Excluded paths (visits to these are not tracked):</>');
            foreach ($excludedPaths as $path) {
                $this->line('   • /'.$path.'/*');
            }
            $this->newLine();
        }

        // Testing
        $this->line('🧪 <fg=cyan>Testing analytics:</>');
        $this->newLine();
        $this->line('1. Visit your website with a regular browser');
        $this->line('2. Navigate through different pages');
        $this->line('3. Check your Ranetrace dashboard to see the visits');
        $this->newLine();

        $this->line('<fg=yellow>Note:</> Analytics are tracked automatically, no code changes needed!');
        $this->newLine();

        // Privacy
        $this->line('🔒 <fg=cyan>Privacy features:</>');
        $this->table(
            ['Item', 'How it\'s handled'],
            [
                ['IP address', 'Not sent to Ranetrace (privacy-first)'],
                ['User agent', 'Hashed with HMAC-SHA256, salted (not stored raw)'],
                ['Session ID', 'HMAC-SHA256 of IP + UA + date (daily rotation, salted)'],
                ['Personal data', 'No personal information is collected'],
            ]
        );

        $this->newLine();

        // Configuration options
        $this->line('⚙️  <fg=cyan>Configuration options:</>');
        $this->newLine();
        $this->line('Set in the environment that reports to Ranetrace (on a server, in its <fg=yellow>.env</>):');
        $this->line('');
        $this->line('<fg=yellow># Enable/disable analytics');
        $this->line('RANETRACE_WEBSITE_ANALYTICS_ENABLED=true');
        $this->line('');
        $this->line('# Queue visits (recommended for performance)');
        $this->line('RANETRACE_WEBSITE_ANALYTICS_QUEUE=true');
        $this->line('');
        $this->line('# Throttle duplicate visits (seconds)');
        $this->line('RANETRACE_WEBSITE_ANALYTICS_THROTTLE_SECONDS=30');
        $this->line('');
        $this->line('# User agent validation');
        $this->line('RANETRACE_WEBSITE_ANALYTICS_UA_MIN_LENGTH=10');
        $this->line('RANETRACE_WEBSITE_ANALYTICS_UA_MAX_LENGTH=1000</>');
        $this->newLine();

        $this->line('Add to <fg=yellow>config/ranetrace.php</>:');
        $this->line('');
        $this->line("<fg=yellow>'website_analytics' => [");
        $this->line("    'excluded_paths' => [");
        $this->line("        'admin',      // Don't track /admin/*");
        $this->line("        'api',        // Don't track /api/*");
        $this->line("        'telescope',  // Don't track /telescope/*");
        $this->line('    ],');
        $this->line(']</>');

        return self::SUCCESS;
    }

    /**
     * Whether visits from data center addresses are dropped and, when they
     * are, which list this machine holds and which one the worker last
     * downloaded. The two are separate rows because they can differ: a
     * machine copies a download at its next page visit, and a download whose
     * version is the bundled snapshot's leaves the copy as it is.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function dataCenterRows(): array
    {
        if (! SwitchConfig::isOn('ranetrace.website_analytics.bot_detection.exclude_data_center_ips')) {
            return [['Exclude data center addresses', '❌ No']];
        }

        $list = DataCenterRanges::describe();
        $age = $this->describeAge((int) $list['age_seconds']);

        $description = match ($list['source']) {
            DataCenterRanges::SOURCE_DOWNLOADED => "Downloaded {$age} ago and copied to this machine",
            DataCenterRanges::SOURCE_BUNDLED_COPY => "The bundled snapshot, made {$age} ago and copied to this machine",
            DataCenterRanges::SOURCE_BUNDLED => "The bundled snapshot, made {$age} ago and read from the package (this machine has no copy yet)",
            DataCenterRanges::SOURCE_NONE => 'None, so no visit is dropped for its address',
        };

        if ($list['source'] !== DataCenterRanges::SOURCE_NONE) {
            $description .= sprintf(': version %s, %d IPv4 and %d IPv6 ranges', $list['version'], $list['ipv4_ranges'], $list['ipv6_ranges']);
        }

        $download = $list['downloaded'] === null
            ? 'None in the cache store yet (ranetrace:work downloads the list once a day)'
            : sprintf('Version %s, confirmed current %s ago', $list['downloaded']['version'], $this->describeAge($list['downloaded']['confirmed_seconds_ago']));

        return [
            ['Exclude data center addresses', '✅ Yes'],
            ['Data center list', $description],
            ['Last download of the list', $download],
        ];
    }

    private function describeAge(int $seconds): string
    {
        [$count, $unit] = match (true) {
            $seconds >= 2 * 86400 => [intdiv($seconds, 86400), 'day'],
            $seconds >= 2 * 3600 => [intdiv($seconds, 3600), 'hour'],
            default => [intdiv($seconds, 60), 'minute'],
        };

        return $count.' '.Str::plural($unit, $count);
    }

    /**
     * Only the scheme, host and port of `app.url` are used. An `app.url` that
     * names no host (empty, or written without a scheme) leaves the request on
     * the framework's default `http://localhost` rather than turning the host
     * into part of the path.
     */
    private function desktopChromeNavigation(): Request
    {
        $appUrl = parse_url((string) config('app.url'));
        $origin = '';

        if (is_array($appUrl) && isset($appUrl['host'])) {
            $origin = ($appUrl['scheme'] ?? 'http').'://'.$appUrl['host'];

            if (isset($appUrl['port'])) {
                $origin .= ':'.$appUrl['port'];
            }
        }

        $request = Request::create($origin.self::TEST_PATH);

        foreach (self::DESKTOP_CHROME_HEADERS as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }
}
