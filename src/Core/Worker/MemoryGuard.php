<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Worker;

/**
 * Shared memory limit check for queue workers.
 *
 * Prevents unbounded memory growth in long-running worker
 * processes by comparing current usage against a configurable
 * threshold. Both QueueWorker and FiberQueueWorker delegate
 * to this trait instead of duplicating the logic.
 *
 * Preconditions: the class that uses it has an int $memoryLimitMb property.
 *
 * Thread-safety: reads the memory of its own process.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     if ($this->memoryExceeded()) {
 *         break; // a process manager starts a fresh worker
 *     }
 *
 * References: ADR-006 (Worker Resilience to Driver Faults).
 *
 * @see https://www.php.net/manual/en/function.memory-get-usage.php
 *
 * @since 4.0.0
 *
 * @internal Implementation detail (shared by the workers only); not covered by semantic versioning.
 */
trait MemoryGuard
{
    private function memoryExceeded(): bool
    {
        return memory_get_usage(true) >= $this->memoryLimitMb * 1024 * 1024;
    }
}
