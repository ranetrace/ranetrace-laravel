<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Jobs;

use Ranetrace\Laravel\Services\RanetraceBatchBuffer;

class HandleLogJob extends BaseRanetraceJob
{
    public function __construct(
        protected array $logData
    ) {
        $this->assignQueue();
    }

    /**
     * @return array<string, mixed>
     */
    public function getLogData(): array
    {
        return $this->logData;
    }

    /**
     * The item this job buffers: the captured data held to the allowed keys
     * and the per-item byte budget, or null when it is over that budget.
     *
     * @return array<string, mixed>|null
     */
    public function bufferedItem(): ?array
    {
        return $this->filterPayload($this->logData);
    }

    public function outlivesRollback(): bool
    {
        return true;
    }

    protected function capture(RanetraceBatchBuffer $buffer): void
    {
        // Add to buffer - batch jobs are dispatched by scheduler/command only
        $this->bufferOrRelease($buffer, $this->bufferedItem());
    }

    protected function bufferType(): string
    {
        return 'logs';
    }

    protected function getConfigPath(): string
    {
        return 'ranetrace.logging';
    }

    /**
     * @return array<int, string>
     */
    protected function getAllowedKeys(): array
    {
        return [
            'level',
            'message',
            'context',
            'channel',
            'timestamp',
            'extra',
        ];
    }
}
