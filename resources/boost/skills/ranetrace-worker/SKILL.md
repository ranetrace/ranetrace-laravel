---
name: ranetrace-worker
description: >-
  Set up, schedule and troubleshoot the Ranetrace worker (ranetrace:work) that
  flushes buffered errors, events, logs, analytics and JavaScript errors to the
  API. Use when scheduling the worker, or when buffers grow without draining,
  features show as paused, nothing reaches Ranetrace, or Ranetrace says the
  application stopped reporting.
---

# Ranetrace worker

## Running the worker

`ranetrace:work` sends all buffered data to the Ranetrace API. Without it running on a schedule, no data leaves the application.

```bash
# Process all feature types
php artisan ranetrace:work

# Process only a specific type
php artisan ranetrace:work --type=errors
php artisan ranetrace:work --type=events
php artisan ranetrace:work --type=logs
php artisan ranetrace:work --type=page_visits
php artisan ranetrace:work --type=javascript_errors
```

## Scheduling

The command must be scheduled in the application's `routes/console.php`. A one-minute interval is recommended:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->runInBackground();
```

The `5` is the lock's expiry in minutes, and it matters. The scheduler removes the lock when a run finishes, but a run that is hard-killed (a deploy that stops the container, an out-of-memory kill, a lost machine) cannot remove it. Without an expiry the lock stays for Laravel's 24 hour default and every run in that time is skipped. The command only dispatches jobs and takes about a second, so five minutes is long enough.

A queue worker must also be running to process the dispatched batch jobs. [Laravel Horizon](https://laravel.com/docs/horizon) is recommended for managing queue workers in production:

```bash
php artisan horizon
```

Alternatively, use the built-in queue worker:

```bash
php artisan queue:work
```

Ranetrace's jobs go to the connection's default queue unless a queue name is set, so a plain worker drains them. They come in two kinds, each with its own setting: the batch jobs `ranetrace:work` dispatches go to `RANETRACE_BATCH_QUEUE_NAME`, and the capture jobs, one per captured item, go to their feature's own `RANETRACE_*_QUEUE_NAME` (`RANETRACE_ERRORS_QUEUE_NAME`, `RANETRACE_EVENTS_QUEUE_NAME` and so on). With only the batch queue name set, the capture jobs stay on the default queue, so a worker for a custom queue listens on the connection's default queue as well (`default` here):

```bash
php artisan queue:work --queue=default,ranetrace
```

A worker on `ranetrace` alone, while any capture job still goes to the default queue, never runs those jobs: that feature's buffer stays empty and nothing of it is sent.

## Heartbeat

`ranetrace:work` sends nothing while every buffer is empty, so Ranetrace could not tell a quiet application from one whose worker stopped. Each run therefore also dispatches a heartbeat job, at most one every 5 minutes: a small request that carries the SDK's name and this package's version, and nothing else. It needs no setup and has no switch of its own.

The heartbeat travels through the queue on purpose, on the same queue as the batch jobs (`RANETRACE_BATCH_QUEUE_NAME`, or where a queue route sends `SendBatchToRanetraceJob`). It stops when the scheduler stops, when the queue worker stops and when the key is rejected, which are the things that stop the data. After 30 minutes without a heartbeat Ranetrace shows the application as stopped reporting and alerts its owner. An application that has never sent a heartbeat is not judged.

No heartbeat is dispatched without `RANETRACE_KEY`, with `RANETRACE_ENABLED=false`, or while everything is paused (a rejected key). A paused feature does not stop it.

The API's answer changes nothing in the application: no pause, no retry. A heartbeat that is not accepted writes one "Heartbeat was not accepted" warning to the `ranetrace_internal` log, and the next one goes out 5 minutes later.

`php artisan down` stops Laravel's scheduler, and its queue workers unless they run with `--force`, so an application in maintenance mode sends no heartbeat. Maintenance that takes longer than 30 minutes reads as stopped reporting unless a maintenance window is open on the website in Ranetrace: the alert is held while it is open. Open one before the work starts, on the website's uptime page or with the hosted MCP server's `StartMaintenanceTool`, and end it when the site is back.

## Data center list download

While website analytics captures and `website_analytics.bot_detection.exclude_data_center_ips` is on, a run also dispatches a job that downloads the list of data center address ranges, at most once a day, on the same queue as the batch jobs. A download that fails leaves the list in place, writes the reason to the `ranetrace_internal` log in a line that names the data center range list (search the log for "data center range", ignoring case), and is tried again an hour later. It sets and lifts no pause. No download is dispatched while everything is paused; a paused feature does not stop it. The `ranetrace-analytics` skill covers what the list is for.

## Configuration

```php
// config/ranetrace.php
'batch' => [
    'queue_name' => env('RANETRACE_BATCH_QUEUE_NAME', null), // unset: the connection's default queue
    // Unset: your app's default cache store.
    // For production / multi-worker setups point this at a shared, lock-capable
    // store (redis, memcached, or database), never `array` (per-process).
    'cache_driver' => env('RANETRACE_BATCH_CACHE_DRIVER'),
    'max_buffer_size' => env('RANETRACE_BATCH_MAX_BUFFER_SIZE', 5000),
    'lock_wait' => env('RANETRACE_BATCH_LOCK_WAIT', 1),
],
```

| Env var | Description | Default |
|---|---|---|
| `RANETRACE_BATCH_QUEUE_NAME` | Queue name for batch jobs | unset: the connection's default queue |
| `RANETRACE_BATCH_CACHE_DRIVER` | Cache store for the buffer (use a shared, lock-capable store in production) | unset: the app's default store |
| `RANETRACE_BATCH_MAX_BUFFER_SIZE` | Max items per feature buffer before the oldest are dropped. A buffer also holds at most 6 MB, and an item of many small lists or objects counts for more than its text, because it takes far more memory | `5000` |
| `RANETRACE_BATCH_LOCK_WAIT` | Seconds a capture waits for another process that is writing the same buffer. `0` tries once | `1` |

## Monitoring

```bash
# Check health status (buffer sizes, pauses, failed jobs, the schedule entry),
# and whether the scheduler, the queue worker or the key stops the reporting
php artisan ranetrace:status
php artisan ranetrace:status --json

# Clear pauses (set automatically on API errors)
php artisan ranetrace:pause-clear --global
php artisan ranetrace:pause-clear --feature=errors
php artisan ranetrace:pause-clear --all
```

`healthy` in the `--json` output is false when an enabled installation has no ingest key, when everything is paused, when a buffer is at 80 percent of its capacity (its number of items or its 6 MB), when a buffer is full and drops its oldest items, when a drain is stalled (a buffer holds an item older than ten minutes and no batch of that type was sent in that time), when a paused feature has waited longer than its pause explains, or when ten or more Ranetrace jobs failed in the last 24 hours. A pause the API asked for, after a 403, 413, 422 or 429, excuses its feature for 30 minutes, measured the same way. A pause set after the batch job's own retries, after a network failure, a server error or a 200 that is not the API's, excuses nothing beyond the ten minutes. In `--json`, `buffers.bytes` is what each buffer counts towards its 6 MB, `buffers.overflowing` lists the full ones, `drain.stalled` lists the stalled features that are not paused, and `drain.paused_stalled` the paused ones that have waited too long. A stalled drain means captured data is not leaving the application.

`ranetrace:status` reads the schedule and lists each `ranetrace:work` entry with its overlap lock and whether its line has a condition of its own (`has_condition` in `--json`). The `--json` output carries it under `schedule`, whose `warnings` name what it found: `not_scheduled` (no entry, and no batch in the last ten minutes), `default_lock_expiry` (a lock with Laravel's 24 hour default) and `lock_stuck` (a lock held while the drain is stalled). Only the command can read the schedule; the web dashboard cannot.

`ranetrace:status` also shows when Ranetrace last accepted a heartbeat, under "Heartbeat", and the web dashboard shows it in its header as "Last heartbeat". In `--json` it is `heartbeat.last_sent`, a Unix timestamp, or null when none was accepted yet. It is information only and does not change `healthy`.

The last section of `ranetrace:status`, "Reporting", judges the three things that have to work and ends with one answer: which of them is the cause, that all three are fine, or what can't be told yet and why.

- **Scheduler:** when it last started `ranetrace:work`, against the times the schedule says it should have. A run by hand does not count. When its schedule line has a condition of its own (`when()`, `skip()`, `between()`, `unlessBetween()`), a missed run reads as unknown, because the condition may have held it back. The command does not run the condition.
- **Queue worker:** when a worker last ran a heartbeat job, and how long the oldest one that no worker has run has waited. Two to ten minutes can be a busy queue and reads as unknown. Longer is a failure, unless batches still go out. A connection that runs jobs itself (`sync`) needs no worker.
- **Key:** the API's answer to one request that sends the key and stores nothing, of at most 5 seconds. Refused, unreachable and throttled are three different results: only a refusal is about the key.

In `--json` it is `reporting`: `answer` in words, `causes` and `unknown` as lists of `scheduler`, `queue_worker` and `key`, and each of those with its `state` (`ok`, `fail` or `unknown`), `detail`, `advice` and evidence. It does not change `healthy` or the exit code. The evidence is recorded from version 1.13.0 of the package on, so right after an update the scheduler and the queue worker are unknown for a few minutes. It sits in the batch cache store: a server that does not share that store with the one that runs the scheduler can't tell. The web dashboard does not show this section, because it makes no outbound calls and can't read the schedule.

## Troubleshooting

**Buffers growing but not draining:**
- Verify `ranetrace:work` is scheduled in `routes/console.php`: `ranetrace:status` says whether it found it in the schedule
- Verify a queue worker is running: `php artisan queue:work`
- Check for pauses: `php artisan ranetrace:status`
- Check the key when `ranetrace:work` fails with "RANETRACE_KEY is not set, so nothing is sent": without a key it dispatches nothing and lists what waits in the buffer. This happens when the key is removed, or missing from a cached config, after items were captured. Set `RANETRACE_KEY` and the next run sends them
- Check for a stuck scheduler lock when data stopped after a deploy, a restart or a crash: a schedule line whose `withoutOverlapping()` has no expiry keeps its lock for 24 hours after a hard-killed run. Release it with `php artisan schedule:clear-cache`, then change the line to `withoutOverlapping(5)`. `ranetrace:status` warns about both: a lock with the 24 hour default, and a lock that is held while buffered items wait unsent
- Nothing is lost by time alone: items wait in the buffer until they are sent, up to `RANETRACE_BATCH_MAX_BUFFER_SIZE` items and 6 MB per feature, after which the oldest are dropped first. A cache store that evicts keys under memory pressure (Redis with an eviction `maxmemory-policy`, Memcached) can still drop a buffer, so use a lock-capable store with room to spare

**Ranetrace says the application stopped reporting:**
- No heartbeat arrived for 30 minutes. Run `php artisan ranetrace:status` on the server that runs the scheduler and read its last section, "Reporting": it names the cause and the fix, or says what it can't tell and why
- Verify that the scheduler runs `ranetrace:work` and that a queue worker processes the queue the batch jobs go to: the heartbeat takes the same road as the data
- Check for a global pause in `ranetrace:status`: a rejected key stops the heartbeat as it stops the data
- Check the `ranetrace_internal` log for "Heartbeat was not accepted", which carries the status the API answered with
- Check whether the application was in maintenance mode: `php artisan down` stops the scheduler and the queue workers

**Features paused:**
- Check the reason in `ranetrace:status` output
- 401: verify `RANETRACE_KEY` is valid
- 403: check subscription status and feature access
- 429: wait for auto-resume or reduce schedule frequency
- unrecognised: an answer had status 200 but was not one of the Ranetrace API's, such as a page of a proxy. Check `RANETRACE_BASE_URL` and any proxy in between
- Clear manually: `php artisan ranetrace:pause-clear --feature=<type>`
- A paused feature whose buffer has waited longer than its pause explains (30 minutes after a 403, 413, 422 or 429, ten minutes after a pause that followed the retries) makes `healthy` false: `ranetrace:status` prints "Paused and not sending" and `--json` lists it under `drain.paused_stalled`. Fix the reason on its row, then let the pause end or clear it

**Logs or page visits missing after a burst, with nothing paused:**
- The API takes at most 10,000 logs and 10,000 page visits a minute per website, each type counted on its own. Errors, events and JavaScript errors have no such cap
- Past it, the API answers the batch with the rest counted as `ignored`. The SDK treats an ignored item as done: it is not sent again, nothing pauses, and `ranetrace:status` stays healthy. Those items are not stored
- A log burst that large usually comes from code that logs in a loop. `RANETRACE_LOGGING_LEVEL` (default `notice`) sets the lowest level that is sent

**Cache driver not available:**
- The batch buffer uses the cache store set by `RANETRACE_BATCH_CACHE_DRIVER`. Unset, set to null or left blank (`RANETRACE_BATCH_CACHE_DRIVER=`), it means the store `cache.default` names; `ranetrace:status` shows that store's name followed by "(the app's default store)"
- For production / multi-worker setups, point it at a shared, lock-capable store (`redis`, `memcached`, or `database`) and make sure that store is configured in `config/cache.php`
