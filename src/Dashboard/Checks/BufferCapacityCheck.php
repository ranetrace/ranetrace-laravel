<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Dashboard\Checks;

use Ranetrace\Laravel\Dashboard\DashboardData;

/**
 * Buffers at/over capacity, or with an active overflow flag, mean data is being
 * dropped (oldest items first). Overflow is active data loss; near-capacity is a
 * warning that loss is imminent.
 */
class BufferCapacityCheck implements Check
{
    public function run(array $status): CheckResult
    {
        $overflowing = $status['buffers']['overflowing'] ?? [];
        if (! empty($overflowing)) {
            return CheckResult::fail(
                'buffer_capacity',
                'Buffer overflow: '.implode(', ', $overflowing),
                'Oldest items are being dropped (active data loss). Speed up draining: check `ranetrace:work` and queue throughput.'
            );
        }

        $near = DashboardData::buffersNearCapacity($status);
        if (! empty($near)) {
            return CheckResult::warn(
                'buffer_capacity',
                'Buffers near capacity: '.implode(', ', $near),
                'Data loss is imminent once a buffer fills. Confirm the worker is keeping up.'
            );
        }

        return CheckResult::pass('buffer_capacity', 'Buffers have headroom');
    }
}
