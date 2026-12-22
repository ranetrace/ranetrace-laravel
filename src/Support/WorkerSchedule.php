<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Carbon\Carbon;
use Closure;
use Cron\CronExpression;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Ranetrace\Laravel\Dashboard\DashboardData;
use ReflectionFunction;
use ReflectionProperty;
use Throwable;

/**
 * What the application's schedule says about `ranetrace:work`, for
 * `ranetrace:status`.
 *
 * Console only: Laravel defines the schedule (`routes/console.php`,
 * `withSchedule()`) when Artisan starts, so in a web request it is empty and
 * every installation would read as not scheduled. That is why the web
 * dashboard has no check built on this, and why it is not part of
 * `DashboardData::collectStatus()`, which the dashboard shares.
 *
 * Like the rest of the status surface it never throws: a schedule that cannot
 * be read is reported as null, and a lock that cannot be read costs that one
 * answer.
 *
 * @phpstan-type ScheduleEntry array{
 *     command: string,
 *     expression: string,
 *     has_condition: bool,
 *     without_overlapping: bool,
 *     lock_expires_after_minutes: ?int,
 *     lock_held: ?bool,
 *     warnings: list<string>,
 * }
 * @phpstan-type ScheduleAnswer array{
 *     scheduled: bool,
 *     entries: list<ScheduleEntry>,
 *     warnings: list<string>,
 * }
 */
class WorkerSchedule
{
    public const string COMMAND = 'ranetrace:work';

    /**
     * The schedule line the README and the Boost resources document, printed
     * when the worker is not scheduled. WorkerScheduleLineTest holds it to the
     * documented copies.
     */
    public const string DOCUMENTED_LINE = "Schedule::command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->runInBackground();";

    /**
     * Laravel's default for `withoutOverlapping()`: 24 hours.
     */
    public const int DEFAULT_LOCK_EXPIRY_MINUTES = 1440;

    public const string WARNING_NOT_SCHEDULED = 'not_scheduled';

    public const string WARNING_LOCK_STUCK = 'lock_stuck';

    public const string WARNING_DEFAULT_LOCK_EXPIRY = 'default_lock_expiry';

    /**
     * No entry runs in this environment, by its `environments()`.
     */
    public const string BLOCKED_BY_ENVIRONMENT = 'environment';

    /**
     * The scheduler was paused with `schedule:pause`.
     */
    public const string BLOCKED_BY_PAUSE = 'paused';

    /**
     * Laravel's own key for a paused schedule, in the default cache store. It
     * has no public reader.
     */
    protected const string PAUSED_KEY = 'illuminate:schedule:paused';

    protected const string EVERY_MINUTE = '* * * * *';

    public function __construct(protected Container $container) {}

    /**
     * Whether a cron expression runs every minute.
     */
    public static function runsEveryMinute(string $expression): bool
    {
        return preg_replace('/\s+/', ' ', mb_trim($expression, encoding: 'UTF-8')) === self::EVERY_MINUTE;
    }

    /**
     * Read the schedule against a `DashboardData::collectStatus()` array, or
     * null when the schedule cannot be read.
     *
     * `entries` holds one item per scheduled `ranetrace:work`: `command` from
     * `ranetrace:work` on, without the PHP binary and `artisan`; `expression`
     * the cron expression; `has_condition` whether its line holds a condition
     * of its own, which may skip a run; `lock_expires_after_minutes` and `lock_held` null
     * when the entry has no overlap lock, and `lock_held` also null when the
     * lock could not be read. `warnings` lists the codes that apply, each
     * entry's own and the top-level union with `not_scheduled`:
     *
     * - `default_lock_expiry`: the overlap lock expires after Laravel's 24 hour
     *   default, which a killed run leaves behind.
     * - `lock_stuck`: the lock is held while `drain.stalled` is not empty.
     * - `not_scheduled`: no entry, and no feature had a successful batch within
     *   `DashboardData::DRAIN_STALE_SECONDS`. With such a batch the worker runs
     *   some other way, and `scheduled` is false without a warning.
     *
     * @param  array<string, mixed>  $status
     * @return ScheduleAnswer|null
     */
    public function inspect(array $status): ?array
    {
        try {
            return $this->inspectSchedule($this->container->make(Schedule::class), $status);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Record that Laravel's scheduler starts `ranetrace:work`. It listens to
     * every task of the host's schedule, in the middle of `schedule:run`, so
     * it never throws.
     */
    public function recordStart(ScheduledTaskStarting $event): void
    {
        try {
            if ($this->workerCommand($event->task) !== null) {
                WorkerMarks::record(WorkerMarks::SCHEDULER_STARTED_KEY);
            }
        } catch (Throwable) {
            // The host's task runs whether or not this one was recognised.
        }
    }

    /**
     * What keeps every scheduled `ranetrace:work` from starting however well
     * the scheduler runs, as a `BLOCKED_BY_` code, or null for nothing.
     */
    public function blockedBy(): ?string
    {
        try {
            $events = $this->workerEvents();

            if ($events === []) {
                return null;
            }

            $events = $this->runnableHere($events);

            if ($events === []) {
                return self::BLOCKED_BY_ENVIRONMENT;
            }

            return $this->isPaused() && array_all($events, fn (Event $event): bool => ! $this->runsWhenPaused($event))
                ? self::BLOCKED_BY_PAUSE
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether every `ranetrace:work` entry of this environment has a condition
     * of its own on its line, so that no run of it is certain. False when
     * there is no entry or the schedule cannot be read.
     */
    public function isConditional(): bool
    {
        try {
            $events = $this->runnableHere($this->workerEvents());

            return $events !== [] && array_all($events, $this->hasOwnCondition(...));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Whether a `ranetrace:work` entry of this environment runs every minute.
     * False when there is no entry or the schedule cannot be read.
     */
    public function runsEveryMinuteHere(): bool
    {
        try {
            return array_any(
                $this->runnableHere($this->workerEvents()),
                fn (Event $event): bool => self::runsEveryMinute($event->expression),
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The latest moment up to $timestamp at which the scheduler was due to
     * start a `ranetrace:work` entry, or null when there is none or the
     * schedule cannot be read. An entry with a condition of its own may have
     * been skipped at that moment; $onlyUnconditional leaves such entries out.
     */
    public function latestDueAt(int $timestamp, bool $onlyUnconditional = false): ?int
    {
        try {
            $events = $this->runnableHere($this->workerEvents());

            if ($onlyUnconditional) {
                $events = array_filter($events, fn (Event $event): bool => ! $this->hasOwnCondition($event));
            }

            $due = array_map(
                fn (Event $event): int => (new CronExpression($event->expression))
                    ->getPreviousRunDate(
                        Carbon::createFromTimestamp($timestamp, $event->timezone ?: date_default_timezone_get()),
                        allowCurrentDate: true,
                    )
                    ->getTimestamp(),
                $events,
            );

            return $due === [] ? null : max($due);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<Event>
     */
    protected function workerEvents(): array
    {
        return array_values(array_filter(
            $this->container->make(Schedule::class)->events(),
            fn (Event $event): bool => $this->workerCommand($event) !== null,
        ));
    }

    /**
     * @param  list<Event>  $events
     * @return list<Event>
     */
    protected function runnableHere(array $events): array
    {
        $environment = app()->environment();

        return array_values(array_filter($events, fn (Event $event): bool => $event->runsInEnvironment($environment)));
    }

    /**
     * Whether the entry's line decides for itself which runs go ahead, with
     * `when()`, `skip()`, `between()` or `unlessBetween()`. The condition is
     * not run: it is the host's code.
     *
     * `withoutOverlapping()` puts its check of the lock among the same
     * callbacks, and a schedule group with a lock adds a second one. That
     * check is recognised by where Laravel declares it.
     */
    protected function hasOwnCondition(Event $event): bool
    {
        if ($this->callbacksOf($event, 'filters') !== []) {
            return true;
        }

        $lockChecks = array_map(
            $this->declarationOf(...),
            $this->callbacksOf((new Event($event->mutex, self::COMMAND))->withoutOverlapping(), 'rejects'),
        );

        return array_any(
            $this->callbacksOf($event, 'rejects'),
            fn (mixed $callback): bool => ! in_array($this->declarationOf($callback), $lockChecks, true),
        );
    }

    /**
     * The `filters` or the `rejects` of an entry, which Laravel gives no way
     * to read.
     *
     * @return array<int, mixed>
     */
    protected function callbacksOf(Event $event, string $property): array
    {
        return (new ReflectionProperty(Event::class, $property))->getValue($event);
    }

    /**
     * The file and line a closure is declared at, or null for a callback that
     * is no closure.
     */
    protected function declarationOf(mixed $callback): ?string
    {
        if (! $callback instanceof Closure) {
            return null;
        }

        $function = new ReflectionFunction($callback);

        return $function->getFileName().':'.$function->getStartLine();
    }

    /**
     * Whether the scheduler is paused, read as `schedule:run` reads it. False
     * on a Laravel version that cannot pause its schedule.
     */
    protected function isPaused(): bool
    {
        return property_exists(Schedule::class, 'pausable')
            && Schedule::$pausable
            && (bool) $this->container->make('cache.store')->get(self::PAUSED_KEY, false);
    }

    /**
     * Whether the entry is exempt from a pause. No entry is on a Laravel
     * version that cannot pause its schedule.
     */
    protected function runsWhenPaused(Event $event): bool
    {
        // @phpstan-ignore function.alreadyNarrowedType
        return method_exists($event, 'runsWhenPaused') && $event->runsWhenPaused();
    }

    /**
     * @param  array<string, mixed>  $status
     * @return ScheduleAnswer
     */
    protected function inspectSchedule(Schedule $schedule, array $status): array
    {
        $isDrainStalled = ! empty($status['drain']['stalled'] ?? []);

        $entries = [];
        foreach ($schedule->events() as $event) {
            $command = $this->workerCommand($event);

            if ($command === null) {
                continue;
            }

            $entries[] = $this->describe($event, $command, $isDrainStalled);
        }

        $warnings = [];

        if ($entries === [] && ! $this->hasRecentBatch($status)) {
            $warnings[] = self::WARNING_NOT_SCHEDULED;
        }

        foreach ([self::WARNING_LOCK_STUCK, self::WARNING_DEFAULT_LOCK_EXPIRY] as $code) {
            if (array_any($entries, fn (array $entry): bool => in_array($code, $entry['warnings'], true))) {
                $warnings[] = $code;
            }
        }

        return [
            'scheduled' => $entries !== [],
            'entries' => $entries,
            'warnings' => $warnings,
        ];
    }

    /**
     * The event's command from `ranetrace:work` on, or null when the event
     * does not run the worker. Closure and job events carry no command.
     */
    protected function workerCommand(Event $event): ?string
    {
        $command = $event->command ?? null;

        if (! is_string($command)) {
            return null;
        }

        if (preg_match('/(?<![\w:-])'.preg_quote(self::COMMAND, '/').'(?![\w:-]).*$/s', $command, $matches) !== 1) {
            return null;
        }

        return mb_scrub(mb_trim($matches[0], encoding: 'UTF-8'), 'UTF-8');
    }

    /**
     * @return ScheduleEntry
     */
    protected function describe(Event $event, string $command, bool $isDrainStalled): array
    {
        $withoutOverlapping = $event->withoutOverlapping;
        $expiresAfter = $withoutOverlapping ? (int) $event->expiresAt : null;
        $lockHeld = $withoutOverlapping ? $this->isLockHeld($event) : null;

        $warnings = [];

        if ($lockHeld === true && $isDrainStalled) {
            $warnings[] = self::WARNING_LOCK_STUCK;
        }

        if ($expiresAfter === self::DEFAULT_LOCK_EXPIRY_MINUTES) {
            $warnings[] = self::WARNING_DEFAULT_LOCK_EXPIRY;
        }

        return [
            'command' => $command,
            'expression' => mb_scrub($event->expression, 'UTF-8'),
            'has_condition' => $this->hasOwnCondition($event),
            'without_overlapping' => $withoutOverlapping,
            'lock_expires_after_minutes' => $expiresAfter,
            'lock_held' => $lockHeld,
            'warnings' => $warnings,
        ];
    }

    /**
     * Whether the overlap lock is held right now, or null when the mutex
     * cannot be read, such as when its cache store is down.
     */
    protected function isLockHeld(Event $event): ?bool
    {
        try {
            return (bool) $event->mutex->exists($event);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether any feature had a successful batch within the window that
     * defines a stalled drain.
     *
     * @param  array<string, mixed>  $status
     */
    protected function hasRecentBatch(array $status): bool
    {
        $now = Carbon::now()->timestamp;

        foreach ($status['drain']['last_batch'] ?? [] as $timestamp) {
            if (is_int($timestamp) && ($now - $timestamp) <= DashboardData::DRAIN_STALE_SECONDS) {
                return true;
            }
        }

        return false;
    }
}
