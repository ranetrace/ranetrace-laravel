---
name: ranetrace-error-tracking
description: Track, investigate, and manage application errors with Ranetrace, and work with the hosted Ranetrace MCP server, including connecting an MCP client over OAuth and fixing a connection that fails, the tools for AI-assisted debugging, the search_tools and execute_tools flow for state changes, the monitored website's verdicts (uptime, performance, Lighthouse, certificate, domain, broken links, DNS), maintenance windows for planned downtime such as a deploy, and the notification rules.
---

# Ranetrace error tracking

## When to use this skill

Use this skill when working with error tracking, exception reporting, error investigation, or managing error states in a Ranetrace-monitored Laravel application. It is also the reference for the hosted MCP server: connecting a client, what a read-only or a write connection can do, the monitor tools and the notification rules.

## Reporting errors

Capturing unhandled exceptions is **required wiring: it is NOT automatic.** Register Ranetrace on Laravel's exception handler in `bootstrap/app.php` with the package's one-liner:

```php
use Illuminate\Foundation\Configuration\Exceptions;
use Ranetrace\Laravel\Facades\Ranetrace;

->withExceptions(function (Exceptions $exceptions) {
    Ranetrace::handles($exceptions);
})
```

`Ranetrace::handles()` registers a `reportable` callback and preserves Laravel's own default error logging. Without this line, unhandled exceptions are **not** captured (manual `Ranetrace::report()` calls still work).

Manual reporting, for in-flow capture:

```php
try {
    // risky operation
} catch (Throwable $e) {
    Ranetrace::report($e);
}
```

## What gets captured

Each error report includes:
- Exception message (key=value secrets redacted, and by their value: URL passwords, credential-prefixed tokens such as `sk_live_...` or a JWT, a Telegram bot token as in `https://api.telegram.org/bot[REDACTED]/sendMessage`, and the secret part of a Slack or Discord webhook URL), type, file, and line number
- Stack trace as text (truncated to 5000 chars; secrets redacted as in the message)
- Stack frames (up to 50 per trace, the middle dropped first and counted): file, line, class and function, never argument values
- Source lines (5 lines before and after the error line, and around each frame in the app's own code; secret-scrubbed, each line length-capped; the literals passed to a known credential-taking call such as `new PDO(...)` are redacted, while a credential passed by position to any other call, such as `connect($host, 'root', 'hunter2')`, is not caught). Vendor frames carry none. A frame in a compiled Blade view shows the template's path, line and lines, while the error's own file and line stay the compiled view's, which keeps existing error groups whole. `RANETRACE_ERRORS_CAPTURE_SOURCE=false` (`ranetrace.errors.capture_source`) keeps every source line in the app, the error line's included
- Previous exceptions (up to 5, nearest first), each with its message, throw site, source lines and frames
- The exception's own `context()` array, when it has one (secrets masked by key, and the same secrets as in the message by value; bounded in keys, depth and size)
- HTTP request data (URL with sensitive query params redacted, method, allowlisted headers only; the client IP / `x-forwarded-for` is masked, not captured)
- Authenticated user ID (email only when `ranetrace.errors.capture_user_email` is enabled; off by default)
- PHP and Laravel versions
- Environment name
- Console command details (for CLI errors)
- An id of its own, made when the error is reported, before it is queued. Ranetrace counts a report once even when the batch it travels in is sent twice, and counts the same exception reported twice as two occurrences

Every file path is sent relative to the application's base path, and the base path is taken off the paths inside the message, the text trace, the source lines, the console command and the `context()` array too: a view error ends in `(View: resources/views/profile.blade.php)`, not in the server's absolute path. The base path named on its own arrives as `[project root]`.

A message that reads `[REDACTED]` and nothing else means the secret scrubber could not read it (a `ranetrace.scrubbing.extra_keys` list of several hundred entries is one cause). The error is still sent with its type, file, line and frames, and the internal log names the cause.

## Configuration

```php
// config/ranetrace.php
'errors' => [
    'enabled' => env('RANETRACE_ERRORS_ENABLED', true),
    'queue' => env('RANETRACE_ERRORS_QUEUE', true),       // async via queue
    'queue_name' => env('RANETRACE_ERRORS_QUEUE_NAME', null), // unset: the connection's default queue
    'timeout' => env('RANETRACE_ERRORS_TIMEOUT', 10),
    'capture_user_email' => env('RANETRACE_ERRORS_CAPTURE_USER_EMAIL', false),
    'capture_source' => env('RANETRACE_ERRORS_CAPTURE_SOURCE', true), // false: no source line leaves the app
],
```

Keep `RANETRACE_ERRORS_TIMEOUT` at 8 seconds or more. The server takes up to 8 seconds over a batch, and a client that gives up sooner sends a batch again that the server already stored.

## MCP tools for error investigation

Ranetrace hosts an MCP server covering error investigation, investigation notes, error state management, the monitored website's verdicts (see *Monitor tools* at the end) and the owner's notification rules. It runs on Ranetrace, so there is nothing to install in the application and nothing to keep running.

The tables below name each tool by its class. On the wire the name is kebab-cased: `SearchErrorsTool` is `search-errors-tool`, `GetMonitorStatusTool` is `get-monitor-status-tool`.

### Connecting: the client asks, the user approves

Any MCP client that supports OAuth connects with no pre-shared secret. Give it the server URL; it registers itself, opens the user's browser at Ranetrace's approval screen, and comes back with a credential of its own:

```bash
claude mcp add --transport http ranetrace https://api.ranetrace.com/mcp
claude mcp login ranetrace
```

In Claude Code the first command only saves the server, which `claude mcp list` then shows as needing authentication. The login opens the browser for the approval. It needs an interactive terminal, so it is the user's to run: from an agent's own shell it stops and says so. A server added while a session runs is loaded by the next session.

On claude.ai the same URL is added as a custom connector. Cursor and VS Code are configured from a file, and each reads its own shape, so write the one that belongs to the client in use. Neither carries an `Authorization` header, because the client runs the approval.

Cursor, in `~/.cursor/mcp.json` or in `.cursor/mcp.json` in a project. A remote entry is the `url` alone:

```json
{
  "mcpServers": {
    "ranetrace": {
      "url": "https://api.ranetrace.com/mcp"
    }
  }
}
```

VS Code, in `~/.copilot/mcp-config.json` or in `.mcp.json` at the root of a workspace. The entry names its transport, and `tools` says which of the server's tools the agent may use:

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

The `servers` entry in `.vscode/mcp.json` that VS Code read before belongs to its Local harness, which VS Code removes in February 2027. Leave an existing one alone unless the user asks, and write new ones in the shape above.

### What the approval decides

Two things, both chosen by the user and neither of them changeable from the agent's side:

- **One website.** The connection reaches that site and nothing else in the account.
- **Read or write.** Writes are off by default. A read-only connection lists the read tools and nothing else: no write tools, and no meta tools either, so there is no catalog for it to search and nothing to refuse at call time. That is why a tool below may simply not be there. Allowing write actions adds `search_tools` and `execute_tools` next to the reads, and the error state tools, the bulk tools, the note create/update/delete tools, the notification-rule update, the tool that sets which channels carry the website and the maintenance window tools all run through those two.

Connections are listed and revoked by the user on the agent connections page in their Ranetrace account, at `/user/profile/connections`, which also carries the connect instructions. A machine with no browser can use the device authorization grant instead, entering the code it displays at `https://app.ranetrace.com/oauth/device`.

### Changing state: search, then execute

The read tools are listed directly in `tools/list`. The tools that change something are not listed at all. They sit in a tool catalog reached through two meta tools, which a write-enabled connection lists next to the reads:

- `search_tools` takes a `query` and an optional `limit` of 1 to 50. An empty query browses the whole catalog. It answers `{"ok":true,"tools":[{"name":...,"description":...,"inputSchema":...}],"hasMore":false}`.
- `execute_tools` takes `calls`, a list of `{"name":"<exact name from search_tools>","arguments":{...}}`, at most 10 per call. They run in order and stop at the first error. It answers `{"ok":true,"results":[{"name":...,"content":[...],"isError":false}]}`.

The catalogued names are kebab-cased the same way: the `ResolveErrorTool` in the tables below is `resolve-error-tool`. A direct `tools/call` of a catalogued name answers not found, so search first rather than guessing at a name. `execute_tools` re-checks the write permission, so it is not a way around a read-only connection either.

Resolving an error, end to end:

```json
// 1. search_tools arguments
{"query": "resolve error"}

// 2. what search_tools answers, shortened to the one match, its descriptions elided
{"ok":true,"tools":[{"name":"resolve-error-tool","description":"...","inputSchema":{"type":"object","properties":{"error_id":{"type":"string","description":"..."},"type":{"type":"string","description":"...","enum":["php","javascript","js"]}},"required":["error_id","type"]}}],"hasMore":false}

// 3. execute_tools arguments, using that exact name
{"calls":[{"name":"resolve-error-tool","arguments":{"error_id":"err_123","type":"php"}}]}
```

### Static tokens are refused

A client that sends a static MCP token as a bearer header gets a 401 with `error_code: MCP_OAUTH_REQUIRED` and instructions to remove the header and reconnect over OAuth, as above.

The MCP credential is never `RANETRACE_KEY` and never lives in `.env`. The key writes captured telemetry in and lives on every server; the MCP credential reads data back out and belongs on the machine running the MCP client. An ingest key, or an old MCP token, sent to an MCP endpoint returns that same 401 with `error_code: MCP_OAUTH_REQUIRED` before any tool runs, and its message says how to reconnect.

An application with `RANETRACE_MCP_TOKEN` in `.env` is on a retired setup: there is no local MCP server to run. Point the client at the hosted URL above, approve the connection in the browser, and delete the variable from `.env`.

### Retrieving errors

Listed directly, so call these by name.

| Tool | Description |
|---|---|
| `LatestErrorsTool` | Fetch the most recent errors |
| `SearchErrorsTool` | Search errors with advanced filtering, and by free text: `query` matches a phrase in the message, a class name or a file path |
| `GetErrorTool` | Get full details of a specific error |
| `ErrorStatsTool` | Get error statistics and trends |
| `GetErrorActivityTool` | View the activity timeline for an error |

To find errors that mention a phrase, or that come from one class or file, pass it as `query` to `SearchErrorsTool` instead of paging through results and filtering them yourself. The match is a case-insensitive substring, at most 200 characters, and `%` and `_` are literal. For a PHP error the message is the one of its latest occurrence; for a JavaScript error the page URL is matched too. `query` combines with every other filter, so `query` plus `sort=last_occurred` also answers "the latest errors that mention this".

A long message is printed in part. The lists (`LatestErrorsTool`, `SearchErrorsTool` and the top ten of `ErrorStatsTool`) print the first 300 characters of a longer message, and `GetErrorTool` the first 2,000. A cut message says so after its closing quote, with the length of the whole message, as in `(first 300 of 7,012 characters, get-error-tool prints more)`. `query` still matches the whole stored message, and the whole message is on the error's page in Ranetrace. `GetErrorTool` cuts the message of a previous exception the same way: to its first 2,000 characters where the exception is printed with its source and frames, and to its first 300 where it is one line in the list of the rest. Its note stands on the line under the cut message.

An archived error, one `SearchErrorsTool` lists with `include_archived`, is still read by `GetErrorTool`, `GetErrorActivityTool`, `ListNotesTool` and `GetNoteTool`, and each prints `**Archived:** yes` for it.

### Managing error states

In the catalog, so find them with `search_tools` and run them with `execute_tools`.

| Tool | Description |
|---|---|
| `ResolveErrorTool` | Mark an error as resolved |
| `ReopenErrorTool` | Reopen a previously resolved error |
| `IgnoreErrorTool` | Ignore an error (suppress future alerts) |
| `UnignoreErrorTool` | Stop ignoring an error |
| `SnoozeErrorTool` | Temporarily snooze an error |
| `UnsnoozeErrorTool` | Unsnooze a snoozed error |
| `DeleteErrorTool` | Soft-delete an error |
| `RestoreErrorTool` | Restore a deleted error |

### Bulk operations

In the catalog too, same route in.

| Tool | Description |
|---|---|
| `BulkResolveErrorsTool` | Resolve multiple errors at once |
| `BulkReopenErrorsTool` | Reopen multiple errors |
| `BulkIgnoreErrorsTool` | Ignore multiple errors |
| `BulkDeleteErrorsTool` | Delete multiple errors |
| `BulkRestoreErrorsTool` | Restore multiple deleted errors |

### Investigation notes

Reading notes is listed directly; writing them is in the catalog. Notes work on PHP and JavaScript errors alike, so every note call names the error's `type` (`php`, or `javascript` or `js`), the same required argument the error state tools take in the example above.

| Tool | Description | Where |
|---|---|---|
| `ListNotesTool` | List all notes on an error | Listed |
| `GetNoteTool` | Get a specific note | Listed |
| `CreateNoteTool` | Add a note to an error | Catalog |
| `CreateNotesTool` | Add multiple notes at once | Catalog |
| `UpdateNoteTool` | Update a note | Catalog |
| `DeleteNoteTool` | Delete a note | Catalog |

## Monitor tools

The same MCP server also answers for the website being monitored, not only the application's errors. These are reads, so they are all listed directly.

| Tool | Description |
|---|---|
| `GetMonitorStatusTool` | Which of my monitors needs a look: every enabled monitor with its verdict. For DNS a failed lookup is a warning, otherwise it gives the record count. Port scan is reported here only, with no detail tool, for an owner who has that beta. Sitemap and blocklist are not reported, so their absence says nothing about their state. While the application's worker has stopped reporting, the answer opens with that verdict, under `application` |
| `GetUptimeStatusTool` | Up or down, 24h uptime, the open and upcoming maintenance windows, and the recent outages, each marked when it was planned |
| `GetPerformanceStatsTool` | 24h average response time and where that time goes |
| `GetLighthouseAuditTool` | Latest Lighthouse scores, metrics, trend, and ranked opportunities |
| `GetCertificateStatusTool` | HTTPS, issuer, validity window, days until expiry |
| `GetDomainStatusTool` | Registrar, expiry, DNSSEC, registrar locks |
| `GetDnsStatusTool` | The DNS records, which names were not looked up, which address sets keep rotating, and the last change to the records: when it was found and, per changed record set, the value before and now |
| `GetBrokenLinksTool` | Broken links from the latest site audit, with the page each was found on; filterable and paged |

The connection already scopes every call to one website, so none of them takes parameters, with one exception. A list of broken links can be longer than one answer should be, so `GetBrokenLinksTool` lists 100 links per call and takes four optional parameters: `status_code` (only links that answered with this HTTP status, 0 for a link that gave no HTTP answer), `source_page` (only links found on this page URL), `redirects` (true lists the internal links that redirect to a working page instead of the broken ones, each with its first redirect status and where it lands; it cannot be combined with `status_code`) and `cursor` (the next-cursor value of the previous answer, to walk the rest of the list with the same filters). The filters narrow the list only: the verdict and the counts always describe the whole audit.

`GetDnsStatusTool` closes its record list with the lookup scope. The DNS check asks a few names only (the website's own host and, where they exist, its `www` twin and the domain's `_dmarc` name), so a record missing from the list on any other name, such as a DKIM selector, was not looked up. Do not report it as a record that does not exist. Under `Rotating address sets` it lists each address set that keeps changing from one check to the next, as a proxy or a load balancer that rotates its addresses does, with how often it changed. Changes to such a set are left out of the DNS records changed alert, so a set that differs between two calls is not an alert that was missed.

The last change `GetDnsStatusTool` prints is the one the DNS records changed alert reported, so addresses that only moved within Cloudflare and address sets that keep rotating are not in it. `before none` or `now none` means the record set did not exist on that side, and `no value` means a record stored without one.

Each answers **verdict first**: what was found, why it matters, what to do, the same guidance a human reads on the dashboard, with the raw measurements following as its evidence. Read the verdict before the numbers, and pass its wording on rather than re-deriving your own conclusion from the data. A monitor that is switched off answers with an error saying its monitoring is disabled for this website, instead of returning stale figures; pass that message on as-is. `GetMonitorStatusTool` lists such monitors as not running.

When the answer of `GetMonitorStatusTool` opens with a section `## application`, the application's worker stopped reporting: Ranetrace received no heartbeat from it for 30 minutes. Errors, logs and events may then be missing or late, so an empty error list is not an all-clear. Say so before you report on errors, and pass on what the verdict says to check. A website whose worker reports gets no such section. The `ranetrace-worker` skill explains the heartbeat and what stops it.

When the newest Lighthouse or broken links audit failed after one that completed, and the completed one shows no problem, the verdict is a Warning: "The latest Lighthouse audit failed." or "The latest broken links audit failed." The figures that follow are from the last completed audit, and the next audit retries on its own. `GetMonitorStatusTool` reports either, and `GetLighthouseAuditTool` and `GetBrokenLinksTool` each answer with the same verdict for their own monitor.

## Maintenance windows

A maintenance window is a stretch of time the owner, or an agent, marked as planned work on the website. While one is open, downtime is planned: it sends no down or recovery alert and stays out of the uptime figures, and the scheduled checks other than uptime wait until it closes. Errors and logs from the application keep alerting.

Reading: while a window is open, `GetUptimeStatusTool` and `GetMonitorStatusTool` say "Under maintenance" and until when. Do not report downtime inside a window as an outage. The uptime tool's `State` line keeps saying whether the site answers, so `down` under "Under maintenance" is planned downtime. Both tools list the open window and the upcoming ones, each with its start, end, note, who made it and a `window_id`. In the recent outages an outage reads `planned` when all of it fell inside a window, and `10m of it planned` when part of it did. The other monitors' verdicts date from before an open window, because their checks wait.

Writing: before planned work that takes the site down, such as a deploy or a server move, start a window, and end it when the site is back. The tools are in the catalog, so find them with `search_tools` and run them with `execute_tools`.

| Tool | Description |
|---|---|
| `StartMaintenanceTool` | Start a window now. Takes `minutes` (1 to 1440, from now) or `ends_at`, not both, and an optional `note` |
| `ScheduleMaintenanceTool` | Schedule a window for later. Takes `starts_at`, `ends_at` and an optional `note` |
| `RescheduleMaintenanceTool` | Change a window that has not started. Takes `window_id` and any of `starts_at`, `ends_at` and `note`; a field left out stays, and an empty `note` removes it |
| `ExtendMaintenanceTool` | Move the end of an open or upcoming window later. Takes `window_id` and `minutes` (added to the current end) or `ends_at` |
| `EndMaintenanceTool` | End the open window now. Takes no arguments, because a website has at most one open window. The window stays in the history |
| `CancelMaintenanceTool` | Remove a window that has not started. Takes `window_id` |

Every moment is UTC, written as ISO 8601 (`2026-11-15T23:00:00Z`). A window lasts 24 hours at most, also after extending, cannot start in the past, and cannot overlap another window of the website. A refused call says which rule it broke, and an overlap names the window in the way with its `window_id`. A started window cannot be cancelled or rescheduled: end it or extend it.

The `note` is one line of at most 255 characters and is public: visitors read it on the website's status page, so write it for them ("Database upgrade"), never for yourself. The app shows that an agent made the window.

End the window only when the site answers again. From that moment downtime counts, and a site that is still down two minutes later sends its down alert. When the work runs long, extend the window before it ends. A window closes by itself at its end, so a forgotten one cannot keep alerts quiet for longer than was asked.

## Notifications

| Tool | Description | Where |
|---|---|---|
| `GetNotificationRulesTool` | The owner's notification rules and who hears about this website, verdict first: it flags when a key alert such as website down is switched off, or reaches no channel outside the owner's inbox | Listed |
| `UpdateNotificationRulesTool` | Change those rules; they are account-wide, so a change made through one website's connection affects every website the owner has | Catalog |
| `SetChannelWebsiteTool` | Add this connection's website to one of the owner's channels, or take it off, by the `channel_id` that `GetNotificationRulesTool` prints. It changes nothing else about a channel | Catalog |

The rules are account-wide; who hears about an alert is per website. A channel is a place alerts go outside the owner's Ranetrace inbox: the owner's email address, a Slack, Discord or Microsoft Teams webhook or a Telegram chat the owner connected, a browser the owner allowed push notifications on, or a webhook that posts each alert as signed JSON to an endpoint the owner runs. Each channel carries the websites and the kinds of alert the owner picked. `GetNotificationRulesTool` lists, for each kind of alert, the channels that carry it for this website, and every channel of the owner by name and type, never by its webhook URL, endpoint or chat id.

`SetChannelWebsiteTool` takes `channel_id` and `carries_website` (true or false) and nothing else. Adding or removing a channel, and a channel's name, kinds of alert and on/off switch, are the owner's, on the Channels page in Ranetrace. Taking the website off the last channel that carries it is allowed, and the verdict in the answer then says its alerts reach the owner's inbox only.

## Testing

```bash
php artisan ranetrace:test-errors
```
