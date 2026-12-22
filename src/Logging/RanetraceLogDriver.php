<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Logging;

use Monolog\Logger;
use Psr\Log\LoggerInterface;

class RanetraceLogDriver
{
    /**
     * Create a custom Monolog instance for Ranetrace
     */
    public function __invoke(array $config): LoggerInterface
    {
        $logger = new Logger($config['channel'] ?? 'ranetrace');

        $logger->pushHandler(new RanetraceLogHandler(
            LoggingConfig::level($config['level'] ?? null),
            $config['bubble'] ?? true
        ));

        return $logger;
    }
}
