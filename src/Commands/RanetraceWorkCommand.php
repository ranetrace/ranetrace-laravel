<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Commands;

use Illuminate\Console\Command;
use Ranetrace\Laravel\Jobs\RefreshDataCenterRangesJob;
use Ranetrace\Laravel\Jobs\SendBatchToRanetraceJob;
use Ranetrace\Laravel\Jobs\SendHeartbeatToRanetraceJob;
use Ranetrace\Laravel\Logging\LoggingConfig;
use Ranetrace\Laravel\Ranetrace;
use Ranetrace\Laravel\Services\ExpiredCacheRows;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;
use Ranetrace\Laravel\Services\RanetracePauseManager;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\CoreConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Support\SwitchConfig;
use Ranetrace\Laravel\Support\WorkerMarks;
use Ranetrace\Php\Http\Heartbeat;
use Throwable;

class RanetraceWorkCommand extends Command
{
    protected $signature = 'ranetrace:work
                            {--type= : Specific type to process (errors, events, logs, page_visits, javascript_errors)}';

    protected $description = 'Process pending Ranetrace batches and send to the API';

    public function handle(RanetraceBatchBuffer $buffer, RanetracePauseManager $pauseManager): int
    {
        $specificType = $this->option('type');

        if ($specificType !== null && ! in_array($specificType, RanetraceBatchBuffer::TYPES, true)) {
            $this->error("Unknown type: {$specificType}");
            $this->line('Valid types: '.implode(', ', RanetraceBatchBuffer::TYPES));

            return self::FAILURE;
        }

        WorkerMarks::record(WorkerMarks::WORK_RAN_KEY);
        LoggingConfig::warnAboutUnknownLevels();
        SwitchConfig::writeWarnings();

        // Pause/buffer state lives in the cache and dispatch hits the queue. If
        // either backend is down, fail cleanly (log + non-zero exit) instead of
        // throwing an uncaught exception on every scheduled run: there is nothing
        // to drain anyway, and ranetrace:status remains the diagnostic.
        try {
            return $this->dispatchBatches($buffer, $pauseManager, $specificType);
        } catch (Throwable $e) {
            InternalLogger::error('ranetrace:work failed to read buffer/pause state or dispatch', [
                'exception' => $e->getMessage(),
            ]);
            $this->error('Ranetrace: ranetrace:work could not run. Is the cache/queue backend available? See the ranetrace_internal log.');

            return self::FAILURE;
        }
    }

    /**
     * Dispatch one batch job per drainable, non-paused feature type.
     */
    protected function dispatchBatches(RanetraceBatchBuffer $buffer, RanetracePauseManager $pauseManager, ?string $specificType): int
    {
        // A pause says nothing to a process that cannot send at all.
        if (! CoreConfig::hasIngestKey()) {
            return $this->reportMissingKey($buffer, $specificType);
        }

        $globalPause = $pauseManager->getGlobalPause();

        if ($pauseManager->isActive($globalPause)) {
            $this->warn('Ranetrace is globally paused until '.$globalPause['paused_until'].' (reason: '.$globalPause['reason'].')');

            return self::SUCCESS;
        }

        $types = $specificType !== null ? [$specificType] : RanetraceBatchBuffer::TYPES;
        $sentCount = 0;

        foreach ($types as $type) {
            $count = $buffer->count($type);

            // Only a run that asked for this type is told of its pause while
            // nothing waits.
            if ($count === 0 && $specificType === null) {
                continue;
            }

            $featurePause = $pauseManager->getFeaturePause($type);

            if ($pauseManager->isActive($featurePause)) {
                $this->warn("Feature '{$type}' is paused until ".$featurePause['paused_until'].' (reason: '.$featurePause['reason'].')');

                continue;
            }

            if ($count === 0) {
                continue;
            }

            // Dispatch batch job to send items
            SendBatchToRanetraceJob::dispatch($type);

            $this->info("Dispatched batch job for {$type}: {$count} items");
            $sentCount++;
        }

        if ($sentCount === 0) {
            $this->info('No batches to send.');
        } else {
            $this->info("Dispatched {$sentCount} batch job(s).");
        }

        $this->dispatchHeartbeat();
        $this->dispatchDataCenterRangesRefresh();
        $this->deleteExpiredCacheRows();

        return self::SUCCESS;
    }

    /**
     * Dispatch at most one heartbeat per interval, whatever the buffers hold,
     * whichever `--type` this run has and however many runs overlap.
     *
     * It never changes the exit code or costs the batches anything. A claim is
     * kept when the dispatch throws, so a broken queue is tried once an
     * interval rather than on every run.
     */
    protected function dispatchHeartbeat(): void
    {
        try {
            if (! SwitchConfig::isOn('ranetrace.enabled')) {
                return;
            }

            if (! BatchConfig::cacheStore()->add(SendHeartbeatToRanetraceJob::DISPATCH_CLAIM_KEY, now()->timestamp, Heartbeat::INTERVAL_SECONDS)) {
                return;
            }

            // Read before the dispatch: a worker may have run the job by the
            // time it returns, and that run has to count as the later one.
            $queuedAt = now()->getTimestamp();

            SendHeartbeatToRanetraceJob::dispatch();

            WorkerMarks::recordHeartbeatQueued($queuedAt);

            $this->info('Dispatched heartbeat job.');
        } catch (Throwable $e) {
            InternalLogger::warning('Heartbeat job could not be dispatched', [
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Dispatch at most one download of the data center range list per claim,
     * and only while the page-visit filter that reads it can run. The claim
     * lasts a day. It is shortened to an hour by the job when the download
     * does not succeed, and here when the job cannot be dispatched, so a
     * broken queue is tried once an hour. Like the heartbeat, it never changes
     * the exit code.
     */
    protected function dispatchDataCenterRangesRefresh(): void
    {
        try {
            if (! Ranetrace::isCaptureEnabled('website_analytics')
                || ! SwitchConfig::isOn('ranetrace.website_analytics.bot_detection.exclude_data_center_ips')) {
                return;
            }

            if (! BatchConfig::cacheStore()->add(RefreshDataCenterRangesJob::DISPATCH_CLAIM_KEY, now()->getTimestamp(), RefreshDataCenterRangesJob::DISPATCH_CLAIM_SECONDS)) {
                return;
            }

            try {
                RefreshDataCenterRangesJob::dispatch();
            } catch (Throwable $e) {
                RefreshDataCenterRangesJob::retrySooner();

                throw $e;
            }

            $this->info('Dispatched data center range refresh job.');
        } catch (Throwable $e) {
            InternalLogger::warning('Data center range refresh job could not be dispatched', [
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Like the heartbeat, it never changes the exit code. A claim is kept when
     * the delete throws, so the warning is written once per claim.
     */
    protected function deleteExpiredCacheRows(): void
    {
        try {
            app(ExpiredCacheRows::class)->delete();
        } catch (Throwable $e) {
            InternalLogger::warning('Expired cache rows could not be deleted', [
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Without an ingest key nothing is dispatched (the batch job would take
     * nothing either, see `SendBatchToRanetraceJob::handle()`). The run fails
     * only while items wait. Nothing is captured without a key, so an app that
     * runs the schedule without one, such as a local or staging install, has
     * nothing waiting and stays quiet.
     */
    protected function reportMissingKey(RanetraceBatchBuffer $buffer, ?string $specificType): int
    {
        $types = $specificType !== null ? [$specificType] : RanetraceBatchBuffer::TYPES;
        $waiting = [];

        foreach ($types as $type) {
            $count = $buffer->count($type);

            if ($count > 0) {
                $waiting[] = "{$type} ({$count})";
            }
        }

        if ($waiting === []) {
            $this->info('No batches to send.');

            return self::SUCCESS;
        }

        $this->error('RANETRACE_KEY is not set, so nothing is sent. Waiting in the buffer: '.implode(', ', $waiting).'.');

        return self::FAILURE;
    }
}
