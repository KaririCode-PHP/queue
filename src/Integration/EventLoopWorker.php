<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\Queue\Contract\ObservableWorker;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\QueueMetrics;
use KaririCode\Queue\Core\Worker\StopRequest;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use Random\Randomizer;

/**
 * Non-blocking queue worker driven by EventLoop timers.
 *
 * Unlike QueueWorker (blocking usleep), this worker registers a one-shot
 * timer on the event loop for each poll, so it shares a single process
 * with HTTP servers, stream watchers and other timers on the same loop.
 *
 * Polling: after a job the worker polls again on the next loop tick; while
 * the queue is empty it waits workerMinSleepMs, multiplied by
 * workerBackoffMultiplier after each empty poll, up to workerMaxSleepMs.
 *
 * Lifecycle guarantees:
 *   - start() and stop() are idempotent.
 *   - stop() before start() is kept: that start() schedules no poll, and the
 *     one after it does.
 *   - stop() called from inside a job (e.g. a cancelled token bound via
 *     CancellationBridge) is honoured: no further poll is scheduled.
 *   - Driver faults never break the timer chain (JobQueue::tryPop,
 *     ADR-006).
 *
 * The worker never calls $loop->run(); it participates in the caller's
 * loop lifecycle.
 *
 * Bridge: Queue → EventLoop (suggest dependency).
 *
 * Preconditions: start() only schedules polling — the loop must run for
 * anything to happen; starting a running worker does nothing, and
 * start(maxJobs: 0) means no limit. Polling intervals are in milliseconds,
 * from workerMinSleepMs up to workerMaxSleepMs.
 *
 * Thread-safety: belongs to one event loop; drive it only from that loop.
 *
 * Side effects: schedules its polling on the event loop, one timer per poll,
 * backing off while idle; each poll runs JobQueue::processNext(); records
 * worker metrics. After each job it clears the ContextStorage through
 * JobQueue::clearContext().
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-005
 * (Fiber-Native Workers for In-Process Concurrency); ADR-011 (Complexity
 * Budgets and Parameter Objects), ADR-016 (Context Propagation Through the
 * Envelope).
 *
 * Example:
 *
 * ```php
 * use KaririCode\EventLoop\LoopFactory;
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Integration\EventLoopWorker;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 * use KaririCode\Queue\ValueObject\QueueConfiguration;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42), new DispatchOptions(queue: 'billing'));
 * $loop = LoopFactory::create();
 *
 * $worker = new EventLoopWorker($loop, $queue, new QueueConfiguration(name: 'billing'));
 * $worker->start(maxJobs: 1);   // without a limit it polls until stop()
 * $loop->run();
 *
 * assert($worker->processedCount === 1 && !$worker->isRunning());
 * ```
 *
 * @see https://github.com/KaririCode-PHP/eventloop
 *
 * @since 4.0.0
 *
 * @api
 */
final class EventLoopWorker implements ObservableWorker
{
    public readonly string $workerId;
    private ?string $timerId = null;
    private readonly StopRequest $stopRequest;
    private float $currentIntervalMs;
    public private(set) int $processedCount = 0;
    public private(set) int $failedCount = 0;

    private readonly string $queueName;
    private readonly float $baseIntervalMs;
    private readonly float $maxIntervalMs;
    private readonly float $backoffMultiplier;
    private readonly ?QueueMetrics $metrics;
    private int $maxJobs = 0;

    /** Jobs processed since the last start(): $maxJobs counts these */
    private int $handled = 0;

    /** Raised by start(): a poll from before a stop() and a new start() ends its chain */
    private int $generation = 0;

    /**
     * Queue name and polling bounds come from the configuration
     * (workerMinSleepMs → workerMaxSleepMs, workerBackoffMultiplier).
     */
    public function __construct(
        private readonly EventLoop $loop,
        private readonly JobQueue $queue,
        ?QueueConfiguration $config = null,
        ?QueueTelemetry $telemetry = null,
    ) {
        $config ??= new QueueConfiguration();
        $this->stopRequest = new StopRequest();
        $this->queueName = $config->name;
        $this->baseIntervalMs = $config->workerMinSleepMs;
        $this->maxIntervalMs = $config->workerMaxSleepMs;
        $this->backoffMultiplier = $config->workerBackoffMultiplier;
        $this->metrics = QueueMetrics::wrap($telemetry?->metrics);
        $this->workerId = 'evloop-worker-' . bin2hex((new Randomizer())->getBytes(4));
        $this->currentIntervalMs = $this->baseIntervalMs;
    }

    // ── Lifecycle ────────────────────────────────────────────────────────

    /**
     * Schedule polling on the loop; with $maxJobs > 0 the worker stops itself after that many jobs.
     */
    public function start(int $maxJobs = 0): void
    {
        if ($this->isRunning()) {
            return;
        }

        $this->maxJobs = $maxJobs;
        $this->handled = 0;
        $this->stopRequest->begin();
        ++$this->generation;
        $this->currentIntervalMs = $this->baseIntervalMs;
        $this->metrics?->increment('queue.evloop_worker.started');

        if (!$this->isRunning()) { // stop() came before this start()
            $this->endPolling();

            return;
        }

        $this->scheduleNextPoll(0.0);
    }

    #[\Override]
    public function stop(): void
    {
        $wasRunning = $this->isRunning();
        $this->stopRequest->request();

        if ($wasRunning) {
            $this->endPolling();
        }
    }

    /** Leave no poll behind and report the end of the run. */
    private function endPolling(): void
    {
        if ($this->timerId !== null) {
            $this->loop->cancel($this->timerId);
            $this->timerId = null;
        }

        $this->metrics?->increment('queue.evloop_worker.stopped');
        $this->metrics?->gauge('queue.evloop_worker.processed', $this->processedCount);
    }

    #[\Override]
    public function isRunning(): bool
    {
        return $this->stopRequest->running;
    }

    // ── Polling ──────────────────────────────────────────────────────────

    private function scheduleNextPoll(float $delayMs): void
    {
        $generation = $this->generation;
        $this->timerId = $this->loop->delay($delayMs / 1000.0, function () use ($generation): void {
            $this->timerId = null; // fired — nothing left to cancel
            // In a fiber, a job may wait on the loop (a suspension) while the loop serves others
            (new \Fiber(fn() => $this->poll($generation)))->start();
        });
    }

    private function poll(int $generation): void
    {
        // A cancelled timer never fires (EventLoop::cancel()): stop() leaves no poll behind
        try {
            $result = $this->queue->processNext($this->queueName);
        } finally {
            $this->queue->clearContext(); // a job's context never reaches the next one (ADR-016)
        }

        if ($result === null) {
            // Idle: wait the current interval, then back off towards the maximum
            $delayMs = $this->currentIntervalMs;
            $this->currentIntervalMs = min($this->currentIntervalMs * $this->backoffMultiplier, $this->maxIntervalMs);
        } else {
            ++$this->processedCount;

            if (!$result->success) {
                ++$this->failedCount;
            }

            if (++$this->handled === $this->maxJobs) {
                if ($this->isRunning()) { // a job that stopped the worker has already ended this run
                    $this->stopRequest->end();
                    $this->endPolling();
                }

                return;
            }

            $this->currentIntervalMs = $this->baseIntervalMs;
            $delayMs = 0.0; // work found: poll again on the next tick
        }

        // The job may have stopped the worker (a cancelled token), or a stop() and a start() came while it waited
        if ($this->isRunning() && $generation === $this->generation) {
            $this->scheduleNextPoll($delayMs);
        }
    }
}
