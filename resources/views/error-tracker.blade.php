{{--
    One directive, two scripts, each behind its own flag:

    - the JavaScript error capture script below, gated on the same answer the
      service provider mounts its relay route on (the master switch,
      `javascript_errors.enabled` and an ingest key), and on the route being
      registered, which a route cache older than those settings can leave out:
      the script calls `route()` for that relay, and that would throw on every
      page;
    - the analytics human-verification beacon, gated on
      `website_analytics.beacon.enabled`, on this view having been handed a
      token and on its own route being registered, in
      `analytics-beacon.blade.php`.

    The beacon rides this directive instead of getting one of its own so that
    installing it stays a single line in a layout: a layout that already carries
    the directive needs nothing but the env var.

    The browser capture script is NOT in this file. It lives once, in
    `ranetrace/ranetrace-php`, and both SDKs render it from there: each SDK's
    relay validates exactly what the script sends, so with a second copy a fix
    applied to one would silently strand the other.

    That package ships the script as a pair: `resources/js/error-tracker.js` is
    the readable source and the file to change, `resources/js/error-tracker.min.js`
    is the generated twin that `CaptureScript` actually inlines here. So what a
    browser receives below is minified, with every local name renamed and every
    comment gone: a test of this package may not look for the script by one of
    those names.

    What stays here is what only Laravel can supply: the route the relay is
    mounted on, the values out of `config/ranetrace.php`, the CSRF token the
    `web` middleware group will check, and the Vite CSP nonce. The nonce is
    resolved once, here, and handed to both scripts.
--}}
@php($ranetraceNonce = \Illuminate\Support\Facades\Vite::cspNonce())
@if(\Ranetrace\Laravel\Http\Controllers\JavaScriptErrorController::isMounted() && \Ranetrace\Laravel\Support\ScriptRoute::isRegistered('ranetrace.javascript-errors.store'))
<script @if($ranetraceNonce) nonce="{{ $ranetraceNonce }}" @endif>
{!! \Ranetrace\Php\JavaScript\CaptureScript::withConfig([
    'endpoint' => route('ranetrace.javascript-errors.store'),
    // The conditional above this script is the enabled gate; the script re-reads
    // the flag because the framework-agnostic host has no such wrapper.
    'enabled' => true,
    // These three are handed over as configured: `CaptureScript` reads each
    // through the same core reader the relay uses, so the script and the route
    // apply one rate, one breadcrumb count and one ignore list.
    'sampleRate' => config('ranetrace.javascript_errors.sample_rate'),
    'maxBreadcrumbs' => config('ranetrace.javascript_errors.max_breadcrumbs'),
    'ignoredErrors' => config('ranetrace.javascript_errors.ignored_errors'),
    // Cast here, not read strictly: `env()` leaves `'1'` a string.
    'captureConsoleErrors' => (bool) config('ranetrace.javascript_errors.capture_console_errors'),
    // This relay sits behind the `web` group's CSRF middleware, so the script is
    // given a token and sends `X-CSRF-TOKEN`. A host that configures no token
    // (the framework-agnostic SDK, whose relay checks Origin/Referer instead)
    // gets a script that never sends the header.
    'csrfToken' => csrf_token(),
]) !!}
</script>
@endif
@include('ranetrace::analytics-beacon', ['ranetraceNonce' => $ranetraceNonce])
