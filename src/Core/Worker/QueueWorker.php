<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Worker;

use KaririCode\Queue\Contract\Worker;
use KaririCode\Queue\Contract\WorkerEventHandler;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\QueueMetrics;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use Random\Randomizer;

/**
 * Long-running worker that polls a queue and processes jobs.
 *
 * Adaptive polling: after a job the next poll follows at once; while the
 * queue is empty the worker sleeps workerMinSleepMs, multiplied by
 * workerBackoffMultiplier after each empty poll, up to workerMaxSleepMs.
 * This reduces CPU and I/O pressure during idle periods without throttling
 * a busy queue (ARFA 1.3 P3, Adaptive Context).
 *
 * Preconditions: run() blocks; sleep bounds are in milliseconds and the
 * memory limit in MB, checked after each job; run(maxJobs: N) returns after
 * N jobs of that run, 0 means no limit, and a stopped worker can run again. A
 * stop() before run() ends that run before it takes a job.
 *
 * Thread-safety: one run() at a time per instance.
 *
 * Side effects: run() blocks in a polling loop, sleeping between empty polls;
 * emits lifecycle callbacks, fail-open (a listener that throws is counted as
 * queue.events.listener_error), and metrics. After each job it clears the
 * ContextStorage through JobQueue::clearContext().
 *
 * References: ADR-021 (queue:work and the recipe); ADR-005 (Fiber-Native Workers for In-Process Concurrency);
 * ADR-006 (Worker Resilience to Driver Faults); ADR-011 (Complexity Budgets
 * and Parameter Objects); ADR-012 (Exceptions, the QU Code Block 4000–4099
 * and the Service Provider), ADR-016 (Context Propagation Through the
 * Envelope).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\QueueWorker;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 * use KaririCode\Queue\ValueObject\QueueConfiguration;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->registerHandler(SendInvoice::class, new class implements JobHandler {
 *     public function handle(Job $job, JobEnvelope $envelope): void {}
 * });
 * $queue->dispatch(new SendInvoice(42), new DispatchOptions(queue: 'billing'));
 *
 * $worker = new QueueWorker($queue, new QueueConfiguration(name: 'billing'));
 * $worker->run(maxJobs: 1);   // without a limit it polls until stop()
 *
 * assert($worker->processedCount === 1 && $worker->failedCount === 0);
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/PollingConsumer.html
 *
 * @since 4.0.0
 *
 * @api
 */
final class QueueWorker implements Worker
{
    use MemoryGuard;

    private readonly StopRequest $stopRequest;
    public private(set) string $workerId;
    public private(set) int $processedCount = 0;
    public private(set) int $failedCount = 0;

    private readonly string $queueName;
    private readonly float $minSleepMs;
    private readonly float $maxSleepMs;
    private readonly float $backoffMultiplier;
    private readonly int $memoryLimitMb;
    private readonly ?WorkerEventHandler $eventHandler;
    private readonly ?QueueMetrics $metrics;

    /**
     * Queue name, polling bounds, backoff multiplier and memory limit come from
     * the configuration; reporting from the telemetry (Spec V4.3.3 §13).
     */
    public function __construct(
        private readonly JobQueue $queue,
        ?QueueConfiguration $config = null,
        ?QueueTelemetry $telemetry = null,
    ) {
        $config ??= new QueueConfiguration();
        $this->stopRequest = new StopRequest();
        $this->queueName = $config->name;
        $this->minSleepMs = $config->workerMinSleepMs;
        $this->maxSleepMs = $config->workerMaxSleepMs;
        $this->backoffMultiplier = $config->workerBackoffMultiplier;
        $this->memoryLimitMb = $config->workerMemoryLimitMb;
        $this->eventHandler = $telemetry?->events;
        $this->metrics = QueueMetrics::wrap($telemetry?->metrics);
        $this->workerId = 'worker-' . bin2hex((new Randomizer())->getBytes(4));
    }

    #[\Override]
    public function run(int $maxJobs = 0): void
    {
        $this->stopRequest->begin();
        $this->emit(fn(WorkerEventHandler $events) => $events->onWorkerStarted($this->workerId, $this->queueName));
        $this->metrics?->increment('queue.worker.started');

        $sleepMs = $this->minSleepMs;
        $handled = 0;

        while ($this->isRunning()) { // stop() runs from a signal handler or a job
            if (!$this->processOne()) {
                // Idle: back off from the minimum to the maximum polling interval
                $this->emit(fn(WorkerEventHandler $events) => $events->onQueueEmpty($this->queueName));
                usleep((int) ($sleepMs * 1000.0));
                $sleepMs = min($sleepMs * $this->backoffMultiplier, $this->maxSleepMs);

                continue;
            }

            $sleepMs = $this->minSleepMs; // a queue with work is polled again at once

            if (++$handled === $maxJobs || $this->memoryExceeded()) {
                break;
            }
        }

        $this->stopRequest->end();
        $this->emit(fn(WorkerEventHandler $events) => $events->onWorkerStopped($this->workerId));
        $this->metrics?->increment('queue.worker.stopped');
        $this->metrics?->gauge('queue.worker.jobs_processed', $this->processedCount);
    }

    /**
     * Deliver a lifecycle callback; a listener that throws never stops the
     * worker (ADR-006).
     *
     * @param \Closure(WorkerEventHandler): void $callback
     */
    private function emit(\Closure $callback): void
    {
        if ($this->eventHandler === null) {
            return;
        }

        try {
            $callback($this->eventHandler);
        } catch (\Throwable) {
            $this->metrics?->increment('queue.events.listener_error');
        }
    }

    /** Process the next job, if there is one; false when the queue had none. */
    private function processOne(): bool
    {
        try {
            $result = $this->queue->processNext($this->queueName);
        } finally {
            $this->queue->clearContext(); // a job's context never reaches the next one (ADR-016)
        }

        if ($result === null) {
            return false;
        }

        ++$this->processedCount;

        if (!$result->success) {
            ++$this->failedCount;
        }

        return true;
    }

    #[\Override]
    public function stop(): void
    {
        $this->stopRequest->request();
    }

    #[\Override]
    public function isRunning(): bool
    {
        return $this->stopRequest->running;
    }

}
