<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Logging;

use Monolog\Level;
use Ranetrace\Laravel\Ranetrace;
use Ranetrace\Laravel\Support\HourlyWarning;

/**
 * The settings of the package's log channels that Laravel cannot build a
 * channel from when an environment variable is blank or holds a word that is
 * not a level. It writes to its emergency log instead then, and nothing reaches
 * the channel, so such a value means the default here.
 */
final class LoggingConfig
{
    private const string DEFAULT_LEVEL = 'notice';

    private const string DEFAULT_INTERNAL_LEVEL = 'debug';

    /**
     * The minimum level of the `ranetrace` channel. A channel the host defined
     * passes its own level, which wins unless it is blank.
     */
    public static function level(mixed $channelLevel = null): string
    {
        $configured = filled($channelLevel) ? $channelLevel : config('ranetrace.logging.level');

        return self::levelName($configured) ?? self::DEFAULT_LEVEL;
    }

    public static function internalLevel(): string
    {
        return self::levelName(config('ranetrace.internal_logging.level')) ?? self::DEFAULT_INTERNAL_LEVEL;
    }

    /**
     * How many daily files of the internal log are kept. Zero keeps them all.
     */
    public static function internalDays(): int
    {
        $configured = config('ranetrace.internal_logging.days');

        return is_numeric($configured) ? (int) $configured : 14;
    }

    /**
     * Say in the internal log which level setting holds a word that is not a
     * level. Called from `ranetrace:work` and not where a level is read: the
     * channels are configured while the application boots, before its cache may
     * be read, and the internal log is one of them.
     */
    public static function warnAboutUnknownLevels(): void
    {
        $settings = [
            'RANETRACE_INTERNAL_LOGGING_LEVEL' => [config('ranetrace.internal_logging.level'), self::DEFAULT_INTERNAL_LEVEL],
        ];

        if (Ranetrace::isCaptureEnabled('logging')) {
            $settings['RANETRACE_LOGGING_LEVEL'] = [config('ranetrace.logging.level'), self::DEFAULT_LEVEL];
            $settings['logging.channels.ranetrace.level'] = [config('logging.channels.ranetrace.level'), self::DEFAULT_LEVEL];
        }

        foreach ($settings as $setting => [$configured, $default]) {
            if (blank($configured) || self::levelName($configured) !== null) {
                continue;
            }

            $word = is_scalar($configured) ? var_export($configured, true) : get_debug_type($configured);

            HourlyWarning::write(
                "ranetrace:log_level:{$setting}:unknown_warned",
                "{$setting} is {$word}, which is not a log level, so '{$default}' is used",
            );
        }
    }

    /**
     * The level as Laravel spells it, from a name in any case or from one of
     * Monolog's own levels or numbers. Null when there is no such level.
     */
    private static function levelName(mixed $configured): ?string
    {
        if ($configured instanceof Level) {
            return $configured->toPsrLogLevel();
        }

        if (is_numeric($configured)) {
            return Level::tryFrom((int) $configured)?->toPsrLogLevel();
        }

        $name = is_string($configured) ? mb_strtolower($configured, 'UTF-8') : null;

        foreach (Level::cases() as $level) {
            if ($level->toPsrLogLevel() === $name) {
                return $name;
            }
        }

        return null;
    }
}
