<?php

declare(strict_types=1);

namespace KaririCode\Queue\Worker;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\Queue\Contract\Worker;
use KaririCode\Queue\Contract\WorkerEventHandler;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use Random\Randomizer;

/**
 * Long-running worker that polls a queue and processes jobs.
 *
 * Features adaptive polling: when the queue is empty, the sleep
 * interval increases exponentially (up to maxSleep). When jobs
 * are found, it resets to minSleep. This reduces CPU and I/O
 * pressure during idle periods (ARFA 1.3 P3 — Adaptive Context).
 *
 * Preconditions: run() blocks; sleep bounds are in milliseconds
 * (workerMinSleepMs up to workerMaxSleepMs) and the memory limit in MB,
 * checked after each job; run(maxJobs: 0) means no limit, and a stopped
 * worker can run again.
 *
 * Thread-safety: one run() at a time per instance.
 *
 * Side effects: run() blocks in a polling loop, sleeping between empty polls;
 * emits lifecycle callbacks and metrics. After each job it clears the
 * ContextStorage through JobQueue::clearContext().
 *
 * References: ADR-005 (Fiber-Native Workers for In-Process Concurrency);
 * ADR-006 (Worker Resilience to Driver Faults); ADR-011 (Complexity Budgets
 * and Parameter Objects); ADR-012 (Contract Exception Families and Service
 * Provider), ADR-016 (Context Propagation Through the Envelope).
 *
 * Example:
 *
 *     use KaririCode\Queue\ValueObject\QueueConfiguration;
 *     use KaririCode\Queue\Worker\QueueWorker;
 *
 *     (new QueueWorker($queue, new QueueConfiguration(name: 'billing', workerMemoryLimitMb: 256)))->run();
 *
 * @since 4.0.0
 */
final class QueueWorker implements Worker
{
    use MemoryGuard;

    private bool $shouldRun = false;
    public private(set) string $workerId;
    public private(set) int $processedCount = 0;
    public private(set) int $failedCount = 0;

    private readonly string $queueName;
    private readonly float $minSleepMs;
    private readonly float $maxSleepMs;
    private readonly float $backoffMultiplier;
    private readonly int $memoryLimitMb;
    private readonly ?WorkerEventHandler $eventHandler;
    private readonly ?MetricsCollector $metrics;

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
        $this->queueName = $config->name;
        $this->minSleepMs = $config->workerMinSleepMs;
        $this->maxSleepMs = $config->workerMaxSleepMs;
        $this->backoffMultiplier = $config->workerBackoffMultiplier;
        $this->memoryLimitMb = $config->workerMemoryLimitMb;
        $this->eventHandler = $telemetry?->events;
        $this->metrics = $telemetry?->metrics;
        $this->workerId = 'worker-' . bin2hex((new Randomizer())->getBytes(4));
    }

    #[\Override]
    public function run(int $maxJobs = 0): void
    {
        $this->shouldRun = true;
        $this->eventHandler?->onWorkerStarted($this->workerId, $this->queueName);
        $this->metrics?->increment('queue.worker.started');

        $sleepMs = $this->minSleepMs;

        while ($this->shouldRun) {
            try {
                $result = $this->queue->processNext($this->queueName);
            } finally {
                $this->queue->clearContext(); // a job's context never reaches the next one (ADR-016)
            }

            if ($result !== null) {
                ++$this->processedCount;

                if (!$result->success) {
                    ++$this->failedCount;
                }

                $sleepMs = $this->minSleepMs;

                if ($maxJobs > 0 && $this->processedCount >= $maxJobs) {
                    break;
                }
            } else {
                $this->eventHandler?->onQueueEmpty($this->queueName);
                $sleepMs = min($sleepMs * $this->backoffMultiplier, $this->maxSleepMs);
            }

            if ($this->memoryExceeded()) {
                break;
            }

            usleep((int) ($sleepMs * 1000));
        }

        $this->shouldRun = false;
        $this->eventHandler?->onWorkerStopped($this->workerId);
        $this->metrics?->increment('queue.worker.stopped');
        $this->metrics?->gauge('queue.worker.jobs_processed', $this->processedCount);
    }

    #[\Override]
    public function stop(): void
    {
        $this->shouldRun = false;
    }

    #[\Override]
    public function isRunning(): bool
    {
        return $this->shouldRun;
    }

}
