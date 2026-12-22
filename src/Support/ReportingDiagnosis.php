<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Ranetrace\Laravel\Dashboard\DashboardData;
use Ranetrace\Laravel\Services\RanetraceApiClient;

/**
 * Which part of the road to Ranetrace keeps an application from reporting, for
 * `ranetrace:status`: the scheduler that starts `ranetrace:work`, the queue
 * worker that runs its jobs, or the ingest key.
 *
 * A part is called ok or failed only on evidence: what it recorded when it
 * last did its work ({@see WorkerMarks}), and for the key the API's own answer.
 * Without evidence it is unknown, with the reason. Command only: it asks the
 * API, which the web dashboard never does, and it needs the schedule, which a
 * web request does not have.
 *
 * @phpstan-import-type ScheduleAnswer from WorkerSchedule
 *
 * @phpstan-type Finding array{state: ReportingState, detail: string, advice: ?string}
 */
class ReportingDiagnosis
{
    /**
     * How long after its due time a run may still be starting. The scheduler
     * starts the entries of a schedule one after another, and a task in front
     * of `ranetrace:work` that does not run in the background holds it up.
     */
    protected const int SCHEDULER_GRACE_SECONDS = 300;

    /**
     * From how long a queued heartbeat counts as waiting. A worker that was
     * busy with one long job is not behind.
     */
    protected const int WORKER_BUSY_SECONDS = 120;

    /**
     * How long a heartbeat gets for its request before its answer is expected.
     */
    protected const int HEARTBEAT_ANSWER_SECONDS = 15;

    /**
     * Ends the detail of a scheduler that did not start `ranetrace:work` while
     * a condition on the schedule line may be what skipped it.
     */
    protected const string HELD_BACK = ', and a condition on its schedule line may hold it back';

    protected const array PARTS = [
        'scheduler' => 'the scheduler',
        'queue_worker' => 'the queue worker',
        'key' => 'the key',
    ];

    public function __construct(
        protected WorkerSchedule $workerSchedule,
        protected RanetraceApiClient $client,
    ) {}

    /**
     * Judge the three parts against a `DashboardData::collectStatus()` array
     * with the `schedule` key of `WorkerSchedule::inspect()` added.
     *
     * `causes` lists the parts that failed and `unknown` the ones nothing can
     * be said about; with both empty all three work. `answer` says the same in
     * words. Each part has its `state` (ok, fail or unknown), a `detail`, an
     * `advice` or null, and the evidence as Unix timestamps or null.
     * `key.result` is a {@see KeyAnswer} value.
     *
     * @param  array<string, mixed>  $status
     * @return array{
     *     answer: string,
     *     causes: list<string>,
     *     unknown: list<string>,
     *     scheduler: array<string, mixed>,
     *     queue_worker: array<string, mixed>,
     *     key: array<string, mixed>,
     * }
     */
    public function diagnose(array $status): array
    {
        $marks = WorkerMarks::read();

        $findings = [
            'scheduler' => $this->scheduler($status, $marks) + [
                'last_started' => $marks['scheduler_started'] ?? null,
                'last_run' => $marks['work_ran'] ?? null,
            ],
            'queue_worker' => $this->queueWorker($status, $marks) + [
                'last_run' => $marks['heartbeat_ran'] ?? null,
                'waiting_since' => $marks['heartbeat_waiting_since'] ?? null,
            ],
            'key' => $this->key($status, $marks),
        ];

        return [
            'answer' => $this->answer($status, $findings),
            'causes' => $this->partsInState($findings, ReportingState::Fail),
            'unknown' => $this->partsInState($findings, ReportingState::Unknown),
            ...$findings,
        ];
    }

    /**
     * @param  array<string, mixed>  $status
     * @param  array{scheduler_started: ?int, work_ran: ?int, heartbeat_ran: ?int, heartbeat_waiting_since: ?int}|null  $marks
     * @return Finding
     */
    protected function scheduler(array $status, ?array $marks): array
    {
        /** @var ScheduleAnswer|null $schedule */
        $schedule = $status['schedule'];
        $lastRun = $marks['work_ran'] ?? null;
        $ranLately = $this->isWithin($lastRun, DashboardData::DRAIN_STALE_SECONDS);

        if ($schedule !== null && ! $schedule['scheduled']) {
            // The warning is left out when a batch was sent lately, so
            // something does run the command.
            if ($ranLately || $schedule['warnings'] === []) {
                return $this->unknown(
                    'ranetrace:work is not in the schedule, yet it ran lately, by hand or started by something else',
                    'If nothing else starts it every minute, add it to routes/console.php: '.WorkerSchedule::DOCUMENTED_LINE,
                );
            }

            return $this->failed(
                'ranetrace:work is not in the schedule',
                'Add it to routes/console.php: '.WorkerSchedule::DOCUMENTED_LINE,
            );
        }

        $blockedBy = $this->workerSchedule->blockedBy();

        if ($blockedBy === WorkerSchedule::BLOCKED_BY_ENVIRONMENT) {
            return $this->failed(
                'the schedule does not run ranetrace:work in the '.app()->environment().' environment',
                'Add this environment to environments() on its line in the schedule',
            );
        }

        if ($blockedBy === WorkerSchedule::BLOCKED_BY_PAUSE) {
            return $this->failed('the scheduler is paused', 'Run php artisan schedule:resume');
        }

        if ($marks === null) {
            return $this->unknown(...$this->unreadableStore($status));
        }

        // The schedule cannot be read, or holds an entry with no due time.
        $dueAt = $this->workerSchedule->latestDueAt($this->now() - self::SCHEDULER_GRACE_SECONDS);

        if ($schedule === null || $dueAt === null) {
            return match (true) {
                $lastRun === null => $this->noRecord($status, 'ranetrace:work has not run yet, as far as this package recorded'),
                $ranLately => $this->ok('ranetrace:work ran '.$this->ago($lastRun)),
                default => $this->stopped('ranetrace:work last ran '.$this->ago($lastRun), $this->cronAdvice()),
            };
        }

        $lastStarted = $marks['scheduler_started'];

        if ($lastStarted === null) {
            $detail = 'the scheduler has not started ranetrace:work yet, as far as this package recorded';

            return $this->noRecord($status, $this->workerSchedule->isConditional() ? $detail.self::HELD_BACK : $detail);
        }

        if ($lastStarted < $dueAt) {
            $detail = 'the scheduler last started ranetrace:work '.$this->ago($lastStarted);
            $isLockHeld = array_any($schedule['entries'], fn (array $entry): bool => $entry['lock_held'] === true);

            if (! $isLockHeld && ! app()->isDownForMaintenance() && ! $this->missedCertainRun($lastStarted)) {
                return $this->unknown(
                    $detail.self::HELD_BACK,
                    'Check that condition in the schedule. If it lets ranetrace:work run now, check that the server\'s cron runs php artisan schedule:run every minute',
                );
            }

            return $this->stopped(
                $detail,
                $isLockHeld
                    ? 'Its overlap lock is still held, which skips every run. Release it with php artisan schedule:clear-cache'
                    : $this->cronAdvice(),
            );
        }

        if ($lastRun === null) {
            return $this->unknown(
                'the scheduler started ranetrace:work '.$this->ago($lastStarted).', but no run is recorded yet',
                'Run this command again in a minute. If it says the same, run php artisan ranetrace:work by hand to see what stops it',
            );
        }

        if ($lastRun < $dueAt) {
            return $this->failed(
                'the scheduler starts ranetrace:work, but it last ran '.$this->ago($lastRun),
                'Run php artisan ranetrace:work by hand, as the user the scheduler runs as, to see what stops it',
            );
        }

        return $this->ok('started ranetrace:work '.$this->ago($lastStarted));
    }

    /**
     * @param  array<string, mixed>  $status
     * @param  array{scheduler_started: ?int, work_ran: ?int, heartbeat_ran: ?int, heartbeat_waiting_since: ?int}|null  $marks
     * @return Finding
     */
    protected function queueWorker(array $status, ?array $marks): array
    {
        if (! BatchConfig::featureWaitsForWorker('ranetrace.batch')) {
            return $this->ok("none needed, the {$status['config']['queue_connection']} queue connection runs jobs itself");
        }

        if ($marks === null) {
            return $this->unknown(...$this->unreadableStore($status));
        }

        $lastRun = $marks['heartbeat_ran'];
        $waitingSince = $marks['heartbeat_waiting_since'];
        $lastBatch = $this->lastBatch($status);

        if ($waitingSince !== null && ! $this->isWithin($waitingSince, self::WORKER_BUSY_SECONDS)) {
            $waited = $this->duration($waitingSince);

            if ($lastBatch !== null && $lastBatch >= $waitingSince && $this->isWithin($lastBatch, DashboardData::DRAIN_STALE_SECONDS)) {
                return $this->ok("sent a batch {$this->ago($lastBatch)}, but it is behind: a job has waited {$waited}");
            }

            if ($this->isWithin($waitingSince, DashboardData::DRAIN_STALE_SECONDS)) {
                return $this->unknown(
                    "a job has waited {$waited}, so the queue is busy or no worker runs",
                    'Run this command again in a few minutes. '.$this->workerAdvice($status),
                );
            }

            return $this->stopped(
                "a job has waited {$waited} and no worker ran it",
                $this->workerAdvice($status),
            );
        }

        $lastProof = max($lastRun, $lastBatch);

        if ($this->isWithin($lastProof, $this->runInterval())) {
            return $this->ok('ran a Ranetrace job '.$this->ago($lastProof));
        }

        return match (true) {
            $waitingSince !== null => $this->unknown(
                'the first job was queued '.$this->ago($waitingSince).' and has not run yet',
                'Run this command again in a few minutes',
            ),
            ! $status['config']['enabled'] => $this->unknown('no heartbeat is queued for it while Ranetrace is switched off'),
            ! $status['config']['api_key_configured'] => $this->unknown('nothing is queued for it without a key'),
            $this->isPaused($status) => $this->unknown('nothing is queued for it while everything is paused'),
            $marks['work_ran'] === null => $this->noRecord($status, 'ranetrace:work has not run yet, so nothing was queued for it'),
            ! $this->isWithin($marks['work_ran'], $this->runInterval()) => $this->unknown(
                'nothing was queued for it since ranetrace:work last ran, '.$this->ago($marks['work_ran']),
                $this->workerSchedule->isConditional()
                    ? 'Run this command again once ranetrace:work has run'
                    : 'Get the scheduler going first, then run this command again',
            ),
            default => $this->unknown(
                'ranetrace:work runs, but no job of it was queued lately',
                'Run this command again in a few minutes. If it says the same, search the ranetrace_internal log for "Heartbeat job could not be dispatched"',
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $status
     * @param  array{scheduler_started: ?int, work_ran: ?int, heartbeat_ran: ?int, heartbeat_waiting_since: ?int}|null  $marks
     * @return array{state: ReportingState, detail: string, advice: ?string, result: KeyAnswer}
     */
    protected function key(array $status, ?array $marks): array
    {
        if (! $status['config']['enabled']) {
            return $this->unknown('not checked while Ranetrace is switched off') + ['result' => KeyAnswer::NotChecked];
        }

        $check = $this->client->checkKey();
        $api = $this->client->baseUrl();

        $finding = match ($check['answer']) {
            KeyAnswer::Accepted => $this->acceptedKey($status, $marks, $api),
            KeyAnswer::Refused => $this->failed(
                "{$api} refused it",
                'Copy the key from the website\'s API key page into RANETRACE_KEY, run php artisan config:cache if you cache the config, and php artisan queue:restart',
            ),
            KeyAnswer::Missing => $this->failed(
                'RANETRACE_KEY is not set',
                'Copy the key from the website\'s API key page into it',
            ),
            KeyAnswer::Throttled => $this->unknown(
                "{$api} was asked too often to answer, which says nothing about the key",
                sprintf('Run this command again in %s', $check['retry_after'] === null ? 'a minute' : DashboardData::formatDuration(max(1, $check['retry_after']))),
            ),
            KeyAnswer::Unreachable => $this->unknown(
                "could not reach {$api}: {$check['cause']}",
                'While this server cannot reach it nothing arrives, whatever the key. Check its network, firewall and RANETRACE_BASE_URL',
            ),
            default => $this->unknown(
                "{$api} answered {$check['status']}, which says nothing about the key",
                'Run this command again later. If it says the same, check RANETRACE_BASE_URL and any proxy in between',
            ),
        };

        return $finding + ['result' => $check['answer']];
    }

    /**
     * The key this process read is good. The workers read theirs when they
     * started, so while they run heartbeats and none is accepted, theirs may
     * be another one.
     *
     * @param  array<string, mixed>  $status
     * @param  array{scheduler_started: ?int, work_ran: ?int, heartbeat_ran: ?int, heartbeat_waiting_since: ?int}|null  $marks
     * @return Finding
     */
    protected function acceptedKey(array $status, ?array $marks, string $api): array
    {
        $lastRun = $marks['heartbeat_ran'] ?? null;
        $lastAccepted = $status['heartbeat']['last_sent'];

        $isWorkerRefused = $lastRun !== null
            && $this->isWithin($lastRun, $this->runInterval())
            && ! $this->isWithin($lastRun, self::HEARTBEAT_ANSWER_SECONDS)
            && ! $this->isWithin($lastAccepted, $this->runInterval());

        if ($isWorkerRefused) {
            return $this->unknown(
                "{$api} accepts it here, but took no heartbeat from the queue worker lately, which may still hold an older key",
                'Run php artisan queue:restart. The reason is in the ranetrace_internal log, at "Heartbeat was not accepted"',
            );
        }

        return $this->ok("accepted by {$api}");
    }

    /**
     * @param  array<string, mixed>  $status
     * @param  array<string, array<string, mixed>>  $findings
     */
    protected function answer(array $status, array $findings): string
    {
        if (! $status['config']['enabled']) {
            return 'Ranetrace is switched off here, so nothing new is captured. Items already buffered are still sent.';
        }

        $causes = $this->partsInState($findings, ReportingState::Fail);
        $unknown = $this->partsInState($findings, ReportingState::Unknown);

        $isUnreachable = $findings['key']['result'] === KeyAnswer::Unreachable;

        $sentences = [];

        if ($causes !== []) {
            $sentences[] = sprintf(
                '%s %s.',
                count($causes) === 1 ? 'The cause is' : 'The causes are',
                $this->enumerate(array_map(fn (string $part): string => self::PARTS[$part], $causes)),
            );
        } elseif ($unknown === []) {
            $sentences[] = 'All three are fine: the scheduler, the queue worker and the key.';
        } elseif (! $isUnreachable) {
            $sentences[] = 'No cause found so far.';
        }

        // None of the three parts, yet reason enough by itself.
        if ($isUnreachable) {
            $sentences[] = 'This server can\'t reach Ranetrace right now, so nothing arrives.';
        }

        foreach ($unknown as $part) {
            $sentences[] = sprintf('Can\'t tell about %s yet: %s.', self::PARTS[$part], $findings[$part]['detail']);
        }

        if ($this->isPaused($status)) {
            $pause = $status['pauses']['global'];

            $sentences[] = "Nothing is sent before {$pause['paused_until']}, because everything is paused (reason: {$pause['reason']}). Once the cause is fixed, end the pause with php artisan ranetrace:pause-clear --global.";
        }

        return implode(' ', $sentences);
    }

    /**
     * @param  array<string, array<string, mixed>>  $findings
     * @return list<string>
     */
    protected function partsInState(array $findings, ReportingState $state): array
    {
        return array_keys(array_filter($findings, fn (array $finding): bool => $finding['state'] === $state));
    }

    /**
     * @param  non-empty-list<string>  $names
     */
    protected function enumerate(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' and '.$last;
    }

    /**
     * @return Finding
     */
    protected function ok(string $detail): array
    {
        return ['state' => ReportingState::Ok, 'detail' => $detail, 'advice' => null];
    }

    /**
     * @return Finding
     */
    protected function failed(string $detail, string $advice): array
    {
        return ['state' => ReportingState::Fail, 'detail' => $detail, 'advice' => $advice];
    }

    /**
     * @return Finding
     */
    protected function unknown(string $detail, ?string $advice = null): array
    {
        return ['state' => ReportingState::Unknown, 'detail' => $detail, 'advice' => $advice];
    }

    /**
     * A part that did its work before and no longer does. In maintenance mode
     * that is what `php artisan down` is for, and no fault.
     *
     * @return Finding
     */
    protected function stopped(string $detail, string $advice): array
    {
        if (app()->isDownForMaintenance()) {
            return $this->unknown(
                $detail.', and the application is in maintenance mode, which stops the scheduler and the queue workers',
                'Run this command again after php artisan up',
            );
        }

        return $this->failed($detail, $advice);
    }

    /**
     * Nothing was recorded. The marks start with the version of the package
     * that writes them, so right after an update nothing else can be said.
     *
     * @param  array<string, mixed>  $status
     * @return Finding
     */
    protected function noRecord(array $status, string $detail): array
    {
        $store = $status['config']['cache_driver'];

        if (config("cache.stores.{$store}.driver") === 'array') {
            return $this->unknown(
                "nothing can be recorded in the {$store} cache store, which forgets everything when a process ends",
                'Point RANETRACE_BATCH_CACHE_DRIVER at a store all processes share, such as redis or database',
            );
        }

        $when = $this->workerSchedule->isConditional()
            ? 'once the condition on its schedule line lets ranetrace:work run'
            : 'in a few minutes';

        return $this->unknown(
            $detail,
            "Run this command again {$when}. If it says the same, the scheduler does not run, or this server does not share its cache store with the one that runs it. ".$this->cronAdvice(),
        );
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array{0: string, 1: string}
     */
    protected function unreadableStore(array $status): array
    {
        return [
            "the {$status['config']['cache_driver']} cache store could not be read",
            'Check that the cache store works. Ranetrace buffers in it, so nothing is captured or sent without it',
        ];
    }

    protected function cronAdvice(): string
    {
        return 'Check that the server\'s cron runs php artisan schedule:run every minute';
    }

    /**
     * @param  array<string, mixed>  $status
     */
    protected function workerAdvice(array $status): string
    {
        $queue = BatchConfig::describeQueue($status['config']['queue_landing'], $status['config']['queue_connection'], $status['config']['queue_name']);

        return "Check that php artisan queue:work or Horizon runs, and that it listens on this queue: {$queue}";
    }

    /**
     * Whether a run was due after the last one the scheduler started, on a
     * schedule line without a condition that may have skipped it.
     */
    protected function missedCertainRun(int $lastStarted): bool
    {
        $dueAt = $this->workerSchedule->latestDueAt($this->now() - self::SCHEDULER_GRACE_SECONDS, onlyUnconditional: true);

        return $dueAt !== null && $lastStarted < $dueAt;
    }

    /**
     * How long ago a run of `ranetrace:work` may be while its schedule is
     * kept: the stale window, or longer for a schedule that runs it less
     * often than that.
     */
    protected function runInterval(): int
    {
        $dueAt = $this->workerSchedule->latestDueAt($this->now() - self::SCHEDULER_GRACE_SECONDS);

        return max(DashboardData::DRAIN_STALE_SECONDS, $dueAt === null ? 0 : $this->now() - $dueAt);
    }

    /**
     * @param  array<string, mixed>  $status
     */
    protected function lastBatch(array $status): ?int
    {
        $sent = array_filter($status['drain']['last_batch'], is_int(...));

        return $sent === [] ? null : max($sent);
    }

    /**
     * @param  array<string, mixed>  $status
     */
    protected function isPaused(array $status): bool
    {
        return $status['pauses']['global']['paused'] ?? false;
    }

    protected function isWithin(?int $timestamp, int $seconds): bool
    {
        return $timestamp !== null && $this->now() - $timestamp <= $seconds;
    }

    protected function ago(int $timestamp): string
    {
        return DashboardData::describeLastHeartbeat($timestamp);
    }

    protected function duration(int $since): string
    {
        return DashboardData::formatDuration($this->now() - $since);
    }

    protected function now(): int
    {
        return now()->getTimestamp();
    }
}
