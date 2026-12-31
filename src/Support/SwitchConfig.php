<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * The settings that switch something on or off, read in one place. PHP takes
 * every word for true, and `env()` turns only the words true and false into a
 * boolean, so a switch that is read as it stands is on for the word `off`.
 *
 * `true`, `false`, `1` and `0` are read as what they say, in any case and as a
 * boolean, an integer or a string. Blank is off, and so is every other word,
 * `on` and `yes` included: a value nobody can be sure of never switches
 * capture on.
 */
final class SwitchConfig
{
    /**
     * Each switch of `config/ranetrace.php`, with the environment variable it
     * is read from and what it is when the host's config leaves it out.
     *
     * @var array<string, array{variable: string, default: bool}>
     */
    public const array SWITCHES = [
        'ranetrace.enabled' => ['variable' => 'RANETRACE_ENABLED', 'default' => true],
        'ranetrace.errors.enabled' => ['variable' => 'RANETRACE_ERRORS_ENABLED', 'default' => true],
        'ranetrace.errors.queue' => ['variable' => 'RANETRACE_ERRORS_QUEUE', 'default' => true],
        'ranetrace.errors.capture_user_email' => ['variable' => 'RANETRACE_ERRORS_CAPTURE_USER_EMAIL', 'default' => false],
        'ranetrace.errors.capture_source' => ['variable' => 'RANETRACE_ERRORS_CAPTURE_SOURCE', 'default' => true],
        'ranetrace.events.enabled' => ['variable' => 'RANETRACE_EVENTS_ENABLED', 'default' => true],
        'ranetrace.events.capture_user_id' => ['variable' => 'RANETRACE_EVENTS_CAPTURE_USER_ID', 'default' => true],
        'ranetrace.events.queue' => ['variable' => 'RANETRACE_EVENTS_QUEUE', 'default' => true],
        'ranetrace.logging.enabled' => ['variable' => 'RANETRACE_LOGGING_ENABLED', 'default' => false],
        'ranetrace.logging.queue' => ['variable' => 'RANETRACE_LOGGING_QUEUE', 'default' => true],
        'ranetrace.website_analytics.enabled' => ['variable' => 'RANETRACE_WEBSITE_ANALYTICS_ENABLED', 'default' => false],
        'ranetrace.website_analytics.queue' => ['variable' => 'RANETRACE_WEBSITE_ANALYTICS_QUEUE', 'default' => true],
        'ranetrace.website_analytics.bot_detection.require_client_hints' => ['variable' => 'RANETRACE_WEBSITE_ANALYTICS_REQUIRE_CLIENT_HINTS', 'default' => true],
        'ranetrace.website_analytics.bot_detection.exclude_data_center_ips' => ['variable' => 'RANETRACE_WEBSITE_ANALYTICS_EXCLUDE_DATA_CENTER_IPS', 'default' => true],
        'ranetrace.website_analytics.beacon.enabled' => ['variable' => 'RANETRACE_WEBSITE_ANALYTICS_BEACON_ENABLED', 'default' => false],
        'ranetrace.website_analytics.country.enabled' => ['variable' => 'RANETRACE_WEBSITE_ANALYTICS_COUNTRY_ENABLED', 'default' => true],
        'ranetrace.website_analytics.debug.preserve_user_agent' => ['variable' => 'RANETRACE_WEBSITE_ANALYTICS_DEBUG_PRESERVE_UA', 'default' => false],
        'ranetrace.javascript_errors.enabled' => ['variable' => 'RANETRACE_JAVASCRIPT_ERRORS_ENABLED', 'default' => false],
        'ranetrace.javascript_errors.queue' => ['variable' => 'RANETRACE_JAVASCRIPT_ERRORS_QUEUE', 'default' => true],
        'ranetrace.javascript_errors.capture_console_errors' => ['variable' => 'RANETRACE_JAVASCRIPT_ERRORS_CAPTURE_CONSOLE_ERRORS', 'default' => false],
        'ranetrace.internal_logging.enabled' => ['variable' => 'RANETRACE_INTERNAL_LOGGING_ENABLED', 'default' => true],
        'ranetrace.internal_logging.stderr_fallback' => ['variable' => 'RANETRACE_INTERNAL_STDERR_FALLBACK', 'default' => true],
        'ranetrace.dashboard.enabled' => ['variable' => 'RANETRACE_DASHBOARD_ENABLED', 'default' => true],
    ];

    /**
     * Whether a switch is on, by its config key. A key that is not in the list
     * is off when the config leaves it out.
     */
    public static function isOn(string $key): bool
    {
        return self::read(config($key, self::SWITCHES[$key]['default'] ?? false)) ?? false;
    }

    /**
     * The `ranetrace` config block with each switch in it as the boolean it is
     * read as. A switch the block leaves out stays out.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function normalize(array $values): array
    {
        foreach (array_keys(self::SWITCHES) as $key) {
            $path = Str::after($key, 'ranetrace.');

            if (Arr::has($values, $path)) {
                Arr::set($values, $path, self::read(Arr::get($values, $path)) ?? false);
            }
        }

        return $values;
    }

    /**
     * A sentence for each switch that is off because it holds another word
     * than true or false, keyed by its config key.
     *
     * @return array<string, string>
     */
    public static function warnings(): array
    {
        $warnings = [];

        foreach (self::SWITCHES as $key => ['variable' => $variable, 'default' => $default]) {
            $configured = config($key, $default);

            if (self::read($configured) !== null) {
                continue;
            }

            // Scrubbed because the status prints this as JSON, which takes no
            // invalid UTF-8.
            $word = is_scalar($configured)
                ? mb_scrub(var_export($configured, true), 'UTF-8')
                : get_debug_type($configured);

            $warnings[$key] = "{$variable} is {$word}, which is not true or false, so it counts as false";
        }

        return $warnings;
    }

    /**
     * Why a switch that is off is off, as a command says it.
     */
    public static function whyOff(string $key): string
    {
        return self::warnings()[$key] ?? self::SWITCHES[$key]['variable'].' is false';
    }

    /**
     * Write the sentence of each such switch to the internal log. Called from
     * `ranetrace:work` and not where a switch is read: that can be while the
     * application boots, before its cache may be read, and the internal log
     * reads a switch itself.
     */
    public static function writeWarnings(): void
    {
        foreach (self::warnings() as $key => $warning) {
            HourlyWarning::write("ranetrace:switch:{$key}:unknown_warned", $warning);
        }
    }

    /**
     * What a configured value says, or null when it is neither blank nor one of
     * the accepted words.
     */
    private static function read(mixed $configured): ?bool
    {
        if (is_bool($configured)) {
            return $configured;
        }

        if (blank($configured)) {
            return false;
        }

        return match (is_string($configured) ? mb_strtolower($configured, 'UTF-8') : $configured) {
            'true', '1', 1 => true,
            'false', '0', 0 => false,
            default => null,
        };
    }
}
