<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Logging;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;
use Ranetrace\Laravel\Jobs\HandleLogJob;
use Ranetrace\Laravel\Ranetrace;
use Ranetrace\Laravel\Services\CaptureDispatcher;
use Ranetrace\Laravel\Support\Core;
use Ranetrace\Laravel\Support\CoreConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Support\SwitchConfig;
use Ranetrace\Laravel\Utilities\RouteSecretResolver;
use Ranetrace\Php\Logging\LogItemBuilder;
use Throwable;

/**
 * Captures Monolog records into the Ranetrace `logs` buffer.
 *
 * The six-key item, its per-field caps and the `_truncated` marker wording live
 * in `Ranetrace\Php\Logging\LogItemBuilder`, shared with
 * `ranetrace/ranetrace-php`. What stays here is the Laravel half: the config
 * gates, the excluded-channel check, and dispatching the capture job.
 */
class RanetraceLogHandler extends AbstractProcessingHandler
{
    /**
     * Not while logging is off or nothing can be sent, so a log stack that
     * lists this channel does no work for it there. Asked on every record,
     * because `config()` can change at runtime.
     */
    public function isHandling(LogRecord $record): bool
    {
        return parent::isHandling($record) && Ranetrace::isCaptureEnabled('logging');
    }

    /**
     * Capture the record without formatting it. The parent formats every
     * record before `write()`, which runs the host's own `jsonSerialize()` and
     * `__toString()` methods for a result nothing here reads.
     *
     * The entire capture is wrapped in try/catch: this handler sits in the host
     * application's `Log::error(...)` path, so it MUST never throw back into
     * the caller's business code. (Failure-isolation Core Rule.)
     */
    public function handle(LogRecord $record): bool
    {
        if (! $this->isHandling($record)) {
            return false;
        }

        try {
            $this->write($this->processRecord($record));
        } catch (Throwable $e) {
            // Fail silently: the handler must never propagate exceptions into
            // the host's logging call site. Diagnose via the internal channel.
            InternalLogger::warning('Failed to capture log to Ranetrace', [
                'exception' => $e->getMessage(),
            ]);
        }

        return ! $this->getBubble();
    }

    /**
     * Dispatch the capture job for the record. May throw: handle() catches.
     */
    protected function write(LogRecord $record): void
    {
        // Skip if the channel should be excluded
        $excludedChannels = config('ranetrace.logging.excluded_channels', []);
        if (in_array($record->channel, $excludedChannels, true)) {
            return;
        }

        // What ends one of the package's own jobs is logged by the host's
        // exception handler, and what happens in one by the host's listeners.
        // Captured, either would queue the next job.
        $exception = $record->context['exception'] ?? null;
        if (Ranetrace::isOwnJobRunning() || ($exception instanceof Throwable && Ranetrace::isOwnJobFailure($exception))) {
            return;
        }

        $logData = (new LogItemBuilder(CoreConfig::make(), Core::scrubber()))->build(
            $record->level->name,
            $record->message,
            $record->context,
            $record->channel,
            $record->datetime->format('c'), // ISO 8601
            $record->extra,
            // A log record's context is free-form and routinely carries a
            // URL from some request other than the one being handled, so
            // each is matched against the route table on its own.
            RouteSecretResolver::resolver(),
        );

        app(CaptureDispatcher::class)->dispatch(new HandleLogJob($logData), SwitchConfig::isOn('ranetrace.logging.queue'));
    }
}
