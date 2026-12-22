<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Logging;

/**
 * The settings of the package's log channels that Laravel cannot build a
 * channel from when an environment variable is left blank. It writes to its
 * emergency log instead then, so a blank value means the default here. A level
 * name that does not exist is passed on as it is.
 */
final class LoggingConfig
{
    public static function internalLevel(): mixed
    {
        return self::filledOr(config('ranetrace.internal_logging.level'), 'debug');
    }

    /**
     * How many daily files of the internal log are kept. Zero keeps them all.
     */
    public static function internalDays(): int
    {
        $configured = config('ranetrace.internal_logging.days');

        return is_numeric($configured) ? (int) $configured : 14;
    }

    private static function filledOr(mixed $configured, string $default): mixed
    {
        return filled($configured) ? $configured : $default;
    }
}
