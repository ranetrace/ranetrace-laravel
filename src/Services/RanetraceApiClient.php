<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Support\CoreConfig;
use Ranetrace\Laravel\Support\Endpoints;
use Ranetrace\Laravel\Support\KeyAnswer;
use Ranetrace\Php\Http\Endpoint;
use Ranetrace\Php\Http\EndpointTable;
use Ranetrace\Php\Http\Heartbeat;
use Throwable;

/**
 * Every send answers in one shape. A request that got no answer, or was never
 * sent, has `status` 0 and an `error` that says why; otherwise `error` is set
 * only for a 2xx whose body is not JSON.
 *
 * @phpstan-type ApiResult array{
 *     status: int,
 *     success: bool,
 *     data: array<string, mixed>,
 *     headers: array{retry-after?: string},
 *     error?: string,
 * }
 */
class RanetraceApiClient
{
    /**
     * Connection-phase timeout (seconds) for batch sends: fail fast on a dead
     * or unreachable host rather than tying up the worker for the full timeout.
     */
    protected const int CONNECT_TIMEOUT = 5;

    /**
     * Seconds a batch send may take in all when the feature's `timeout` does
     * not say.
     */
    protected const int DEFAULT_TIMEOUT = 10;

    /**
     * Seconds the key check may take in all: someone is waiting for the
     * status command, which has more to print than this one answer.
     */
    protected const int KEY_CHECK_TIMEOUT = 5;

    /**
     * The header every answer of the API carries, a refusal included. An
     * answer without it came from something in between, such as a proxy or a
     * login page, and says nothing about the key.
     */
    protected const string API_VERSION_HEADER = 'Ranetrace-API-Version';

    /**
     * The API base, as the shared core's `Config::baseUrl()` resolves it, so
     * both SDKs address the same host.
     */
    protected string $apiUrl;

    /**
     * The key sent as the Bearer token. A configured key arrives trimmed from
     * `CoreConfig::ingestKey()`; a key passed in is trimmed here the same way,
     * since a real key with surrounding whitespace is refused with a 401,
     * which pauses every feature.
     */
    protected string $apiKey;

    public function __construct(?string $apiKey = null)
    {
        $config = CoreConfig::make();

        $this->apiKey = mb_trim($apiKey ?? $config->key(), encoding: 'UTF-8');

        $this->apiUrl = $config->baseUrl();
    }

    /**
     * Whether there is a key to send, judged on the trimmed key this client
     * would put in the Bearer header.
     */
    public function hasKey(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * The API base this client sends to, without a trailing slash.
     */
    public function baseUrl(): string
    {
        return $this->apiUrl;
    }

    /**
     * Send one batch of captured items of the given type.
     *
     * The path, the wrapper key, the User-Agent feature and the timeout config
     * key all come from the shared endpoint table, so this SDK cannot address an
     * endpoint differently from `ranetrace/ranetrace-php`.
     *
     * @param  array<int, array>  $items
     * @return ApiResult
     *
     * @throws InvalidArgumentException When no endpoint is registered for the type.
     */
    public function sendBatchOfType(string $type, array $items): array
    {
        return $this->sendBatch(Endpoints::table()->get($type), $items);
    }

    /**
     * Send a batch of errors to Ranetrace.
     *
     * @param  array<int, array>  $errors
     * @return ApiResult
     */
    public function sendErrorBatch(array $errors): array
    {
        return $this->sendBatchOfType('errors', $errors);
    }

    /**
     * Send a batch of JavaScript errors to Ranetrace.
     *
     * @param  array<int, array>  $errors
     * @return ApiResult
     */
    public function sendJavaScriptErrorBatch(array $errors): array
    {
        return $this->sendBatchOfType('javascript_errors', $errors);
    }

    /**
     * Send a batch of events to Ranetrace.
     *
     * @param  array<int, array>  $events
     * @return ApiResult
     */
    public function sendEventBatch(array $events): array
    {
        return $this->sendBatchOfType('events', $events);
    }

    /**
     * Send a batch of logs to Ranetrace.
     *
     * @param  array<int, array>  $logs
     * @return ApiResult
     */
    public function sendLogBatch(array $logs): array
    {
        return $this->sendBatchOfType('logs', $logs);
    }

    /**
     * Send a batch of page visits to Ranetrace.
     *
     * @param  array<int, array>  $visits
     * @return ApiResult
     */
    public function sendPageVisitBatch(array $visits): array
    {
        return $this->sendBatchOfType('page_visits', $visits);
    }

    /**
     * Tell the API this application's worker ran. The answer comes back in the
     * same shape as a batch's, and the caller decides what it means.
     *
     * @return ApiResult
     */
    public function sendHeartbeat(Heartbeat $heartbeat): array
    {
        if (! $this->hasKey()) {
            return $this->formatErrorResponse('API key not configured');
        }

        return $this->post(Heartbeat::PATH, $heartbeat->userAgent(), Heartbeat::TIMEOUT_SECONDS, $heartbeat->body());
    }

    /**
     * Download the data center range list for the page-visit filter. With the
     * version of the list already held, the API answers 304 and no body while
     * that list is still current.
     *
     * @return ApiResult
     */
    public function fetchDataCenterRanges(?string $currentVersion): array
    {
        if (! $this->hasKey()) {
            return $this->formatErrorResponse('API key not configured');
        }

        return $this->request(
            'GET',
            DataCenterRanges::PATH,
            EndpointTable::userAgent(Endpoints::SDK, DataCenterRanges::USER_AGENT_FEATURE),
            DataCenterRanges::TIMEOUT_SECONDS,
            $currentVersion === null ? [] : ['If-None-Match' => '"'.$currentVersion.'"'],
        );
    }

    /**
     * Ask the API whether it takes the ingest key, without storing anything
     * there. It is the data center list's endpoint asked with HEAD: the list
     * needs a key, asks nothing else of it, changes nothing and leaves its
     * body out of the answer.
     *
     * `status` is 0 when no answer came, and `cause` then says why.
     *
     * @return array{answer: KeyAnswer, status: int, cause: ?string, retry_after: ?int}
     */
    public function checkKey(): array
    {
        if (! $this->hasKey()) {
            return ['answer' => KeyAnswer::Missing, 'status' => 0, 'cause' => null, 'retry_after' => null];
        }

        try {
            $response = $this->send('HEAD', DataCenterRanges::PATH, EndpointTable::userAgent(Endpoints::SDK, 'KeyCheck'), self::KEY_CHECK_TIMEOUT);
        } catch (Throwable $e) {
            // Guzzle quotes a header value it refuses to send, key included.
            $cause = str_replace($this->apiKey, '[key]', $this->unreachableCause($e->getMessage()));

            return ['answer' => KeyAnswer::Unreachable, 'status' => 0, 'cause' => mb_scrub($cause, 'UTF-8'), 'retry_after' => null];
        }

        $isFromApi = $response->hasHeader(self::API_VERSION_HEADER);
        $retryAfter = $response->header('Retry-After');

        return [
            'answer' => match (true) {
                $response->status() === 429 => KeyAnswer::Throttled,
                $isFromApi && $response->status() === 401 => KeyAnswer::Refused,
                $isFromApi && $response->successful() => KeyAnswer::Accepted,
                default => KeyAnswer::Unexpected,
            },
            'status' => $response->status(),
            'cause' => null,
            'retry_after' => ctype_digit($retryAfter) ? (int) $retryAfter : null,
        ];
    }

    /**
     * Send one batch to a feature store endpoint. Shared by all five feature
     * batch methods, which differ only in the endpoint they name.
     *
     * @param  array<int, array>  $items
     * @return ApiResult
     */
    protected function sendBatch(Endpoint $endpoint, array $items): array
    {
        if (! $this->hasKey()) {
            return $this->formatErrorResponse('API key not configured');
        }

        if (empty($items)) {
            return $this->formatErrorResponse('Empty batch provided');
        }

        return $this->post(
            $endpoint->path,
            $endpoint->userAgent(Endpoints::SDK),
            $this->timeout($endpoint),
            [$endpoint->wrapper => $items],
        );
    }

    /**
     * Seconds a batch may take. A value that is not a number above zero means
     * the default: cast to an int it would be 0, which Guzzle reads as no
     * timeout at all. This must stay in step with `ranetrace/ranetrace-php`'s
     * `Worker::timeout()`.
     */
    protected function timeout(Endpoint $endpoint): int
    {
        $configured = config(Endpoints::timeoutKey($endpoint));

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : self::DEFAULT_TIMEOUT;
    }

    /**
     * Format an API response into the package's standard result shape.
     *
     * The body of a failed response is passed on under `data` as the API sent
     * it, `{success: false, error: {message}}`, and its message is read where
     * it is needed, by the shared core's `ResponsePolicy::errorMessage()`.
     * The result's own `error` key is this client's word for a request that
     * got no usable answer, and is never set from a body.
     *
     * @return ApiResult
     */
    protected function formatResponse($response): array
    {
        $data = $response->json();
        $isValidData = is_array($data);

        $result = [
            'status' => $response->status(),
            'success' => $response->successful() && $isValidData,
            'data' => $isValidData ? $data : [],
            'headers' => [
                'retry-after' => $response->header('Retry-After'),
            ],
        ];

        if (! $isValidData && $response->successful()) {
            $result['error'] = 'Invalid response format';
        }

        return $result;
    }

    /**
     * Format error response for network/exception errors.
     *
     * @return ApiResult
     */
    protected function formatErrorResponse(string $message): array
    {
        return [
            'status' => 0,
            'success' => false,
            'data' => [],
            'error' => $message,
            'headers' => [],
        ];
    }

    /**
     * POST one request with the five headers the contract names.
     *
     * @param  array<string, mixed>  $body
     * @return ApiResult
     */
    private function post(string $path, string $userAgent, int $timeout, array $body): array
    {
        return $this->request('POST', $path, $userAgent, $timeout, ['Content-Type' => 'application/json'], ['json' => $body]);
    }

    /**
     * Send one request and read its answer as an `ApiResult`. A request that
     * gets no answer comes back as status 0 rather than throwing.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $options  Guzzle's request options, such as the `json` body.
     * @return ApiResult
     */
    private function request(string $method, string $path, string $userAgent, int $timeout, array $headers = [], array $options = []): array
    {
        try {
            return $this->formatResponse($this->send($method, $path, $userAgent, $timeout, $headers, $options));
        } catch (Throwable $e) {
            return $this->formatErrorResponse($this->unreachableCause($e->getMessage()));
        }
    }

    /**
     * Send one request with the contract's headers apart from the content
     * type, plus `$headers`.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $options  Guzzle's request options, such as the `json` body.
     *
     * @throws Throwable When no answer came.
     */
    private function send(string $method, string $path, string $userAgent, int $timeout, array $headers = [], array $options = []): Response
    {
        return Http::withToken($this->apiKey)
            ->withHeaders([
                'User-Agent' => $userAgent,
                'Accept' => 'application/json',
                self::API_VERSION_HEADER => '1.0',
                ...$headers,
            ])
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout($timeout)
            ->send($method, $this->apiUrl.$path, $options);
    }

    /**
     * The cause alone from Guzzle's message for a request that got no answer,
     * without its `cURL error 7: ` prefix, its libcurl reference link and its
     * trailing ` for <url>`. The shared core reports the same failure with
     * curl's own message, so both SDKs print one line for one cause, and the
     * URL is already in the line the reader sees. A message without these
     * parts passes through as it is.
     */
    private function unreachableCause(string $message): string
    {
        return preg_replace([
            '/ for https?:\/\/\S+$/',
            '/ \(see https?:\/\/curl\.(?:haxx\.)?se\/libcurl\/c\/libcurl-errors\.html\)$/',
            '/^cURL error \d+: /',
        ], '', $message) ?? $message;
    }
}
