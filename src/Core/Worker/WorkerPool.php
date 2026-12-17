<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Worker;

use KaririCode\Queue\Contract\ObservableWorker;

/**
 * Stops and observes the workers of one process as a group.
 *
 * A pool does not run workers. A blocking worker (QueueWorker,
 * FiberQueueWorker) occupies its process, so N blocking workers means N
 * processes under a process manager (systemd, Supervisor, Kubernetes) —
 * the model Laravel and Symfony document for their workers. Several
 * EventLoopWorker instances, one per queue, can share one process and one
 * loop: attach them here to stop them together, on demand or on SIGTERM /
 * SIGINT / SIGQUIT, and to read their aggregated counters.
 *
 * Preconditions: the pool does not run workers: attach() workers that run
 * elsewhere (their own process or loop); it groups them so
 * registerSignalHandlers() and stopAll() reach every one, and it sums their
 * counters.
 *
 * Thread-safety: one pool per process; its signal handlers are process-wide.
 *
 * Side effects: registerSignalHandlers() installs process-wide handlers for
 * SIGTERM, SIGINT and SIGQUIT; stopAll() stops every attached worker.
 *
 * References: ADR-001 (Signal Handler Composition over Reimplementation);
 * ADR-005 (Fiber-Native Workers for In-Process Concurrency); ADR-012
 * (Exceptions, the QU Code Block 4000–4099 and the Service Provider).
 *
 * Example:
 *
 *     use KaririCode\Queue\Core\Worker\WorkerPool;
 *
 *     $pool = new WorkerPool();
 *     $pool->attach($emailWorker);
 *     $pool->attach($billingWorker);
 *     $pool->registerSignalHandlers(); // SIGTERM stops every attached worker
 *     printf("%d processed, %d failed\n", $pool->totalProcessed, $pool->totalFailed);
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/CompetingConsumers.html
 *
 * @since 4.0.0
 *
 * @api
 */
final class WorkerPool
{
    /** @var list<ObservableWorker> */
    private array $workers = [];

    public function __construct(
        private ?GracefulShutdown $shutdown = null,
    ) {}

    public function attach(ObservableWorker $worker): void
    {
        $this->workers[] = $worker;
    }

    // ── Lifecycle ────────────────────────────────────────────────────────

    /**
     * Stop every attached worker when the process receives a termination signal.
     */
    public function registerSignalHandlers(): void
    {
        $shutdown = $this->shutdown ??= new GracefulShutdown();
        $shutdown->onShutdown(function (): void {
            $this->stopAll();
        });
        $shutdown->register();
    }

    public function stopAll(): void
    {
        foreach ($this->workers as $worker) {
            $worker->stop();
        }
    }

    // ── Aggregate Statistics ─────────────────────────────────────────────

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $runningCount {
        get => \count(array_filter($this->workers, static fn(ObservableWorker $worker): bool => $worker->isRunning()));
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $totalProcessed {
        get => array_sum(array_map(static fn(ObservableWorker $worker): int => $worker->processedCount, $this->workers));
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $totalFailed {
        get => array_sum(array_map(static fn(ObservableWorker $worker): int => $worker->failedCount, $this->workers));
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $workerCount {
        get => \count($this->workers);
    }

    /**
     * @var list<string>
     *
     * @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored
     */
    public array $workerIds {
        get => array_map(static fn(ObservableWorker $worker): string => $worker->workerId, $this->workers);
    }
}
