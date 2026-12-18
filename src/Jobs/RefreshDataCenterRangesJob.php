<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Services\RanetraceApiClient;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Php\Http\ResponsePolicy;
use Throwable;

/**
 * Downloads the data center range list the page-visit filter reads, once a
 * day, from `ranetrace:work`.
 *
 * The request only reads: no answer sets or lifts a pause, since a pause is
 * about sending captured data and this sends none. Whatever goes wrong, the
 * list in place stays, and the next attempt comes an hour later instead of a
 * day, so a list that is missing or stale is not kept for long, while an API
 * that has no such endpoint yet (404) is asked once an hour rather than every
 * minute.
 */
class RefreshDataCenterRangesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Held by `ranetrace:work` after it dispatches a refresh, so the list is
     * asked for once per claim however many runs there are.
     */
    public const string DISPATCH_CLAIM_KEY = 'ranetrace:data_center_ranges:dispatched';

    public const int DISPATCH_CLAIM_SECONDS = 24 * 60 * 60;

    /**
     * What is left of the claim after a refresh that did not succeed.
     */
    public const int RETRY_CLAIM_SECONDS = 60 * 60;

    public int $tries = 1;

    /**
     * Lands where the batch job lands, like the heartbeat, so it runs on a
     * worker the application already has.
     */
    public function __construct()
    {
        $batchJob = BatchConfig::jobAsDispatched('ranetrace.batch');

        $this->onConnection(BatchConfig::jobConnectionName($batchJob));
        $this->onQueue(BatchConfig::jobQueueName($batchJob));
    }

    /**
     * Leave an hour of the dispatch claim, so the next attempt is an hour
     * away instead of a day.
     */
    public static function retrySooner(): void
    {
        try {
            BatchConfig::cacheStore()->put(self::DISPATCH_CLAIM_KEY, now()->getTimestamp(), self::RETRY_CLAIM_SECONDS);
        } catch (Throwable $e) {
            InternalLogger::warning('The data center range refresh claim could not be shortened', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * Never throws: an exception that escapes a queued job lands in the host
     * application's exception handler and its failed_jobs table, for a list
     * that the next attempt can fetch.
     */
    public function handle(RanetraceApiClient $client): void
    {
        try {
            if (! $this->refresh($client)) {
                self::retrySooner();
            }
        } catch (Throwable $e) {
            InternalLogger::error('Data center range refresh failed', ['exception' => $e->getMessage()]);

            self::retrySooner();
        }
    }

    /**
     * Reached only when the queue worker ends the job outside handle(), such
     * as a timeout.
     */
    public function failed(Throwable $exception): void
    {
        InternalLogger::warning('Data center range refresh job failed', ['exception' => $exception->getMessage()]);

        self::retrySooner();
    }

    /**
     * Whether the list is now current. Every way it is not has been logged
     * when this returns false.
     */
    private function refresh(RanetraceApiClient $client): bool
    {
        $result = $client->fetchDataCenterRanges(DataCenterRanges::downloadedVersion());
        $status = $result['status'];

        if ($status === 200 && $result['success']) {
            // store() logs why it refused a list.
            if (! DataCenterRanges::store($result['data'])) {
                return false;
            }

            InternalLogger::debug('Data center range list stored', ['version' => DataCenterRanges::downloadedVersion()]);

            return true;
        }

        if ($status === 304) {
            if (! DataCenterRanges::renew()) {
                InternalLogger::warning('The API said the data center range list is current, but there is no downloaded list to keep');

                return false;
            }

            InternalLogger::debug('Data center range list is current');

            return true;
        }

        InternalLogger::warning('Data center range list was not refreshed', [
            'status' => $status,
            'message' => $result['error'] ?? ResponsePolicy::errorMessage($result['data'], 'No message'),
        ]);

        return false;
    }
}
