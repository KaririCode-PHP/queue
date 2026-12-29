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
 * Side effects: none of its own: reading the identity and the counters
 * changes nothing.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\ObservableWorker;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\QueueWorker;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * function report(ObservableWorker $worker): string
 * {
 *     return "{$worker->processedCount} processed, {$worker->failedCount} failed";
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42));   // no handler is registered, so it fails
 * $worker = new QueueWorker($queue);
 * $worker->run(maxJobs: 1);
 *
 * assert(report($worker) === '1 processed, 1 failed');
 * ```
 *
 * References: ADR-005 (Fiber-Native Workers for In-Process Concurrency).
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/CompetingConsumers.html
 *
 * @since 4.0.0
 *
 * @api
 */
interface ObservableWorker extends Stoppable
{
    public string $workerId { get; }

    public int $processedCount { get; }

    public int $failedCount { get; }
}
