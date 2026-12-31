<?php

declare(strict_types=1);

namespace Ranetrace\Laravel;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Carbon;
use Ranetrace\Laravel\Events\EventTracker;
use Ranetrace\Laravel\Jobs\BaseRanetraceJob;
use Ranetrace\Laravel\Jobs\HandleErrorJob;
use Ranetrace\Laravel\Jobs\HandleEventJob;
use Ranetrace\Laravel\Services\CaptureDispatcher;
use Ranetrace\Laravel\Support\BladeFrameMapper;
use Ranetrace\Laravel\Support\Core;
use Ranetrace\Laravel\Support\CoreConfig;
use Ranetrace\Laravel\Support\CoreDiagnostics;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Support\SwitchConfig;
use Ranetrace\Laravel\Utilities\RouteSecretResolver;
use Ranetrace\Php\Config as CoreConfiguration;
use Ranetrace\Php\Errors\ErrorContext;
use Ranetrace\Php\Errors\PayloadBuilder;
use Ranetrace\Php\Events\EventItemBuilder;
use ReflectionClass;
use Throwable;

/**
 * The capture entry points: report a throwable, track an event.
 *
 * Neither payload is shaped here. Both wire shapes live in
 * `ranetrace/ranetrace-php` and are shared with that SDK, because the backend
 * holds every item to a fixed field set and two descriptions of the same
 * field set eventually disagree. What this class owns is everything only Laravel can
 * answer: the request, the authenticated user, console detection, and which
 * path segments the ROUTER says are secret-bearing.
 */
class Ranetrace
{
    /**
     * Determine whether capture is enabled for the given feature: the package
     * must be enabled, the feature itself enabled, and an API key configured
     * ({@see CoreConfig::ingestKey()} says what counts as one).
     *
     * Every capture entry point asks this one rule, so an item is never
     * buffered that could not be sent. A feature whose flag the host's config
     * leaves out falls back to its shipped default in `config/ranetrace.php`.
     */
    public static function isCaptureEnabled(string $feature): bool
    {
        return self::isSwitchedOn($feature) && CoreConfig::hasIngestKey();
    }

    /**
     * Whether the package and the feature are both switched on, whatever the
     * key: the half of {@see isCaptureEnabled()} a setting decides.
     *
     * @internal Shared with the test commands, so a test skips a feature for the reason capture would, and with the analytics mount and the beacon endpoint, which ask for no key.
     */
    public static function isSwitchedOn(string $feature): bool
    {
        return SwitchConfig::isOn('ranetrace.enabled')
            && SwitchConfig::isOn("ranetrace.{$feature}.enabled");
    }

    /**
     * Whether the exception ended one of the package's own queued jobs,
     * wherever it was thrown: a cache store or a queue that is down throws from
     * the framework's files. The capture jobs keep their failures to
     * themselves ({@see BaseRanetraceJob::handle()}), so this is for what gets
     * past that: a release that fails too, a batch job, and the worker's word
     * that a job was attempted too often, which has no frame of the job.
     *
     * A frame of a job is safe to judge by, where a frame of the package would
     * not be: the analytics middleware is in the trace of every exception of a
     * web request, while these jobs call nothing of the host's.
     *
     * @internal Shared with the log handler, because the worker's report also reaches the application's log.
     */
    public static function isOwnJobFailure(Throwable $exception): bool
    {
        if ($exception instanceof MaxAttemptsExceededException && self::isOwnQueueJob($exception->job)) {
            return true;
        }

        return array_any(
            $exception->getTrace(),
            fn (array $frame): bool => self::isOwnJobClass($frame['class'] ?? ''),
        );
    }

    /**
     * Whether one of the package's own queued jobs is running, or being failed
     * by the worker, at this moment. The application's code runs in there too,
     * in its listeners for a failed job, a query or a cache write. What such a
     * listener logs, reports or tracks is about this package's work, and its
     * capture would queue the next job for it to listen to.
     *
     * A job the worker gives up on before it starts has no frame of its own.
     * There the queue's job object is in the stack.
     *
     * @internal Shared with the log handler.
     */
    public static function isOwnJobRunning(): bool
    {
        return array_any(
            debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS),
            fn (array $frame): bool => self::isOwnJobClass($frame['class'] ?? '')
                || self::isOwnQueueJob($frame['object'] ?? null),
        );
    }

    public function report(Throwable $exception): void
    {
        if (! self::isCaptureEnabled('errors')) {
            return;
        }

        // Never capture an exception that Ranetrace itself threw. The host wires
        // report() into its exception handler, and Laravel's queue worker routes
        // EVERY job exception through that handler, so without this guard a
        // transport failure or internal bug in the package would be reported as
        // one of the customer's application errors and loop back into Ranetrace.
        if ($this->isInternalException($exception) || self::isOwnJobFailure($exception) || self::isOwnJobRunning()) {
            return;
        }

        // Ranetrace must never throw from its capture path. Losing a single
        // error event is acceptable, breaking the host application is not.
        try {
            $data = $this->buildErrorPayload($exception);

            app(CaptureDispatcher::class)->dispatch(new HandleErrorJob($data), SwitchConfig::isOn('ranetrace.errors.queue'));
        } catch (Throwable $e) {
            InternalLogger::error('Failed to capture exception', [
                'exception' => $e->getMessage(),
            ]);
        }
    }

    public function trackEvent(string $eventName, array $properties = [], int|string|null $userId = null): void
    {
        // Validation runs BEFORE the capture gate and OUTSIDE the try/catch: an
        // invalid event name is a developer mistake and should fail loudly
        // during development, which is exactly where capture is usually off (no
        // RANETRACE_KEY). Checked only past the gate, a bad name would first
        // throw in production. RanetraceEvents::custom() checks at the same point.
        EventTracker::ensureValidEventName($eventName);

        if (! self::isCaptureEnabled('events') || self::isOwnJobRunning()) {
            return;
        }

        // Everything past validation must never throw into the caller's
        // business logic: fail silently per the package's Core Rule.
        try {
            $eventData = $this->buildEventPayload($eventName, $properties, $userId);

            if ($eventData === null) {
                return;
            }

            app(CaptureDispatcher::class)->dispatch(new HandleEventJob($eventData), SwitchConfig::isOn('ranetrace.events.queue'));
        } catch (Throwable $e) {
            InternalLogger::error('Failed to track event', [
                'event_name' => $eventName,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Build the error payload sent to Ranetrace.
     *
     * Every cap, the header allowlist and the key order are the shared
     * builder's. This method's whole job is to say what Laravel observed: the
     * request, the console command line, the clock, and the route parameters
     * that hold a secret.
     *
     * @internal Shared with `ranetrace:test`, which sends the item {@see HandleErrorJob::bufferedItem()} makes of it straight to the API.
     *
     * @return array<string, mixed>
     */
    public function buildErrorPayload(Throwable $exception): array
    {
        return $this->payloadBuilder()->build(
            $exception,
            $this->errorContext(request(), app()->runningInConsole()),
        );
    }

    /**
     * Build the event payload sent to Ranetrace, without validating its name,
     * held to the events endpoint's limits. Null when the event cannot be
     * brought within them, which the internal log records.
     *
     * The limits run here, before the capture job is queued, so the queued
     * payload is already small and the job's per-item budget has nothing left
     * to do for an event.
     *
     * @internal Shared with `ranetrace:test`, which sends the item {@see HandleEventJob::bufferedItem()} makes of it straight to the API.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>|null
     */
    public function buildEventPayload(string $eventName, array $properties = [], int|string|null $userId = null): ?array
    {
        if (SwitchConfig::isOn('ranetrace.events.capture_user_id')) {
            $userId ??= CoreConfig::authenticatedUserId();
        }

        $user = $userId === null ? null : ['id' => $userId];

        [$url, $userAgentHash, $sessionIdHash, $sensitivePathValues] = $this->eventRequestContext(request(), app()->runningInConsole());

        return Core::eventLimits()->fit((new EventItemBuilder(Core::scrubber()))->build(
            $eventName,
            $properties,
            $user,
            Carbon::now()->toIso8601String(),
            $url,
            $userAgentHash,
            $sessionIdHash,
            $sensitivePathValues,
        ));
    }

    private static function isOwnJobClass(string $class): bool
    {
        return str_starts_with($class, __NAMESPACE__.'\\Jobs\\');
    }

    /**
     * Whether $job is the queue's job object of one of the package's own jobs.
     * One whose name cannot be read is not: a queue driver of the
     * application's own may take jobs whose body is no Laravel payload.
     */
    private static function isOwnQueueJob(mixed $job): bool
    {
        try {
            return $job instanceof Job && self::isOwnJobClass((string) $job->resolveName());
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * What the request lets Laravel say about an event: its URL, the user
     * agent hash, the session hash, and the resolver for the path secrets of
     * the URLs the event holds.
     *
     * A console process has none of them. Laravel hands it a request all the
     * same, with the user agent `Symfony` and the address `127.0.0.1`, and
     * hashing those would give every event of every command, scheduled task
     * and queued job one session, which the backend counts as one visitor.
     *
     * @return array{0: string|null, 1: string|null, 2: string|null, 3: (callable(string): (array<int, string>|null))|null}
     */
    private function eventRequestContext(Request $request, bool $isConsole): array
    {
        if ($isConsole) {
            return [null, null, null, null];
        }

        $fingerprints = Core::fingerprints();

        return [
            $request->fullUrl(),
            $fingerprints->generateUserAgentHash($request->userAgent()),
            $fingerprints->generateSessionIdHash(
                $request->ip(),
                $request->userAgent(),
                // Carbon rather than the generator's own clock, so a host
                // (or a test) that freezes time sees the frozen day.
                Carbon::now()->format('Y-m-d'),
            ),
            // The event's own URL is this request's, whose route the router
            // already bound; every OTHER url hiding in the properties
            // describes some other request and gets its own lookup.
            RouteSecretResolver::resolver(RouteSecretResolver::forRequest($request)),
        ];
    }

    /**
     * Whether the exception was thrown from inside this package or the shared
     * core, i.e. it is one of Ranetrace's own operational failures rather than
     * a host application error. The core's directory is asked of the core
     * itself, because where Composer puts it is the host's to decide.
     *
     * Detection is by throw-site file only (getFile()), deliberately NOT by
     * walking the stack trace: the analytics middleware sits in every web
     * request's call stack, so a trace-based check would misclassify ordinary
     * host exceptions as internal and silently stop capturing them.
     */
    private function isInternalException(Throwable $exception): bool
    {
        $coreDirectory = dirname((string) (new ReflectionClass(CoreConfiguration::class))->getFileName());

        return str_starts_with($exception->getFile(), __DIR__.DIRECTORY_SEPARATOR)
            || str_starts_with($exception->getFile(), $coreDirectory.DIRECTORY_SEPARATOR);
    }

    /**
     * The Blade mapper maps frames and each previous exception's throw site,
     * never the item's own `file` and `line`: those are part of the backend's
     * error group key, and mapping them would split every existing group of a
     * Blade error in two.
     */
    private function payloadBuilder(): PayloadBuilder
    {
        return new PayloadBuilder(
            CoreConfig::make(),
            Core::scrubber(),
            new CoreDiagnostics,
            [BladeFrameMapper::forApplication()],
        );
    }

    /**
     * What this request lets Laravel say about the error, before any shaping.
     */
    private function errorContext(Request $request, bool $isConsole): ErrorContext
    {
        return ErrorContext::provided(
            isConsole: $isConsole,
            headers: $isConsole ? null : $request->headers->all(),
            url: $isConsole ? null : $request->fullUrl(),
            method: $isConsole ? null : $request->method(),
            consoleCommand: $isConsole ? $this->consoleCommandLine() : null,
            consoleArguments: $isConsole ? $this->consoleArgv($request) : null,
            // Carbon rather than the builder's own clock, so a test (or a host)
            // that freezes time sees the frozen value in the payload.
            timestamp: Carbon::now()->toIso8601String(),
            sensitivePathValues: $isConsole ? null : RouteSecretResolver::forRequest($request),
            // The Referer describes a request that is NOT this one, so its route
            // has to be resolved separately, per URL.
            refererPathValues: RouteSecretResolver::forUrl(...),
        );
    }

    /**
     * The command line this process was started with, unscrubbed (the builder
     * redacts it). Null outside an Artisan invocation, where `$_SERVER['argv']`
     * belongs to whatever else launched the process.
     */
    private function consoleCommandLine(): ?string
    {
        return defined('ARTISAN_BINARY')
            ? implode(' ', $_SERVER['argv'] ?? [])
            : null;
    }

    /**
     * The same command line as an argv list, unbounded (the builder caps it).
     *
     * @return array<int, mixed>
     */
    private function consoleArgv(Request $request): array
    {
        $argv = $request->server('argv');

        return is_array($argv) ? $argv : [];
    }
}
