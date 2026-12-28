<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Worker;

use KaririCode\Queue\Contract\LeaseHeartbeat;
use KaririCode\Queue\Contract\Worker;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\QueueMetrics;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\Exception\WorkerMisuseException;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use Random\Randomizer;

/**
 * Runs up to `concurrency` jobs in one process, each inside its own Fiber.
 *
 * Scheduling is cooperative. A job gives the other jobs a turn by calling
 * JobFibers::cooperate() — for example between curl_multi_exec()
 * rounds or between chunks of a long computation. Jobs that never call it
 * run one after another, exactly as in QueueWorker.
 *
 * The worker only resumes fibers that yielded through cooperate(). A fiber
 * suspended by another scheduler (for instance an EventLoop Suspension
 * waiting for a socket) would never be resumed here, because no event loop
 * runs inside this worker. Such a job is failed permanently at its
 * suspension point (WorkerMisuseException 4033 as the cause) so it reaches the
 * dead-letter queue with an explicit reason instead of holding a slot
 * forever. For event-loop I/O use EventLoopWorker (ADR-005).
 *
 * The loop sleeps only when a cycle did no work, backing off from
 * `workerMinSleepMs` to `workerMaxSleepMs`: jobs are pulled back to back while
 * the queue has them.
 *
 * On stop() the worker takes no new jobs and drains the running ones for up
 * to `workerDrainTimeoutSeconds`; fibers still alive after that are
 * abandoned and counted (queue.fiber_worker.abandoned). With RedisDriver
 * their leases expire and the jobs are redelivered (ADR-009).
 *
 * Preconditions: jobs overlap only where handlers call
 * JobFibers::cooperate(); a job that suspends its fiber any other way fails
 * permanently (4033). Sleep bounds are in milliseconds and the memory limit
 * in MB; run(maxJobs: N) takes N jobs in that run, 0 means no limit; after
 * stop(), in-flight jobs get workerDrainTimeoutSeconds to finish before they
 * are abandoned. A stop() before run(), or while the jobs of a run that reached
 * maxJobs drain, ends the next run before it takes a job.
 *
 * Thread-safety: one run() at a time; its fibers share the JobQueue, the
 * driver and the handlers, which must tolerate interleaving at cooperate()
 * points.
 *
 * Side effects: run() blocks, running jobs in fibers it creates and sleeping
 * between idle polls; records worker metrics. After each job it clears the
 * ContextStorage through JobQueue::clearContext().
 *
 * References: ADR-005 (Fiber-Native Workers for In-Process Concurrency);
 * ADR-006 (Worker Resilience to Driver Faults); ADR-008 (Failure
 * Classification and Timeout Semantics); ADR-011 (Complexity Budgets and
 * Parameter Objects); ADR-012 (Exceptions, the QU Code Block 4000–4099 and
 * the Service Provider); ADR-016 (Context Propagation Through the Envelope).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Worker\FiberQueueWorker;
 * use KaririCode\Queue\Core\Worker\JobFibers;
 *
 * final readonly class ImportFeed implements Job
 * {
 *     public function __construct(public string $feed) {}
 * }
 *
 * $log = new ArrayObject();
 * $fibers = new JobFibers();
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->registerHandler(ImportFeed::class, new class ($fibers, $log) implements JobHandler {
 *     public function __construct(private JobFibers $fibers, private ArrayObject $log) {}
 *     public function handle(Job $job, JobEnvelope $envelope): void
 *     {
 *         foreach ([1, 2] as $page) {
 *             $this->log[] = "{$job->feed}{$page}";
 *             $this->fibers->cooperate();   // the worker runs other jobs in between
 *         }
 *     }
 * });
 * $queue->dispatch(new ImportFeed('a'));
 * $queue->dispatch(new ImportFeed('b'));
 *
 * $worker = new FiberQueueWorker($queue, jobFibers: $fibers);
 * $worker->run(maxJobs: 2);
 *
 * assert($log->getArrayCopy() === ['a1', 'b1', 'a2', 'b2']);
 * ```
 *
 * @see https://www.php.net/manual/en/language.fibers.php
 *
 * @since 4.0.0
 *
 * @api
 */
final class FiberQueueWorker implements Worker
{
    use MemoryGuard;

    private readonly StopRequest $stopRequest;
    public readonly string $workerId;
    private int $taken = 0;
    public private(set) int $processedCount = 0;
    public private(set) int $failedCount = 0;

    /** @var array<int, \Fiber<mixed, mixed, mixed, mixed>> live fibers by object id */
    private array $fibers = [];

    /** @var array<int, string> job id of each live fiber */
    private array $jobIds = [];

    /** @var array<int, true> fibers waiting at a cooperative yield */
    private array $yielded = [];

    /** Where this worker's jobs cooperate; hand it to handlers that call cooperate(). */
    public readonly JobFibers $jobFibers;

    private readonly string $queueName;
    private readonly int $concurrency;
    private readonly float $minSleepMs;
    private readonly float $maxSleepMs;
    private readonly float $backoffMultiplier;
    private readonly int $memoryLimitMb;
    private readonly float $drainTimeoutSeconds;
    private readonly ?QueueMetrics $metrics;

    /**
     * Queue name, concurrency, idle polling bounds, memory limit and drain
     * timeout come from the configuration (Spec V4.3.3 §13).
     */
    public function __construct(
        private readonly JobQueue $queue,
        ?QueueConfiguration $config = null,
        ?QueueTelemetry $telemetry = null,
        ?JobFibers $jobFibers = null,
    ) {
        $config ??= new QueueConfiguration();
        $this->stopRequest = new StopRequest();
        $queue->verifyFiberContext($config->multiTenant, $telemetry);
        $this->jobFibers = $jobFibers ?? new JobFibers();
        $this->queueName = $config->name;
        $this->concurrency = $config->workerConcurrency;
        $this->minSleepMs = $config->workerMinSleepMs;
        $this->maxSleepMs = $config->workerMaxSleepMs;
        $this->backoffMultiplier = $config->workerBackoffMultiplier;
        $this->memoryLimitMb = $config->workerMemoryLimitMb;
        $this->drainTimeoutSeconds = $config->workerDrainTimeoutSeconds;
        $this->metrics = QueueMetrics::wrap($telemetry?->metrics);
        $this->workerId = 'fiber-worker-' . bin2hex((new Randomizer())->getBytes(4));
    }

    // ── Lifecycle ────────────────────────────────────────────────────────

    #[\Override]
    public function run(int $maxJobs = 0): void
    {
        $this->stopRequest->begin();
        $this->taken = 0; // maxJobs counts the jobs of this run
        $this->metrics?->increment('queue.fiber_worker.started');

        // isRunning(): stop() may be called by a job or by spawnFibers() (maxJobs)
        $sleepMs = $this->minSleepMs;

        while ($this->isRunning() && !$this->memoryExceeded()) {
            $spawned = $this->spawnFibers($maxJobs);
            $resumed = $this->resumeYieldedFibers();

            if ($spawned || $resumed) {
                $sleepMs = $this->minSleepMs;

                continue;
            }

            // Idle: back off from the minimum to the maximum polling interval
            usleep((int) ($sleepMs * 1000.0));
            $sleepMs = min($sleepMs * $this->backoffMultiplier, $this->maxSleepMs);
        }

        $this->stopRequest->end();
        $this->drain();

        $this->metrics?->increment('queue.fiber_worker.stopped');
        $this->metrics?->gauge('queue.fiber_worker.jobs_processed', $this->processedCount);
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

    // ── Scheduling ───────────────────────────────────────────────────────

    private function spawnFibers(int $maxJobs): bool
    {
        $admitted = 0;
        $capacity = $this->concurrency - \count($this->fibers);

        while ($this->isRunning() && $admitted < $capacity) {
            if ($this->memoryExceeded() || ($maxJobs > 0 && $this->taken >= $maxJobs)) {
                break;
            }

            $envelope = $this->queue->tryPop($this->queueName);

            if ($envelope === null) {
                break;
            }

            ++$this->taken;
            ++$admitted;
            $this->startJob($envelope);
        }

        if ($maxJobs > 0 && $this->taken >= $maxJobs) {
            $this->stopRequest->end();
        }

        return $admitted > 0;
    }

    private function startJob(\KaririCode\Queue\Core\JobEnvelope $envelope): void
    {
        $fiber = new \Fiber(function () use ($envelope): void {
            try {
                $result = $this->queue->processEnvelope($this->queueName, $envelope);
            } finally {
                $this->queue->clearContext(); // inside the job's fiber: a per-fiber storage clears this job only
            }
            ++$this->processedCount;

            if (!$result->success) {
                ++$this->failedCount;
            }
        });

        $this->jobFibers->adopt($fiber);
        $driver = $this->queue->driver;
        if ($driver instanceof LeaseHeartbeat) {
            $queueName = $this->queueName;
            $this->jobFibers->onResume($fiber, static function () use ($driver, $queueName, $envelope): void {
                $driver->heartbeat($queueName, $envelope);
            });
        }
        $id = spl_object_id($fiber);
        $this->fibers[$id] = $fiber;
        $this->jobIds[$id] = $envelope->id->value;

        $this->advance($fiber, static fn(\Fiber $running): mixed => $running->start());
    }

    private function resumeYieldedFibers(): bool
    {
        if ($this->yielded === []) {
            return false;
        }

        $ready = $this->yielded;
        $this->yielded = [];

        foreach (array_keys($ready) as $id) {
            $fiber = $this->fibers[$id] ?? null;

            if ($fiber !== null && $fiber->isSuspended()) {
                $this->advance($fiber, static fn(\Fiber $running): mixed => $running->resume());
            }
        }

        return true;
    }

    /**
     * Run one step of a fiber and classify where it stopped.
     *
     * @param \Fiber<mixed, mixed, mixed, mixed> $fiber
     * @param \Closure(\Fiber<mixed, mixed, mixed, mixed>): mixed $step
     */
    private function advance(\Fiber $fiber, \Closure $step, bool $afterForeignSuspension = false): void
    {
        $id = spl_object_id($fiber);

        try {
            /** @var mixed $suspendValue what the fiber passed to Fiber::suspend(), or null when it ended */
            $suspendValue = $step($fiber);
        } catch (\Throwable) {
            // processEnvelope() never throws; this guards against broken fiber state
            $this->metrics?->increment('queue.fiber_worker.fiber_error');
            $this->forget($id);

            return;
        }

        if ($fiber->isTerminated()) {
            $this->forget($id);

            return;
        }

        if ($this->jobFibers->isCooperation($suspendValue)) {
            $this->yielded[$id] = true;

            return;
        }

        if ($afterForeignSuspension) {
            // The job caught the failure and suspended again: give up on it
            $this->metrics?->increment('queue.fiber_worker.abandoned');
            $this->forget($id);

            return;
        }

        $this->metrics?->increment('queue.fiber_worker.foreign_suspension');
        $failure = PermanentFailureException::ofJob($this->jobIds[$id], WorkerMisuseException::foreignSuspension());
        $this->advance(fiber: $fiber, step: static fn(\Fiber $running): mixed => $running->throw($failure), afterForeignSuspension: true);
    }

    private function drain(): void
    {
        $deadline = (int) hrtime(true) + (int) ($this->drainTimeoutSeconds * 1_000_000_000.0);

        while ($this->yielded !== [] && (int) hrtime(true) < $deadline) {
            $this->resumeYieldedFibers();
        }

        if ($this->fibers !== []) {
            $this->metrics?->increment('queue.fiber_worker.abandoned', \count($this->fibers));
            $this->fibers = $this->jobIds = $this->yielded = [];
        }
    }

    private function forget(int $id): void
    {
        unset($this->fibers[$id], $this->jobIds[$id], $this->yielded[$id]);
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public int $activeFiberCount {
        get => \count($this->fibers);
    }
}
