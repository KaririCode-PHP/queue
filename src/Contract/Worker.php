<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

/**
 * Contract for queue workers that process jobs in a loop.
 *
 * Both blocking (QueueWorker) and concurrent (FiberQueueWorker)
 * implementations share this API, enabling polymorphic pool
 * management and dependency injection.
 *
 * Preconditions: run() blocks the calling process until stop(), until
 * maxJobs jobs (0 means no limit) or until the memory limit; a stopped
 * worker can run() again.
 *
 * Thread-safety: one run() at a time per instance.
 *
 * Side effects: run() blocks, processing jobs until stopped, until maxJobs
 * is reached or the memory limit is hit.
 *
 * References: ADR-006 (Worker Resilience to Driver Faults); ADR-011
 * (Complexity Budgets and Parameter Objects).
 *
 * Example:
 *
 *     $worker->run(maxJobs: 1_000); // returns after 1 000 jobs, a stop() or the memory limit
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/PollingConsumer.html
 *
 * @since 4.0.0
 *
 * @api
 */
interface Worker extends ObservableWorker
{
    /**
     * Start the worker loop.
     *
     * Blocks until stop() is called, memory limit is exceeded,
     * or maxJobs is reached (0 = unlimited).
     */
    public function run(int $maxJobs = 0): void;

    #[\Override]
    public function stop(): void;

    #[\Override]
    public function isRunning(): bool;

}
