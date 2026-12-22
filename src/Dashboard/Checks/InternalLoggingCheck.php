<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Dashboard\Checks;

use Ranetrace\Laravel\Support\SwitchConfig;

/**
 * The internal log is how capture/drain failures become visible. With it off,
 * the installation is flying blind.
 */
class InternalLoggingCheck implements Check
{
    public function run(array $status): CheckResult
    {
        if (SwitchConfig::isOn('ranetrace.internal_logging.enabled')) {
            return CheckResult::pass('internal_logging', 'Internal logging is enabled');
        }

        return CheckResult::warn(
            'internal_logging',
            'Internal logging is disabled',
            'You will not see capture, drain, or overflow failures. Set RANETRACE_INTERNAL_LOGGING_ENABLED=true.'
        );
    }
}
