<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

/**
 * A worker whose identity and counters can be read while it runs.
 *
 * Implemented by QueueWorker, FiberQueueWorker and EventLoopWorker, so a
 * WorkerPool aggregates them through this contract instead of probing
 * methods at runtime.
 *
 * Preconditions: workerId is fixed for the instance's lifetime; the counters
 * only grow, by one per job that finished — successfully or not for
 * processedCount, unsuccessfully for failedCount.
 *
 * Thread-safety: the counters live in the worker's process: read them there
 * (WorkerPool sums them); other processes do not see them.
 *
 * Example:
 *
 *     printf("%s: %d processed, %d failed\n", $worker->workerId, $worker->processedCount, $worker->failedCount);
 *
 * @since 4.0.0
 */
interface ObservableWorker extends Stoppable
{
    public string $workerId { get; }

    public int $processedCount { get; }

    public int $failedCount { get; }
}
