# Ranetrace for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/ranetrace/ranetrace-laravel.svg?style=flat-square)](https://packagist.org/packages/ranetrace/ranetrace-laravel)
[![Tests](https://img.shields.io/github/actions/workflow/status/ranetrace/ranetrace-laravel/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/ranetrace/ranetrace-laravel/actions/workflows/tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/ranetrace/ranetrace-laravel.svg?style=flat-square)](https://packagist.org/packages/ranetrace/ranetrace-laravel)
[![License](https://img.shields.io/packagist/l/ranetrace/ranetrace-laravel.svg?style=flat-square)](LICENSE.md)

[Ranetrace](https://ranetrace.com) watches your production apps from both sides: uptime, certificates, DNS and performance from the outside; errors, logs, events and analytics from the inside. It tells you what needs your attention, why it matters and what to do.

This package is the inside half for Laravel 12 and 13: it captures errors, logs, events, page visits and the JavaScript errors on your frontend, and sends them to Ranetrace without slowing down a request. The outside half needs no package: Ranetrace checks any website from its URL alone. Not on Laravel? [ranetrace/ranetrace-php](https://github.com/ranetrace/ranetrace-php) brings the same capture, without the page-visit analytics, to any PHP application.

## What it captures

| Feature | Default | Switch | Docs |
|---|---|---|---|
| Errors: unhandled and reported exceptions, with stack frames and the source lines around them | On | `RANETRACE_ERRORS_ENABLED` | [Error tracking](https://ranetrace.com/docs/error-tracking) |
| Events: the moments that matter to you, such as a sale or a sign-up | On | `RANETRACE_EVENTS_ENABLED` | [Event tracking](https://ranetrace.com/docs/event-tracking) |
| Logs: a `ranetrace` log channel for your log stack, `notice` and up | Off | `RANETRACE_LOGGING_ENABLED` | [Centralized logging](https://ranetrace.com/docs/centralized-logging) |
| Website analytics: page visits without cookies, with bots filtered out, including those that run in cloud data centers | Off | `RANETRACE_WEBSITE_ANALYTICS_ENABLED` | [Website analytics](https://ranetrace.com/docs/website-analytics) |
| JavaScript errors: the errors in your visitors' browsers, with breadcrumbs | Off | `RANETRACE_JAVASCRIPT_ERRORS_ENABLED` | [JavaScript errors](https://ranetrace.com/docs/javascript-errors) |

Nothing is captured until `RANETRACE_KEY` is set. `RANETRACE_ENABLED` is the master switch over every feature and defaults to `true`.

Captured items never go to the API during a request. They wait in your cache store, and a scheduled command hands them to your queue worker, which sends them in batches. So a slow or unreachable API never slows your application down, and the install below includes that schedule.

## Install

Requires PHP 8.4 or newer and Laravel 12 (from 12.10) or 13, with the scheduler and a queue worker running.

1. Install the package:

```bash
composer require ranetrace/ranetrace-laravel
```

2. Add your website's ingest key, from your Ranetrace account, to the `.env` of the environment that should report (usually production):

```env
RANETRACE_KEY=your-key-here
```

3. Report unhandled exceptions. In `bootstrap/app.php`, import the facade beside the other imports and add one line at the top of the `withExceptions` callback the file already has, keeping what the callback holds:

```php
use Ranetrace\Laravel\Facades\Ranetrace;

    ->withExceptions(function (Exceptions $exceptions): void {
        Ranetrace::handles($exceptions);

        // ... what the callback already holds
    })
```

Laravel's own logging of the exception carries on as before.

4. Send the buffered items. In `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('ranetrace:work')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();
```

Keep the `5`: it lets the overlap lock expire after five minutes when a run is killed, where Laravel's default holds it for 24 hours and nothing is sent in that time. The jobs go to your queue connection's default queue, so the `php artisan queue:work` you already run picks them up. Without the schedule and a worker, nothing leaves your application.

5. Check it:

```bash
php artisan ranetrace:test
```

It sends one test error and one test event straight to the API and prints what the API answered for each, `accepted` when all is well. It exits with a failure when the API accepted neither. Then `php artisan ranetrace:status` shows the buffers, any pauses, and whether `ranetrace:work` is in your schedule. It ends with one answer: whether your scheduler, your queue worker and your key all work, or which of them does not. Give the scheduler a few minutes first.

Publishing the config file is optional; the defaults work as they are:

```bash
php artisan vendor:publish --tag="ranetrace-laravel-config"
```

[The worker](https://ranetrace.com/docs/the-worker) covers queue names, the heartbeat that tells Ranetrace your worker runs, and what to do when a buffer does not drain.

### Turn on more

- **Logs:** set `RANETRACE_LOGGING_ENABLED=true` and append `'ranetrace'` to the `stack` channel in `config/logging.php`, so the channels `LOG_STACK` names keep receiving the log:

  ```php
  'channels' => [...explode(',', (string) env('LOG_STACK', 'single')), 'ranetrace'],
  ```

  The package registers the `ranetrace` channel and keeps it inert while logging is off, so the stack change is safe in every environment.
- **JavaScript errors:** set `RANETRACE_JAVASCRIPT_ERRORS_ENABLED=true` and put `@ranetraceErrorTracking` just before `</body>` in your layout.
- **Website analytics:** set `RANETRACE_WEBSITE_ANALYTICS_ENABLED=true`. The page-visit middleware joins the `web` group on its own. To count only the visits a real browser rendered, add `RANETRACE_WEBSITE_ANALYTICS_BEACON_ENABLED=true`, put `@ranetraceErrorTracking` just before `</body>` in every layout, since a page without it counts as not human, and read the [beacon's conditions](https://ranetrace.com/docs/website-analytics#keeping-bots-out-of-your-numbers) first: it needs a real queue connection and no full-page cache. Behind Cloudflare, a visit carries the visitor's country once the application trusts Cloudflare's addresses as proxies; `RANETRACE_WEBSITE_ANALYTICS_COUNTRY_ENABLED=false` turns that off. A visit from an address in a cloud data center is not counted: Ranetrace makes the list of those networks, `ranetrace:work` downloads it once a day, and the visitor's address is checked inside the application and not sent. It needs the visitor's real address in `$request->ip()`, so trust the proxies in front of the application: a request forwarded by a proxy that is not trusted skips the check when it carries `X-Forwarded-For`, `Forwarded` or `X-Real-IP`; `RANETRACE_WEBSITE_ANALYTICS_EXCLUDE_DATA_CENTER_IPS=false` turns it off.
- **Events:** call `Ranetrace::trackEvent('newsletter_signup', ['source' => 'footer'])`, or a helper such as `RanetraceEvents::sale(...)`, with `use Ranetrace\Laravel\Facades\Ranetrace;` and `use Ranetrace\Laravel\Facades\RanetraceEvents;`.
- **A handled exception:** `Ranetrace::report($e)`, with the same `Ranetrace` import.

A setting that switches something on or off takes `true`, `false`, `1` or `0`. Any other word is off, `on` and `yes` included, and `php artisan ranetrace:status` names it.

Each feature has its own test command: `ranetrace:test-errors`, `ranetrace:test-events`, `ranetrace:test-logging`, `ranetrace:test-analytics` and `ranetrace:test-javascript-errors`.

## What leaves your application

Each feature sends what the table above describes. What a careful reader checks first:

- **Secrets are scrubbed** from every message, source line, log context and event property before it is buffered: values under sensitive keys, string arguments to calls such as `setApiKey(...)`, `new PDO(...)` or `Http::withBasicAuth(...)`, and secrets recognised by their value, such as the password in a database URL, Stripe, AWS, GitHub, GitLab and Slack tokens, JWTs, Telegram bot tokens and Slack or Discord webhook URLs. Scrubbing cannot recognise a secret passed by position to a call of your own, or one under a name it does not know: add such names to `ranetrace.scrubbing.extra_keys`. [What scrubbing catches and misses](https://ranetrace.com/docs/error-tracking#source-lines).
- **Source lines travel by default.** An error carries five lines either side of the line that threw and of each frame in your own code. Frames in `vendor` carry no lines, but when an exception is thrown inside a dependency, the lines around that throw site are sent. `RANETRACE_ERRORS_CAPTURE_SOURCE=false` keeps every source line in your application; the frames still travel as file, line, class and function.
- **Argument values stay out of stack traces.** A trace names each file, line and function, never the values a function was called with, whatever `zend.exception_ignore_args` is set to. A trace your own code puts in log context or event properties as a string is sent as you wrote it, scrubbed.
- **Users are known by their id.** A signed-in user's id goes with errors, events and JavaScript errors; the email address only when you set `RANETRACE_ERRORS_CAPTURE_USER_EMAIL=true`. `RANETRACE_EVENTS_CAPTURE_USER_ID=false` leaves the id out of events, except one you pass yourself. Errors and JavaScript errors carry the browser's user agent.
- **No IP address and no request body leave.** An error carries an allowlist of request headers, with every other header masked, cookies and authorization included.
- **Visitors are known by hashes.** Analytics sets no cookies and sends no IP address or user agent: a visit carries salted, one-way hashes of the user agent and of a session that changes daily, so a visitor cannot be followed from one site to another. Behind Cloudflare a visit also carries the visitor's country: the two-letter code Cloudflare's edge already put on the request, read only when the request came through a proxy the application trusts. The package looks up no IP address for it. Events carry the same two hashes. The optional beacon sends one opaque token and nothing else.

## For agents

**The MCP server.** Ranetrace hosts an MCP server, so an agent can investigate errors, read your monitors' verdicts and, if you allow it, resolve errors or open a maintenance window before a deploy. Nothing is installed in your application, and no token goes in `.env`: the client connects over OAuth and you approve it in the browser, for one website, read-only unless you allow writes. In Claude Code:

```bash
claude mcp add --transport http ranetrace https://api.ranetrace.com/mcp
claude mcp login ranetrace
```

Other clients (claude.ai, ChatGPT, Codex, Cursor, VS Code, Gemini CLI) are in [MCP server](https://ranetrace.com/docs/mcp-server). `RANETRACE_KEY` only writes data in; it does not open the MCP server. An application that still has `RANETRACE_MCP_TOKEN` in its `.env` is on a retired setup: delete the variable and connect as above.

**Guidelines and skills.** The package ships [Laravel Boost](https://github.com/laravel/boost) guidelines and six skills: error tracking and the MCP server, the worker, logging, events, analytics and JavaScript errors. In an application with Boost, `php artisan boost:install` offers them and `php artisan boost:update` keeps them current, so your agent installs and configures Ranetrace from the package's own instructions instead of guessing.

## Health check

`php artisan ranetrace:status` reports overall health, the enabled features, buffer sizes, pauses, recent failed jobs, the last accepted heartbeat and each `ranetrace:work` entry in your schedule. Its last section says whether the scheduler, the queue worker or the key keeps the application from reporting. For the key it asks the API, in one request of at most 5 seconds that stores nothing. `--json` gives the same to a deploy check or a monitor, with `healthy` false when something stops the data. [Verify it's working](https://ranetrace.com/docs/the-worker#verify-its-working) explains every state.

The package also serves a read-only diagnostics page at `/ranetrace`: configuration checks, buffers, pauses, failed jobs, a tail of the internal log and the routes the package registered. It makes no outbound calls and stays registered while `RANETRACE_ENABLED` is false, so you can open it to see why nothing is captured. Like Horizon and Pulse, it opens only in the `local` environment until you define the `viewRanetrace` gate. [Diagnostics dashboard](https://ranetrace.com/docs/diagnostics-dashboard) shows the gate and the variables that change its path, domain and refresh.

To choose the configuration checks yourself, list them under `dashboard.checks` in the published `config/ranetrace.php`. The list replaces the default one, so start from it. A check of your own implements `Ranetrace\Laravel\Dashboard\Checks\Check`:

```php
use Ranetrace\Laravel\Dashboard\DashboardData;

'dashboard' => [
    // ...
    'checks' => [...DashboardData::DEFAULT_CHECKS, App\Monitoring\DiskSpaceCheck::class],
],
```

## Requirements

- PHP 8.4 or newer. PHP 8.6 is supported on Laravel 13 only, since Laravel 12 did not receive the PHP 8.6 fixes.
- Laravel 12 (from 12.10) or 13.
- `ranetrace/ranetrace-php` 1.13 or newer, the shared core, which Composer installs with this package.
- The scheduler and a queue worker. When more than one server or worker captures, a shared, lock-capable cache store (`redis`, `memcached` or `database`), since the buffers live in your cache store: `RANETRACE_BATCH_CACHE_DRIVER` picks it and defaults to your app's default store. Never `array`.

## Documentation and help

- Documentation: [ranetrace.com/docs](https://ranetrace.com/docs), from [installation](https://ranetrace.com/docs/installation) to every feature.
- Changes: [CHANGELOG.md](CHANGELOG.md), with what to do on upgrade.
- Questions and bugs: [GitHub issues](https://github.com/ranetrace/ranetrace-laravel/issues).
- Security vulnerabilities: email [contact@ranetrace.com](mailto:contact@ranetrace.com) rather than opening an issue.

## Testing

```bash
composer test
```

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
