<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Config;
use Ranetrace\Laravel\Commands\RanetraceWorkCommand;
use Ranetrace\Laravel\Dashboard\DashboardData;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Support\WorkerSchedule;

/**
 * The `schedule` key of `ranetrace:status --json`, after checking that the
 * output holds it.
 *
 * @return array<string, mixed>|null
 */
function scheduleStatusJson(): ?array
{
    $status = statusJson();

    expect($status)->toHaveKey('schedule');

    return $status['schedule'];
}

/**
 * Schedule ranetrace:work every minute with an overlap lock that expires after
 * the given minutes, and hold that lock as a run in progress would.
 */
function scheduleTheWorkerWithItsLockHeld(int $lockExpiresAfterMinutes = 5): void
{
    $event = app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping($lockExpiresAfterMinutes);
    $event->mutex->create($event);
}

test('a worker scheduled with a five minute lock gets one healthy line and no warning', function (): void {
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->runInBackground();

    $output = statusOutput();

    expect($output)->toContain("Schedule\n")
        ->and($output)->toContain('✓ ranetrace:work runs every minute, overlap lock expires after 5 minutes')
        ->and($output)->not->toContain('Recommendations')
        ->and(scheduleStatusJson())->toBe([
            'scheduled' => true,
            'entries' => [[
                'command' => 'ranetrace:work',
                'expression' => '* * * * *',
                'has_condition' => false,
                'without_overlapping' => true,
                'lock_expires_after_minutes' => 5,
                'lock_held' => false,
                'warnings' => [],
            ]],
            'warnings' => [],
        ]);
});

test('a worker whose schedule line has a condition is listed with it', function (): void {
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->unlessBetween('01:00', '02:00');

    expect(statusOutput())->toContain('✓ ranetrace:work runs every minute when a condition on its line allows it, overlap lock expires after 5 minutes')
        ->and(scheduleStatusJson()['entries'][0]['has_condition'])->toBeTrue();
});

test('a worker scheduled with the bare withoutOverlapping() is warned about the 24 hour default and given the fix', function (): void {
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping()->runInBackground();

    $output = statusOutput();
    $json = scheduleStatusJson();

    expect($output)->toContain('! ranetrace:work runs every minute, overlap lock expires after 1440 minutes')
        ->and($output)->toContain("  1440 minutes is Laravel's 24 hour default.")
        ->and($output)->toContain('so nothing is sent for up to 24 hours.')
        ->and($output)->toContain('  → Change the line in routes/console.php to ->withoutOverlapping(5)')
        ->and($output)->toContain('Recommendations')
        ->and($output)->toContain('• Give the overlap lock of ranetrace:work an expiry: change its line in routes/console.php to ->withoutOverlapping(5)')
        ->and($output)->toContain('✓ Overall status: healthy')
        ->and($json['warnings'])->toBe([WorkerSchedule::WARNING_DEFAULT_LOCK_EXPIRY])
        ->and($json['entries'][0]['warnings'])->toBe(['default_lock_expiry'])
        ->and($json['entries'][0]['lock_expires_after_minutes'])->toBe(1440);
});

test('an explicit lock expiry other than the default gets no warning', function (int $minutes): void {
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping($minutes);

    expect(scheduleStatusJson()['warnings'])->toBe([])
        ->and(statusOutput())->not->toContain('Recommendations');
})->with([1, 60, 1439, 1441]);

test('a worker scheduled without an overlap lock gets no warning', function (): void {
    app(Schedule::class)->command('ranetrace:work')->everyMinute();

    $json = scheduleStatusJson();

    expect(statusOutput())->toContain('✓ ranetrace:work runs every minute, without an overlap lock')
        ->and($json['warnings'])->toBe([])
        ->and($json['entries'][0])->toMatchArray([
            'without_overlapping' => false,
            'lock_expires_after_minutes' => null,
            'lock_held' => null,
        ]);
});

test('a held lock while the drain is stalled is reported as stuck with the command that releases it', function (): void {
    stallTheEventsDrain();

    scheduleTheWorkerWithItsLockHeld();

    $output = statusOutput();
    $json = scheduleStatusJson();

    expect($output)->toContain('✗ ranetrace:work runs every minute, overlap lock expires after 5 minutes')
        ->and($output)->toContain('  The overlap lock is held while buffered items have waited over 10 minutes with no batch sent, so it looks stuck.')
        ->and($output)->toContain('  → Release it with php artisan schedule:clear-cache')
        ->and($output)->toContain('  ranetrace:work is scheduled, and its overlap lock looks stuck (see Schedule below).')
        ->and($output)->toContain('• Release the stuck overlap lock of ranetrace:work: php artisan schedule:clear-cache')
        ->and($output)->toContain('✗ Overall status: issues detected')
        ->and($output)->not->toContain('Is the ranetrace:work command scheduled')
        ->and($output)->not->toContain('Ensure ranetrace:work is scheduled')
        ->and($json['warnings'])->toBe([WorkerSchedule::WARNING_LOCK_STUCK])
        ->and($json['entries'][0]['lock_held'])->toBeTrue();
});

test('a held lock with nothing stalled is a run in progress and says nothing', function (): void {
    scheduleTheWorkerWithItsLockHeld();

    $json = scheduleStatusJson();

    expect(statusOutput())->toContain('✓ ranetrace:work runs every minute, overlap lock expires after 5 minutes')
        ->not->toContain('stuck')
        ->and($json['entries'][0]['lock_held'])->toBeTrue()
        ->and($json['warnings'])->toBe([]);
});

test('a held lock while only a paused feature waits too long is not called stuck', function (): void {
    // A paused feature is not dispatched, so the lock cannot be what holds it up.
    pauseFeaturesWithItemsWaiting(['events']);

    scheduleTheWorkerWithItsLockHeld();

    $json = scheduleStatusJson();

    expect(statusOutput())->toContain('! Paused and not sending: events')
        ->not->toContain('stuck')
        ->and($json['warnings'])->toBe([]);
});

test('a stalled drain with no held lock points past the schedule at the cron entry and the queue worker', function (): void {
    stallTheEventsDrain();
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5);

    $output = statusOutput();

    expect($output)->toContain("  ranetrace:work is scheduled. Check that the scheduler's own cron entry runs schedule:run every minute, and that a queue worker processes the batch jobs.")
        ->and($output)->toContain("• Check that the scheduler's own cron entry runs schedule:run every minute, and that a queue worker processes the batch jobs")
        ->and($output)->not->toContain('Is the ranetrace:work command scheduled')
        ->and($output)->not->toContain('Ensure ranetrace:work is scheduled')
        ->and(scheduleStatusJson()['warnings'])->toBe([]);
});

test('a stalled drain under a schedule line with a condition points at the condition before the cron entry', function (): void {
    stallTheEventsDrain();
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->when(false);

    expect(statusOutput())
        ->toContain('  ranetrace:work is scheduled, but a condition on its schedule line may hold it back. If the condition lets it run now, check that')
        ->toContain('• A condition on the schedule line of ranetrace:work may hold it back. If the condition lets it run now, check that')
        ->not->toContain('ranetrace:work is scheduled. Check that')
        ->not->toContain('• Check that the scheduler\'s own cron entry');
});

test('a buffer near capacity under a schedule line with a condition points at the condition', function (): void {
    fillTheEventsBufferNearCapacity();
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->when(false);

    expect(statusOutput())
        ->toContain('• ranetrace:work is scheduled, but a condition on its schedule line may hold it back. A run sends at most 1000 items per feature, so let it run every minute')
        ->not->toContain('ranetrace:work is scheduled every minute');
});

test('a schedule line of another environment does not hide the condition on the line of this one', function (Closure $arrange, string $advice): void {
    $arrange();
    $schedule = app(Schedule::class);
    $schedule->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->environments('production');
    $schedule->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->when(false);

    expect(statusOutput())->toContain($advice);
})->with([
    'the cause of a stalled drain' => [stallTheEventsDrain(...), '  ranetrace:work is scheduled, but a condition on its schedule line may hold it back.'],
    'the recommendation for a stalled drain' => [stallTheEventsDrain(...), '• A condition on the schedule line of ranetrace:work may hold it back.'],
    'a buffer near capacity' => [fillTheEventsBufferNearCapacity(...), '• ranetrace:work is scheduled, but a condition on its schedule line may hold it back.'],
]);

test('a buffer near capacity is not answered with the every minute line of another environment', function (): void {
    fillTheEventsBufferNearCapacity();
    $schedule = app(Schedule::class);
    $schedule->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->environments('production');
    $schedule->command('ranetrace:work')->everyFiveMinutes()->withoutOverlapping(5)->environments('testing');

    expect(statusOutput())
        ->toContain('• ranetrace:work is scheduled, but not every minute. A run sends at most 1000 items per feature, so schedule it every minute')
        ->not->toContain('ranetrace:work is scheduled every minute');
});

test('a buffer near capacity under a line that runs every minute here gets the same advice whatever other environments do', function (): void {
    fillTheEventsBufferNearCapacity();
    $schedule = app(Schedule::class);
    $schedule->command('ranetrace:work')->everyFiveMinutes()->withoutOverlapping(5)->environments('production');
    $schedule->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->environments('testing');

    expect(statusOutput())->toContain('• ranetrace:work is scheduled every minute. Check for a paused feature above');
});

test('a schedule whose every line belongs to another environment is named as the cause, not cron', function (Closure $arrange, array $lines): void {
    $arrange();
    $schedule = app(Schedule::class);
    $schedule->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->environments('production');
    $schedule->command('ranetrace:work --type=logs')->everyMinute()->withoutOverlapping(5)->environments(['staging', 'production']);

    $output = statusOutput();

    expect(array_diff($lines, explode("\n", $output)))->toBe([])
        ->and($output)->not->toContain("the scheduler's own cron entry")
        ->not->toContain('ranetrace:work is scheduled every minute');
})->with([
    'a stalled drain' => [stallTheEventsDrain(...), [
        '  ranetrace:work is scheduled, but no line of it runs in the testing environment. Add this environment to environments() on its line in the schedule.',
        '• ranetrace:work is scheduled, but no line of it runs in the testing environment. Add this environment to environments() on its line in the schedule',
    ]],
    'a buffer near capacity' => [fillTheEventsBufferNearCapacity(...), [
        '• ranetrace:work is scheduled, but no line of it runs in the testing environment. Add this environment to environments() on its line in the schedule',
    ]],
]);

test('a stalled drain under a line of this environment still points at cron when another environment has its own line', function (): void {
    stallTheEventsDrain();
    $schedule = app(Schedule::class);
    $schedule->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->environments('production');
    $schedule->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->environments('testing');

    expect(statusOutput())
        ->toContain("• Check that the scheduler's own cron entry runs schedule:run every minute")
        ->not->toContain('no line of it runs in the testing environment');
});

test('the lock another environment left behind does not take the place of the environment as the cause', function (): void {
    stallTheEventsDrain();
    $event = app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5)->environments('production');
    $event->mutex->create($event);

    expect(statusOutput())
        ->toContain('  ranetrace:work is scheduled, but no line of it runs in the testing environment.')
        ->toContain('• ranetrace:work is scheduled, but no line of it runs in the testing environment.');
});

test('a killed run under the default lock gets both the stuck lock and the expiry warning', function (): void {
    stallTheEventsDrain();

    scheduleTheWorkerWithItsLockHeld(1440);

    $output = statusOutput();

    expect($output)->toContain('✗ ranetrace:work runs every minute, overlap lock expires after 1440 minutes')
        ->and($output)->toContain('  → Release it with php artisan schedule:clear-cache')
        ->and($output)->toContain('  → Change the line in routes/console.php to ->withoutOverlapping(5)')
        ->and(scheduleStatusJson()['warnings'])->toBe(['lock_stuck', 'default_lock_expiry']);
});

test('a worker missing from the schedule with no recent batch is warned about, with the line to add', function (?int $batchSecondsAgo): void {
    if ($batchSecondsAgo !== null) {
        recordEventsBatchSecondsAgo($batchSecondsAgo);
    }

    $output = statusOutput();
    $lines = explode("\n", $output);

    expect($output)->toContain('✗ ranetrace:work was not found in the schedule')
        ->and($output)->toContain('✓ Overall status: healthy')
        ->and($output)->toContain('  Nothing is sent to Ranetrace until it runs every minute.')
        ->and($output)->toContain('  → Add this line to routes/console.php:')
        ->and($lines)->toContain('    '.WorkerSchedule::DOCUMENTED_LINE)
        ->and($output)->toContain('• Schedule ranetrace:work every minute in routes/console.php (the line is under Schedule above)')
        ->and(scheduleStatusJson())->toBe([
            'scheduled' => false,
            'entries' => [],
            'warnings' => [WorkerSchedule::WARNING_NOT_SCHEDULED],
        ]);
})->with([
    'never sent a batch' => [null],
    'last batch past the stalled-drain window' => [DashboardData::DRAIN_STALE_SECONDS + 1],
]);

test('a worker missing from the schedule that sent a batch recently runs some other way and gets no warning', function (): void {
    recordEventsBatchSecondsAgo(60);

    $output = statusOutput();

    expect($output)->toContain('✓ ranetrace:work was not found in the schedule, but a batch was sent in the last 10 minutes, so it runs some other way')
        ->and($output)->not->toContain('Recommendations')
        ->and(scheduleStatusJson())->toBe([
            'scheduled' => false,
            'entries' => [],
            'warnings' => [],
        ]);
});

test('the worker is recognised however it is scheduled', function (string $command, array $parameters, string $expected): void {
    app(Schedule::class)->command($command, $parameters)->everyMinute()->withoutOverlapping(5);

    $json = scheduleStatusJson();

    expect($json['scheduled'])->toBeTrue()
        ->and($json['entries'])->toHaveCount(1)
        ->and($json['entries'][0]['command'])->toBe($expected)
        ->and($json['warnings'])->toBe([]);
})->with([
    'by name' => ['ranetrace:work', [], 'ranetrace:work'],
    'by class name' => [RanetraceWorkCommand::class, [], 'ranetrace:work'],
    'with a type in the string' => ['ranetrace:work --type=errors', [], 'ranetrace:work --type=errors'],
    'with a type as a parameter' => ['ranetrace:work', ['--type' => 'errors'], "ranetrace:work --type='errors'"],
]);

test('closure, job and other command entries are ignored without error', function (): void {
    $schedule = app(Schedule::class);
    $schedule->call(fn (): null => null)->everyMinute();
    $schedule->job(SendBatchToRanetraceJob::class)->everyMinute();
    $schedule->command('ranetrace:status')->everyMinute();
    $schedule->command('ranetrace:pause-clear --all')->daily();
    $schedule->exec('echo ranetrace:workers')->everyMinute();

    expect(scheduleStatusJson())->toBe([
        'scheduled' => false,
        'entries' => [],
        'warnings' => [WorkerSchedule::WARNING_NOT_SCHEDULED],
    ]);
});

test('an event whose command is null is ignored without error', function (): void {
    $schedule = app(Schedule::class);
    $schedule->exec('ranetrace:work')->command = null;
    $schedule->command('ranetrace:work')->everyMinute()->withoutOverlapping(5);

    expect(scheduleStatusJson()['entries'])->toHaveCount(1);
});

test('with two entries the expiry warning names the one that has the default', function (): void {
    $schedule = app(Schedule::class);
    $schedule->command('ranetrace:work --type=errors')->everyMinute()->withoutOverlapping(5);
    $schedule->command('ranetrace:work --type=logs')->everyFiveMinutes()->withoutOverlapping();

    $output = statusOutput();
    $json = scheduleStatusJson();

    expect($output)->toContain('✓ ranetrace:work --type=errors runs every minute, overlap lock expires after 5 minutes')
        ->and($output)->toContain('! ranetrace:work --type=logs runs on the cron expression */5 * * * *, overlap lock expires after 1440 minutes')
        ->and($output)->toContain('• Give the overlap lock of ranetrace:work --type=logs an expiry')
        ->and($output)->not->toContain('• Give the overlap lock of ranetrace:work --type=errors')
        ->and(mb_substr_count($output, '→ Change the line in routes/console.php'))->toBe(1)
        ->and(array_column($json['entries'], 'warnings', 'command'))->toBe([
            'ranetrace:work --type=errors' => [],
            'ranetrace:work --type=logs' => ['default_lock_expiry'],
        ])
        ->and($json['warnings'])->toBe(['default_lock_expiry']);
});

test('a mutex that cannot be read costs the lock answer only', function (): void {
    stallTheEventsDrain();

    $event = app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5);
    $event->mutex = new class implements EventMutex
    {
        public function create(Event $event): bool
        {
            return true;
        }

        public function exists(Event $event): bool
        {
            throw new RuntimeException('Cache store is down');
        }

        public function forget(Event $event): void {}
    };

    $json = scheduleStatusJson();

    expect(statusOutput())->toContain('✓ ranetrace:work runs every minute, overlap lock expires after 5 minutes')
        ->and($json['entries'][0]['lock_held'])->toBeNull()
        ->and($json['warnings'])->toBe([]);
});

test('a schedule that cannot be resolved leaves the schedule out and asks whether the worker is scheduled', function (): void {
    stallTheEventsDrain();
    app()->bind(Schedule::class, fn (): never => throw new RuntimeException('No schedule here'));

    $output = statusOutput();

    expect(explode("\n", $output))->not->toContain('Schedule')
        ->and($output)->toContain('  Is the ranetrace:work command scheduled (every minute)?')
        ->and($output)->toContain('• Ensure ranetrace:work is scheduled every minute (see documentation)')
        ->and(scheduleStatusJson())->toBeNull();
});

test('a buffer near capacity under a worker scheduled every minute points at pauses and the queue worker', function (): void {
    fillTheEventsBufferNearCapacity();
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5);

    expect(statusOutput())
        ->toContain('• Buffers approaching capacity, data may be dropped: events')
        ->toContain('• ranetrace:work is scheduled every minute. Check for a paused feature above, and that a queue worker processes the batch jobs: a run sends at most 1000 items per feature')
        ->not->toContain('running on schedule');
});

test('a buffer near capacity under a worker scheduled less often than every minute says to schedule it every minute', function (): void {
    fillTheEventsBufferNearCapacity();
    app(Schedule::class)->command('ranetrace:work')->everyFiveMinutes()->withoutOverlapping(5);

    expect(statusOutput())
        ->toContain('• ranetrace:work is scheduled, but not every minute. A run sends at most 1000 items per feature, so schedule it every minute')
        ->not->toContain('running on schedule');
});

test('a buffer near capacity with the worker missing from the schedule leaves the advice to the schedule recommendation', function (): void {
    fillTheEventsBufferNearCapacity();

    $output = statusOutput();

    expect($output)
        ->toContain('• Buffers approaching capacity, data may be dropped: events')
        ->toContain('• Schedule ranetrace:work every minute in routes/console.php (the line is under Schedule above)')
        ->not->toContain('running on schedule')
        ->and(mb_substr_count($output, '• '))->toBe(2);
});

test('a buffer near capacity under a worker that runs some other way says to check that it runs every minute', function (): void {
    fillTheEventsBufferNearCapacity();
    recordEventsBatchSecondsAgo(60);

    expect(statusOutput())
        ->toContain('• ranetrace:work is not in the schedule. Check that whatever runs it does so every minute')
        ->not->toContain('running on schedule');
});

test('a buffer near capacity whose drain is also stalled gets the stalled advice once and no second one', function (): void {
    fillTheEventsBufferNearCapacity();
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5);

    $output = statusOutput();

    expect($output)
        ->toContain('• Buffers approaching capacity, data may be dropped: events')
        ->toContain("• Check that the scheduler's own cron entry runs schedule:run every minute, and that a queue worker processes the batch jobs")
        ->not->toContain('ranetrace:work is scheduled every minute. Check for a paused feature')
        ->not->toContain('running on schedule');
});

test('a buffer near capacity whose feature is paused and not sending leaves the advice to the paused line', function (): void {
    fillTheEventsBufferNearCapacity();
    pauseFeaturesWithItemsWaiting(['events']);
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5);

    $output = statusOutput();

    expect($output)
        ->toContain('• Buffers approaching capacity, data may be dropped: events')
        ->toContain('• Paused and not sending: events.')
        ->not->toContain('ranetrace:work is scheduled every minute. Check for a paused feature')
        ->and(mb_substr_count($output, '• '))->toBe(2);
});

test('a buffer near capacity keeps its advice while only another feature is paused and not sending', function (): void {
    pauseFeaturesWithItemsWaiting(['errors']);
    fillTheEventsBufferNearCapacity();
    app(Schedule::class)->command('ranetrace:work')->everyMinute()->withoutOverlapping(5);

    expect(statusOutput())
        ->toContain('• Paused and not sending: errors.')
        ->toContain('• ranetrace:work is scheduled every minute. Check for a paused feature above, and that a queue worker processes the batch jobs: a run sends at most 1000 items per feature');
});

test('a buffer near capacity with a schedule that cannot be read asks whether the worker runs on schedule', function (): void {
    fillTheEventsBufferNearCapacity();
    app()->bind(Schedule::class, fn (): never => throw new RuntimeException('No schedule here'));

    expect(statusOutput())->toContain('• Check if ranetrace:work command is running on schedule');
});

test('a buffer near capacity whose drain is stalled under a schedule that cannot be read gets one schedule line', function (): void {
    fillTheEventsBufferNearCapacity();
    $this->travel(DashboardData::DRAIN_STALE_SECONDS + 1)->seconds();
    app()->bind(Schedule::class, fn (): never => throw new RuntimeException('No schedule here'));

    $output = statusOutput();

    expect($output)
        ->toContain('• Buffers approaching capacity, data may be dropped: events')
        ->toContain('• Ensure ranetrace:work is scheduled every minute (see documentation)')
        ->not->toContain('running on schedule')
        ->and(mb_substr_count($output, '• '))->toBe(3);
});

test('a buffer near capacity whose feature is paused and not sending under a schedule that cannot be read leaves the advice to the paused line', function (): void {
    fillTheEventsBufferNearCapacity();
    pauseFeaturesWithItemsWaiting(['events']);
    app()->bind(Schedule::class, fn (): never => throw new RuntimeException('No schedule here'));

    $output = statusOutput();

    expect($output)
        ->toContain('• Buffers approaching capacity, data may be dropped: events')
        ->toContain('• Paused and not sending: events.')
        ->not->toContain('running on schedule')
        ->and(mb_substr_count($output, '• '))->toBe(2);
});

test('a disabled installation is still told when the worker is missing from the schedule', function (): void {
    // The schedule line lives in code that is the same in every environment,
    // so its absence is worth knowing where Ranetrace is switched off too.
    Config::set('ranetrace.enabled', false);

    expect(statusOutput())
        ->toContain('✗ ranetrace:work was not found in the schedule')
        ->toContain('• Schedule ranetrace:work every minute in routes/console.php (the line is under Schedule above)');
});

test('a scheduled command that is not valid UTF-8 still gives valid JSON', function (): void {
    app(Schedule::class)->command("ranetrace:work --type=\xB1")->everyMinute()->withoutOverlapping(5);

    $json = scheduleStatusJson();

    expect($json['entries'][0]['command'])->toStartWith('ranetrace:work --type=')
        ->and(mb_check_encoding($json['entries'][0]['command'], 'UTF-8'))->toBeTrue();
});

test('the schedule output has no all-caps words besides acronyms', function (): void {
    stallTheEventsDrain();

    scheduleTheWorkerWithItsLockHeld(1440);
    $troubled = statusOutput();

    app()->instance(Schedule::class, new Schedule);
    $missing = statusOutput();

    foreach ([$troubled, $missing] as $output) {
        expect(allCapsWordsBesidesAcronyms($output))->toBe([]);
    }
});
