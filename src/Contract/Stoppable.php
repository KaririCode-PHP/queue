<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

/**
 * Anything that consumes jobs and can be asked to stop gracefully.
 *
 * Narrow capability shared by the blocking workers (QueueWorker,
 * FiberQueueWorker) and the non-blocking EventLoopWorker, so shutdown
 * coordination (CancellationBridge) depends on one method instead of
 * concrete worker classes.
 *
 * Contract: stop() is idempotent and never interrupts a job that is
 * already running — the worker finishes it, then stops fetching. A request
 * ends one run: the run in progress or, when there is none, the next one,
 * which takes no job. The worker can run again after that.
 *
 * Preconditions: stop() may be called at any time — from a signal handler, a
 * job or another worker — and is idempotent.
 *
 * Thread-safety: stop() only records the request; the worker acts on it
 * between jobs.
 *
 * Side effects: stop() asks the worker to stop; the job in progress finishes
 * first.
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-006
 * (Worker Resilience to Driver Faults).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Contract\Stoppable;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\QueueWorker;
 *
 * final readonly class SendInvoice implements Job {}
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $worker = new QueueWorker($queue);
 * $queue->registerHandler(SendInvoice::class, new class ($worker) implements JobHandler {
 *     public function __construct(private Stoppable $worker) {}
 *     public function handle(Job $job, JobEnvelope $envelope): void { $this->worker->stop(); }
 * });
 * $queue->dispatch(new SendInvoice());
 * $queue->dispatch(new SendInvoice());
 * $worker->run();   // returns after the job that asked for the stop
 *
 * assert($worker->processedCount === 1 && $queue->status()->pending === 1);
 * ```
 *
 * @see https://www.php.net/manual/en/function.pcntl-signal.php
 *
 * @since 4.0.0
 *
 * @api
 */
interface Stoppable
{
    public function stop(): void;

    public function isRunning(): bool;
}
