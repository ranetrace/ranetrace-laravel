# Ranetrace for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/ranetrace/ranetrace-laravel.svg?style=flat-square)](https://packagist.org/packages/ranetrace/ranetrace-laravel)
[![Total Downloads](https://img.shields.io/packagist/dt/ranetrace/ranetrace-laravel.svg?style=flat-square)](https://packagist.org/packages/ranetrace/ranetrace-laravel)

Ranetrace watches your production apps from both sides and tells you what needs your attention, why it matters, and what to do. This package is the inside half for Laravel applications: it captures what happens in your app and sends it to Ranetrace.

- Errors, with the context you need to fix them, including the JavaScript errors on your site's frontend
- Centralized logging, and events for the moments that matter to you, such as a sale or a sign-up
- Privacy-first website analytics: no cookies, no fingerprinting, no consent banner, and an optional beacon that sends one opaque token and nothing else; visitors are identified only by salted, one-way hashes (never raw identifiers, never across sites)

The outside half needs no package: Ranetrace checks uptime, performance, certificates, domain and DNS, Lighthouse scores and broken links from your site's URL alone. Built in Europe, and it collects only what's necessary. Read more on the [Ranetrace website](https://ranetrace.com).

Not on Laravel? [ranetrace/ranetrace-php](https://github.com/ranetrace/ranetrace-php) brings the same capture to any PHP application.

## Installation

Install the package via Composer:

```bash
composer require ranetrace/ranetrace-laravel
```

Add your Ranetrace key to the environment that reports to Ranetrace (on a server, its `.env`):

```env
RANETRACE_KEY=your-key-here
```

Check that the API accepts it:

```bash
php artisan ranetrace:test
```

It prints your configuration, then sends one test error and one test event straight to the API and says what the API answered to each. It fails when the API accepted neither. The two test items stay on your website.

Optionally publish the config file:

```bash
php artisan vendor:publish --tag="ranetrace-laravel-config"
```

### Schedule the work command

Captured items (errors, events, logs, page visits, JS errors) are buffered locally and sent to Ranetrace in batches by the `ranetrace:work` artisan command. Add it to your scheduler:

```php
// In your scheduler (routes/console.php)
Schedule::command('ranetrace:work')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();
```

The `5` is the lock's expiry in minutes. Keep it: without an expiry, a run that is killed before it can release the lock (a deploy that stops the container, an out-of-memory kill) holds it for Laravel's 24 hour default, and nothing is sent in that time. `php artisan ranetrace:status` warns when your line still has that default, and when the lock is held while buffered items wait unsent, which means it looks stuck: `php artisan schedule:clear-cache` releases it.

> **Don't skip this step.** Without it, buffered telemetry never reaches Ranetrace. Run `php artisan ranetrace:status` at any time to verify health and see whether buffers are draining.

The command also tells Ranetrace that it runs. It sends nothing while every buffer is empty, so a quiet application and one whose worker stopped would look the same. Each run therefore queues a heartbeat, at most one every 5 minutes: a small request with the SDK's name and this package's version, and nothing else. It travels through the queue like your data, so it stops when the scheduler stops, when the queue worker stops or when the key is rejected. After 30 minutes without a heartbeat Ranetrace shows the application as stopped reporting and alerts you. There is nothing to set up.

`php artisan down` stops Laravel's scheduler and its queue workers, so an application in maintenance mode sends no heartbeat. For maintenance that takes longer than 30 minutes, open a maintenance window in Ranetrace first: the alert is held while it is open.

## Usage

### Error tracking

Wire Ranetrace into Laravel's exception handling in `bootstrap/app.php`:

```php
use Illuminate\Foundation\Configuration\Exceptions;
use Ranetrace\Laravel\Facades\Ranetrace;

return Application::configure(basePath: dirname(__DIR__))
    // ...
    ->withExceptions(function (Exceptions $exceptions) {
        Ranetrace::handles($exceptions);
    })
    ->create();
```

That's it: every unhandled exception is now reported to your Ranetrace dashboard (alongside Laravel's normal logging). You can also capture exceptions in-flow:

```php
use Ranetrace\Laravel\Facades\Ranetrace;

try {
    // ...
} catch (Throwable $e) {
    Ranetrace::report($e);
    throw $e;
}
```

Test your setup with:

```bash
php artisan ranetrace:test-errors
```

#### Source lines leave your app by default

Each error carries a few lines of your source code: five lines either side of the line that threw, and of each stack frame in your own code. Every line is secret-scrubbed first, a window at a time so a secret that spans lines is caught. Scrubbing catches a secret under a sensitive key, passed to a call whose name says so (`setApiKey('...')`) or passed to a known credential-taking call such as `new PDO($dsn, 'root', 'hunter2')`, `mysqli_connect(...)` or `Http::withBasicAuth(...)`. Four kinds of secret are recognised by their value alone, in source lines as in messages, log context and event properties: the password in a URL (`pgsql://app:secret@db/app` arrives as `pgsql://app:[REDACTED]@db/app`), a token whose prefix says it is a credential, such as a Stripe `sk_live_` key, an AWS `AKIA` key id, a GitHub `ghp_` token or a JWT, a Telegram bot token, on its own or in the path of a Bot API URL (`https://api.telegram.org/bot[REDACTED]/sendMessage`), and the secret part of a Slack or Discord incoming webhook URL (`https://hooks.slack.com/services/[REDACTED]`). The last two are what an HTTP client puts in the message of a failed request, so a notification that fails to send does not report its own credential. Scrubbing does not catch a credential passed by position to any other call, such as your own `connect($host, 'root', 'hunter2')`, or a secret under a name it does not know, such as `$pin = '4821'`: add such names to `ranetrace.scrubbing.extra_keys`. The frames never carry argument values (the text trace is PHP's own `getTraceAsString()`, which shows shortened ones unless `zend.exception_ignore_args` is on). Frames in `vendor` carry no source. A frame in a compiled Blade view shows the template you wrote, with its line and its lines, rather than the compiled file under `storage/framework/views`. Previous exceptions travel with the error, each with its own throw site and frames.

To keep every source line inside your application, set:

```env
RANETRACE_ERRORS_CAPTURE_SOURCE=false
```

The stack frames still travel, as file, line, class and function, without the lines around them.

### JavaScript error tracking

1. Enable it in your `.env`:

```env
RANETRACE_JAVASCRIPT_ERRORS_ENABLED=true
```

2. Add the Blade directive to your layout:

```blade
<body>
    @yield('content')

    @ranetraceErrorTracking
</body>
```

The directive injects a small script that captures `window.onerror`, unhandled promise rejections, and (optionally) `console.error` calls. It also collects breadcrumbs for clicks, form submissions, and XHR/fetch activity to give you context around each error.

You can also capture errors manually:

```javascript
window.Ranetrace.captureError(error, { payment_amount: amount });
```

### Event tracking

Track custom events with a privacy-first approach: no IP addresses are stored, user agents are hashed, and session IDs rotate daily.

```php
use Ranetrace\Laravel\Facades\Ranetrace;

Ranetrace::trackEvent('button_clicked', [
    'button_id' => 'header-cta',
    'page' => 'homepage'
]);
```

E-commerce helpers are available via the `RanetraceEvents` facade:

```php
use Ranetrace\Laravel\Facades\RanetraceEvents;

RanetraceEvents::sale(
    orderId: 'ORDER-456',
    totalAmount: 89.97,
    products: [['id' => 'PROD-123', 'name' => 'Widget', 'price' => 29.99, 'quantity' => 3]],
    currency: 'USD'
);
```

Test your setup with:

```bash
php artisan ranetrace:test-events
```

### Centralized logging

Enable it in your `.env`:

```env
RANETRACE_LOGGING_ENABLED=true
```

The package always registers a `ranetrace` log channel, so no `config/logging.php` edit is required to define it. It stays inert until logging is enabled, so you can add it to your existing log stack right away to route application logs to both your normal destination and Ranetrace:

```php
// config/logging.php
'channels' => [
    'stack' => [
        'driver' => 'stack',
        'channels' => [...explode(',', (string) env('LOG_STACK', 'single')), 'ranetrace'],
        'ignore_exceptions' => false,
    ],
],
```

That is Laravel's own `stack` channel with `'ranetrace'` appended, so the channels `LOG_STACK` names in each environment keep receiving the log.

By default the package captures `notice` and above. Tune via `RANETRACE_LOGGING_LEVEL`.

Test your setup with:

```bash
php artisan ranetrace:test-logging
```

### Website analytics

Enable it in your `.env`:

```env
RANETRACE_WEBSITE_ANALYTICS_ENABLED=true
```

The `TrackPageVisit` middleware is automatically added to the `web` middleware group. It applies extensive bot and crawler filtering before sending visits to your Ranetrace dashboard. No code changes needed.

Analytics stays privacy-first: no cookies, no fingerprinting, and nothing that needs a consent banner.

#### Counting only real browsers

Server-side filtering can only read what a request claims about itself. Turn the human-verification beacon on and Ranetrace counts only the visits a real, visible browser actually rendered, and tells you how many it kept out:

```env
RANETRACE_WEBSITE_ANALYTICS_BEACON_ENABLED=true
```

Keep the `@ranetraceErrorTracking` directive just before `</body>` in your layout: it renders the beacon too, so a layout that already has it needs nothing else. The beacon posts one opaque token and nothing else, which is why it needs no consent banner.

Three things to know before turning it on:

- It needs a real queue connection. The visit job waits a few seconds for the beacon, and `sync`, `deferred` and `background` connections cannot hold it, so there the visit is sent with no `verified_human` field (not a false one) and the page gets no beacon. The same goes for `RANETRACE_WEBSITE_ANALYTICS_QUEUE=false`. A `failover` connection that falls through to one of those is caught in the job, which carries the moment its hold ends (`held_until`), and its visit is sent without the flag too.
- Keep it off behind a full-page cache (Cloudflare cache-everything, a static export). The token is printed into the HTML, so a cached page hands the same token to every visitor.
- The beacon fires on the first painted frame (`RANETRACE_WEBSITE_ANALYTICS_BEACON_DELAY_MS` defaults to 0). A hidden page posts once it is shown, and leaving a page that was seen posts too. One gap remains: a page opened in a background tab and first looked at after `RANETRACE_WEBSITE_ANALYTICS_BEACON_WAIT_SECONDS` (default 15) is reported unverified, because its visit has already been sent.

See the [Ranetrace website](https://ranetrace.com) for dashboard setup and configuration details.

## MCP server

Ranetrace hosts an MCP server so an agent can investigate errors and read your website's monitor verdicts without leaving the editor. It runs on Ranetrace, not in your application, so there is nothing to install and nothing to keep running.

### Connect your agent

Give your MCP client the server URL. The client asks Ranetrace for access, your browser opens, and you approve the connection there. There is no secret to copy, and nothing goes into your application's environment:

```bash
claude mcp add --transport http ranetrace https://api.ranetrace.com/mcp
claude mcp login ranetrace
```

In Claude Code the first command saves the server, and the login opens your browser to approve the connection.

On claude.ai, add that same URL as a custom connector. Cursor and VS Code are configured from a file, and each reads its own shape. Neither needs an `Authorization` header, because the client runs the approval.

Cursor, in `~/.cursor/mcp.json` or in `.cursor/mcp.json` in a project:

```json
{
  "mcpServers": {
    "ranetrace": {
      "url": "https://api.ranetrace.com/mcp"
    }
  }
}
```

VS Code, in `~/.copilot/mcp-config.json` or in `.mcp.json` at the root of a workspace:

```json
{
  "mcpServers": {
    "ranetrace": {
      "type": "http",
      "url": "https://api.ranetrace.com/mcp",
      "tools": ["*"]
    }
  }
}
```

### What you approve

The approval screen asks two things: which one of your websites the connection is for, and whether the agent may write. The connection reaches that one site and nothing else in your account.

Write actions are off unless you turn them on. A read-only connection can read your errors, monitors, notes, notification rules and the names of your notification channels, and the tools that change anything are not offered to it at all. Allow write actions and it can also resolve, ignore and delete errors, write notes, change your notification rules, and add the website to your notification channels or take it off them.

Every connection you have approved is listed under agent connections in your Ranetrace account, at `/user/profile/connections`, where you can see what each one reaches and revoke it. The instructions for connecting an agent live on that page too.

A machine with no browser, a script or a custom agent on a server, can use the device flow instead: it shows you a short code, you enter it at `https://app.ranetrace.com/oauth/device` on a device you are signed in on, and the same approval screen appears there.

### MCP tokens are retired

Before connections, an agent was handed a static MCP token and sent it as a bearer header. Those tokens are no longer accepted. A client that still sends one gets a 401 with `error_code: MCP_OAUTH_REQUIRED` and a message telling it to remove the header and reconnect over OAuth, the way above.

The MCP credential is separate from `RANETRACE_KEY`, and nothing about the key changes. The key sends captured data in and lives on every production server; the connection reads data back out and belongs to the MCP client.

### The local MCP server has been removed

Before the hosted server existed, this package shipped its own MCP server, registered when `laravel/mcp` was installed and `RANETRACE_MCP_TOKEN` was set. That server, its tools and the `ranetrace.mcp` config block are gone.

Moving over is one line of client config: point the client at `https://api.ranetrace.com/mcp` with the first command above and approve it in the browser. You can then drop `RANETRACE_MCP_TOKEN` from your `.env` and `laravel/mcp` from your application, if nothing else needs them.

### What the tools answer

- Errors: search and investigate with filtering, full error details, statistics, activity, investigation notes, and error state (resolve, ignore, snooze, delete, restore).
- Monitors: which of your monitors needs a look (uptime, performance, Lighthouse, certificate, domain, broken links and DNS, and port scan when you have that beta), and the detail behind any one of them except port scan. Sitemap and blocklist monitoring are not reported.
- Maintenance windows: whether one is open or upcoming, and which downtime was planned. A connection that may write can start a window before a deploy and end it afterwards, so the downtime sends no alert and stays out of your uptime.

Every monitor tool answers verdict first: what we found, why it matters, what to do, the same guidance you read on the dashboard, with the raw measurements following as its evidence.

## Health check

The package gives you two ways to see what it's doing locally: a CLI command and an in-app dashboard. Both read the same underlying diagnostics, so they can never disagree.

### Status command

At any time, from the terminal:

```bash
php artisan ranetrace:status
```

Reports overall health, configured features, buffer sizes, pause states (if the API has rate-limited you), and recent failed jobs, both as formatted output and via `--json` for monitoring integrations. When the dashboard is enabled, it also prints a one-line link to it.

Overall health, `healthy` in `--json`, is what the dashboard's badge shows too. It is false when an enabled installation has no ingest key, when everything is paused, when a buffer is at 80 percent of its capacity, when a drain is stalled (a buffer holds an item older than ten minutes and no batch of that type was sent in that time), when a paused feature has waited longer than its pause explains, or when ten or more Ranetrace jobs failed in the last 24 hours. A pause the API asked for, after a 403, 413, 422 or 429, excuses its feature for 30 minutes, measured the same way. A pause set after the batch job's own retries, after a network failure or a server error, excuses nothing beyond the ten minutes. In `--json`, `drain.stalled` lists the stalled features that are not paused, and `drain.paused_stalled` the paused ones that have waited too long.

It also reads your schedule and lists each `ranetrace:work` entry with its overlap lock. It warns when the worker is not in the schedule and no batch was sent in the last ten minutes, when a lock keeps Laravel's 24 hour default expiry, and when a lock is held while buffered items wait unsent, which means it looks stuck. In `--json` these are the `schedule` key's `warnings`: `not_scheduled`, `default_lock_expiry` and `lock_stuck`. The dashboard cannot show this part, because Laravel defines the schedule only in console processes.

It shows when Ranetrace last accepted a heartbeat, `heartbeat.last_sent` in `--json` (a Unix timestamp, or null when none was accepted yet). That is information only and does not change `healthy`.

### Diagnostics dashboard

An in-app health page at `/ranetrace`, in the spirit of Laravel Horizon and Pulse. It shows whether *your* installation is correctly wired up and data is flowing: a configuration snapshot, misconfiguration checks (missing API key, volatile cache driver, stalled worker, near-capacity buffers, and more), pipeline buffers, pauses, failed jobs, a tail of the internal log, and the routes/middleware the package actually registered. Its header also says when Ranetrace last accepted a heartbeat, as information only. It links out to the hosted Ranetrace dashboard for the captured data itself.

It is read-only, makes no outbound calls, and degrades gracefully: a failing cache or database renders a degraded panel rather than throwing into your app.

**Access is local-only by default.** Exactly like Horizon, Pulse, and Telescope, the dashboard is not reachable outside the `local` environment until you explicitly grant access. Define the `viewRanetrace` gate in `app/Providers/AppServiceProvider.php`:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('viewRanetrace', function ($user) {
    return in_array($user->email, [
        'admin@example.com',
    ]);
});
```

The dashboard is configurable in `config/ranetrace.php`, all overridable via `.env`:

```env
RANETRACE_DASHBOARD_ENABLED=true            # set false to remove the routes entirely
RANETRACE_DASHBOARD_PATH=ranetrace          # the URL path
RANETRACE_DASHBOARD_REFRESH=10              # auto-refresh interval in seconds (0 = off)
RANETRACE_DASHBOARD_DOMAIN=                 # optional: serve on a dedicated domain
RANETRACE_DASHBOARD_HOSTED_URL=https://ranetrace.com  # "View captured data" link target
```

The page auto-refreshes its panels every `RANETRACE_DASHBOARD_REFRESH` seconds without a full reload. It is registered independently of the master `RANETRACE_ENABLED` switch, so if capture is disabled or misconfigured you can still open the dashboard to see why.

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

- [Ranetrace](https://github.com/ranetrace)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
