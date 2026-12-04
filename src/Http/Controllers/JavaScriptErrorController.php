<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Ranetrace\Laravel\Jobs\HandleJavaScriptErrorJob;
use Ranetrace\Laravel\Ranetrace;
use Ranetrace\Laravel\Support\Core;
use Ranetrace\Laravel\Support\CoreConfig;
use Ranetrace\Laravel\Support\InternalLogger;
use Ranetrace\Laravel\Utilities\RouteSecretResolver;
use Ranetrace\Php\JavaScript\ErrorItemBuilder;
use Ranetrace\Php\JavaScript\IgnoredErrors;
use Ranetrace\Php\JavaScript\SampleRate;
use Throwable;

/**
 * The endpoint the browser capture script posts to.
 *
 * The sixteen-key item, its id, its caps and its breadcrumb rules live in
 * `Ranetrace\Php\JavaScript\ErrorItemBuilder`, shared with
 * `ranetrace/ranetrace-php`. What stays here is the Laravel half: the config
 * gates, the validator, the ignore filter, and the four fields a browser must
 * never be trusted to state, which this application observes for itself.
 *
 * No draw against `javascript_errors.sample_rate` is made here. The browser
 * script draws before it sends a report, so what arrives is the share the
 * rate asked for already, and a second draw here would keep the square of the
 * rate. A rate of zero, as the core's `SampleRate` reads it, is the one value
 * honoured here too: it asks for no JavaScript errors at all, and the script
 * is not the only thing that posts here. A page from a cache carries the rate
 * it was rendered with, and a bot or the application's own code can post
 * straight to this route.
 */
class JavaScriptErrorController extends Controller
{
    /**
     * Whether this relay is mounted, and so whether the capture script may be
     * rendered at all: the capture rule every feature uses, so without an
     * ingest key there is no route and no script, as with the flag off.
     *
     * The service provider mounts the route on this answer and the
     * `error-tracker` view renders the script on it, and that script calls
     * `route()` for this endpoint. Both read this one method so the two
     * conditions cannot drift apart again: when the view gated on the feature
     * flag alone, turning the master switch off left the route unmounted while
     * the view still asked for it, and every page carrying the directive died
     * on a RouteNotFoundException.
     */
    public static function isMounted(): bool
    {
        return Ranetrace::isCaptureEnabled('javascript_errors');
    }

    public function store(Request $request): JsonResponse
    {
        // The JS error endpoint is part of the capture path and must never
        // throw uncaught into the host app, even if sanitization/dispatch
        // fails. (Failure-isolation Core Rule.)
        try {
            return $this->process($request);
        } catch (Throwable $e) {
            InternalLogger::error('Failed to process JavaScript error', [
                'exception' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to process error',
            ], 500);
        }
    }

    private function process(Request $request): JsonResponse
    {
        if (! config('ranetrace.enabled', true)) {
            return response()->json([
                'success' => false,
                'message' => 'Ranetrace is not enabled',
            ], 403);
        }

        if (! Ranetrace::isCaptureEnabled('javascript_errors')) {
            return response()->json([
                'success' => false,
                'message' => 'JavaScript error tracking is not enabled',
            ], 403);
        }

        // Apply Referer fallback BEFORE validation so the validator is the
        // single source of truth that `url` is present.
        if (blank($request->input('url'))) {
            $request->merge(['url' => $request->header('Referer')]);
        }

        $validator = Validator::make($request->all(), [
            'message' => 'required|string|max:2000',
            'stack' => 'nullable|string|max:10000',
            'type' => 'nullable|string|max:100',
            'filename' => 'nullable|string|max:500',
            'line' => 'nullable|integer',
            'column' => 'nullable|integer',
            'url' => 'required|string|max:2000',
            'timestamp' => 'nullable|string|max:64',
            'breadcrumbs' => 'nullable|array',
            'breadcrumbs.*.timestamp' => 'required|string|max:64',
            'breadcrumbs.*.category' => 'required|string|max:100',
            'breadcrumbs.*.message' => 'required|string|max:500',
            'breadcrumbs.*.data' => 'nullable|array',
            'context' => 'nullable|array',
            'browser_info' => 'nullable|array',
            'browser_info.screen_width' => 'nullable|numeric',
            'browser_info.screen_height' => 'nullable|numeric',
            'browser_info.viewport_width' => 'nullable|numeric',
            'browser_info.viewport_height' => 'nullable|numeric',
            'browser_info.device_memory' => 'nullable|numeric',
            'browser_info.hardware_concurrency' => 'nullable|numeric',
            'browser_info.connection_type' => 'nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $errorMessage = (string) $request->input('message');
        $ignoredErrors = IgnoredErrors::patterns(config('ranetrace.javascript_errors.ignored_errors'));

        if (array_any($ignoredErrors, static fn (string $pattern): bool => mb_stripos($errorMessage, $pattern, encoding: 'UTF-8') !== false)) {
            return response()->json([
                'success' => true,
                'message' => 'Error ignored based on pattern',
            ], 200);
        }

        if (SampleRate::isOff(config('ranetrace.javascript_errors.sample_rate'))) {
            return response()->json([
                'success' => true,
                'message' => 'Error sampled out',
            ], 200);
        }

        $errorData = (new ErrorItemBuilder(CoreConfig::make(), Core::scrubber()))->build(
            payload: $request->all(),
            userAgent: $request->userAgent(),
            userId: CoreConfig::authenticatedUserId(),
            // Hashed (not raw) so a leaked payload can't be used to hijack the
            // session, while still grouping errors within the same session.
            sessionId: Core::fingerprints()->hash(session()->getId()),
            // The reported URL is the page the error happened on, NOT this POST
            // endpoint, so the current route says nothing about it. Neither do
            // the breadcrumb URLs, which were recorded across a whole browsing
            // session: every one of them gets its own route lookup.
            sensitivePathValues: RouteSecretResolver::resolver(),
            // Carbon rather than the builder's own clock, so a host (or a test)
            // that freezes time sees the frozen value.
            timestampFallback: now()->format('c'),
        );

        if (config('ranetrace.javascript_errors.queue', true)) {
            HandleJavaScriptErrorJob::dispatch($errorData);
        } else {
            HandleJavaScriptErrorJob::dispatchSync($errorData);
        }

        return response()->json([
            'success' => true,
            'message' => 'Error received',
        ], 200);
    }
}
