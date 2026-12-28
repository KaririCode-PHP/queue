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
 * worker can run() again. A stop() before run() ends that run before it takes
 * a job.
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
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\Worker;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\QueueWorker;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * function drain(Worker $worker, int $jobs): void
 * {
 *     $worker->run(maxJobs: $jobs);   // returns after that many, a stop() or the memory limit
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42));
 * $queue->dispatch(new SendInvoice(43));
 * drain(new QueueWorker($queue), 2);
 *
 * assert($queue->status()->pending === 0);
 * ```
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
