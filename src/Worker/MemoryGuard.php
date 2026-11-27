<?php

declare(strict_types=1);

namespace KaririCode\Queue\Worker;

/**
 * Shared memory limit check for queue workers.
 *
 * Prevents unbounded memory growth in long-running worker
 * processes by comparing current usage against a configurable
 * threshold. Both QueueWorker and FiberQueueWorker delegate
 * to this trait instead of duplicating the logic.
 *
 * @since 4.0.0
 *
 * @internal Implementation detail (shared by the workers only); not covered by semantic versioning.
 */
trait MemoryGuard
{
    private function memoryExceeded(): bool
    {
        return (memory_get_usage(true) / 1024 / 1024) >= $this->memoryLimitMb;
    }
}
