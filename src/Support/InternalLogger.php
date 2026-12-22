<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Centralized internal logging for Ranetrace package.
 *
 * Prevents infinite loops by using dedicated ranetrace_internal channel
 * with fallback to stderr if channel is unavailable.
 */
class InternalLogger
{
    /**
     * The most characters of one string the log gets. The message of a failed
     * query holds every value it was to write, which for a `database` cache
     * store is the whole buffer.
     */
    protected const int MAX_STRING_LENGTH = 1000;

    /**
     * Log an error message.
     *
     * @param  array<string, mixed>  $context
     */
    public static function error(string $message, array $context = []): void
    {
        self::log('error', $message, $context);
    }

    /**
     * Log a warning message.
     *
     * @param  array<string, mixed>  $context
     */
    public static function warning(string $message, array $context = []): void
    {
        self::log('warning', $message, $context);
    }

    /**
     * Log an info message.
     *
     * @param  array<string, mixed>  $context
     */
    public static function info(string $message, array $context = []): void
    {
        self::log('info', $message, $context);
    }

    /**
     * Log a notice message.
     *
     * @param  array<string, mixed>  $context
     */
    public static function notice(string $message, array $context = []): void
    {
        self::log('notice', $message, $context);
    }

    /**
     * Log a critical message.
     *
     * @param  array<string, mixed>  $context
     */
    public static function critical(string $message, array $context = []): void
    {
        self::log('critical', $message, $context);
    }

    /**
     * Log a debug message.
     *
     * @param  array<string, mixed>  $context
     */
    public static function debug(string $message, array $context = []): void
    {
        self::log('debug', $message, $context);
    }

    /**
     * The path the `ranetrace_internal` channel is configured with: the one
     * seam its readers follow the writer through. The service provider always
     * sets it, so the fallback only covers a host that has torn the channel
     * out of its config.
     */
    public static function channelPath(): string
    {
        $configured = config('logging.channels.ranetrace_internal.path');

        return is_string($configured) && $configured !== ''
            ? $configured
            : self::defaultChannelPath();
    }

    /**
     * The path the service provider configures the `ranetrace_internal`
     * channel with.
     */
    public static function defaultChannelPath(): string
    {
        return storage_path('logs/ranetrace-internal.log');
    }

    /**
     * Today's file of the channel, or `''` when internal logging is off and
     * nothing is written. The channel is the daily driver, which puts the date
     * before the extension of its path.
     */
    public static function todaysFile(): string
    {
        if (! SwitchConfig::isOn('ranetrace.internal_logging.enabled')) {
            return '';
        }

        $path = self::channelPath();
        $extension = pathinfo($path, PATHINFO_EXTENSION);

        // date() rather than Carbon: the daily driver names its file by the
        // real clock, so a frozen Carbon clock must not move the name.
        return dirname($path).'/'.pathinfo($path, PATHINFO_FILENAME).'-'.date('Y-m-d').($extension === '' ? '' : ".{$extension}");
    }

    /**
     * Internal logging implementation with fallback.
     *
     * @param  array<string, mixed>  $context
     */
    protected static function log(string $level, string $message, array $context = []): void
    {
        // Check if internal logging is disabled
        if (! SwitchConfig::isOn('ranetrace.internal_logging.enabled')) {
            return;
        }

        $context = self::limitStrings($context);

        try {
            // Try logging to ranetrace_internal channel
            Log::channel('ranetrace_internal')->$level($message, $context);
        } catch (Throwable $e) {
            // Fallback to stderr if channel fails
            self::logToStderr($level, $message, $context, $e);
        }
    }

    /**
     * Fallback logging to stderr when channel is unavailable.
     *
     * @param  array<string, mixed>  $context
     */
    protected static function logToStderr(string $level, string $message, array $context, Throwable $channelError): void
    {
        // Check if stderr fallback is enabled
        if (! SwitchConfig::isOn('ranetrace.internal_logging.stderr_fallback')) {
            return;
        }

        try {
            // Partial output, so one value JSON cannot encode (INF, an invalid
            // byte) costs that value rather than the whole context.
            $formattedContext = empty($context) ? '' : ' | Context: '.json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR);
            $channelErrorMsg = ' | Channel Error: '.self::limitStrings($channelError->getMessage());

            error_log(sprintf(
                '[Ranetrace Internal %s] %s%s%s',
                mb_strtoupper($level, encoding: 'UTF-8'),
                $message,
                $formattedContext,
                $channelErrorMsg
            ));
        } catch (Throwable) {
            // Absolute silence as last resort
            // If we can't even write to stderr, there's nothing more we can do
        }
    }

    /**
     * The value with every string in it cut to MAX_STRING_LENGTH, at any
     * depth.
     */
    protected static function limitStrings(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => Str::limit($value, self::MAX_STRING_LENGTH),
            is_array($value) => array_map(self::limitStrings(...), $value),
            default => $value,
        };
    }
}
