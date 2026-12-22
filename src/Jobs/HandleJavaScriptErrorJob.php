<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Jobs;

use Ranetrace\Laravel\Services\RanetraceBatchBuffer;

class HandleJavaScriptErrorJob extends BaseRanetraceJob
{
    public function __construct(
        protected array $errorData
    ) {
        $this->assignQueue();
    }

    /**
     * @return array<string, mixed>
     */
    public function getErrorData(): array
    {
        return $this->errorData;
    }

    /**
     * The item this job buffers: the captured data held to the allowed keys
     * and the per-item byte budget, or null when it is over that budget.
     *
     * @return array<string, mixed>|null
     */
    public function bufferedItem(): ?array
    {
        return $this->filterPayload($this->errorData);
    }

    protected function capture(RanetraceBatchBuffer $buffer): void
    {
        // Add to buffer - batch jobs are dispatched by scheduler/command only
        $this->bufferOrRelease($buffer, $this->bufferedItem());
    }

    protected function bufferType(): string
    {
        return 'javascript_errors';
    }

    protected function getConfigPath(): string
    {
        return 'ranetrace.javascript_errors';
    }

    /**
     * @return array<int, string>
     */
    protected function getAllowedKeys(): array
    {
        return [
            'id',
            'message',
            'stack',
            'type',
            'filename',
            'line',
            'column',
            'user_agent',
            'url',
            'timestamp',
            'environment',
            'user_id',
            'session_id',
            'breadcrumbs',
            'context',
            'browser_info',
        ];
    }
}
