<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

use KaririCode\AsyncPrimitives\Contract\BackoffStrategy;
use KaririCode\AsyncPrimitives\Core\Retry\ExponentialBackoff;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Exception\Failure;
use KaririCode\Queue\Contract\ContextPropagator;
use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobHandler;
use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Contract\WorkerEventHandler;
use KaririCode\Queue\Core\Worker\FiberContext;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Exception\HandlerNotFoundException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Exception\OperationFailedException;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\Exception\PopFailedException;
use KaririCode\Queue\Exception\PushFailedException;
use KaririCode\Queue\Exception\UnprocessableJobException;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;

/**
 * Hands slow work to a worker and sees each job through: run, retried with a delay, or kept as a dead letter.
 *
 * Coordinates the full lifecycle: dispatch → push → pop → middleware
 * pipeline → handler → acknowledge, retry or dead-letter.
 *
 * Failure-handling guarantees (ADR-006, ADR-008):
 *   - processNext() and processEnvelope() never throw for backend
 *     faults. Pop, acknowledge, re-enqueue and dead-letter errors are
 *     recorded as queue.driver.* metrics and the worker keeps running.
 *   - A handler failure is retried with the BackoffStrategy delay while
 *     attempts <= maxRetries (total attempts = maxRetries + 1), then the
 *     job is dead-lettered. A failure that says when to come back (a rate
 *     limit's ResourceExhausted, a breaker's rejection) waits at least that
 *     long (ADR-018).
 *   - Permanent failures (UnprocessableJobException) skip retries.
 *   - A job whose handler succeeded is never re-run because its
 *     acknowledgement failed; any redelivery follows the driver's own
 *     at-least-once semantics.
 *
 * Priority, retry budget and default queue come from QueueConfiguration
 * unless dispatch() overrides them.
 *
 * Retry delays delegate to AsyncPrimitives' BackoffStrategy (ADR-002).
 * Cross-cutting behaviour lives in the middleware chain (ADR-004).
 *
 * Preconditions: register a handler for each job class before a worker meets
 * it — a job without one fails with UnprocessableJobException (4020).
 * Middleware run in the order added, the first one outermost. Configure both
 * at boot, before workers start.
 *
 * Thread-safety: handlers and middleware are only read while jobs run, so
 * the fibers of a FiberQueueWorker share one JobQueue safely; changing them
 * during processing is not supported. The ids of the jobs in progress are
 * kept to recognise a redelivery of one of them.
 *
 * Side effects: dispatch() writes jobs through the driver; processNext()
 * reserves one, runs its handler through the middleware, then acknowledges
 * it, requeues it with backoff or dead-letters it; a redelivery skipped while
 * the job still runs in this process is requeued too. Metrics and lifecycle
 * callbacks are emitted fail-open. processEnvelope() makes the job's dispatch
 * context current through the ContextPropagator, and clearContext() clears
 * the ContextStorage.
 *
 * References: ADR-021 (queue:work and the recipe); ADR-003 (Optional Ecosystem Bridges via suggest); ADR-011
 * (Complexity Budgets and Parameter Objects); ADR-012 (Exceptions, the QU
 * Code Block 4000–4099 and the Service Provider); ADR-009 (At-Least-Once
 * Delivery in RedisDriver); ADR-013 (The Driver Owns
 * the Clock), ADR-014 (Inspection and Batch Progress in the Driver), ADR-015
 * (Monotonic Identifiers), ADR-016 (Context Propagation Through the
 * Envelope), ADR-018 (Retry by Category, after the Failure's Own Delay),
 * ADR-020 (The Dispatch Lane).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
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
 * $queue->dispatch(new SendInvoice(42), new DispatchOptions(queue: 'billing', maxRetries: 5));
 *
 * $result = $queue->processNext('billing');   // one job through middleware and handler
 *
 * assert($result !== null && $result->success);
 * assert($queue->status('billing')->total === 0);
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/DeadLetterChannel.html
 *
 * @since 4.0.0
 *
 * @api
 */
final class JobQueue
{
    /** Bound each poll even if a custom driver repeatedly returns the same corrupt payload. */
    private const int MAX_POP_ATTEMPTS = 32;

    /** QueueConfiguration::$name: the queue of a dispatch or poll that names none */
    private readonly string $defaultQueue;

    /** @var array<class-string<Job>, JobHandler> */
    private array $handlers = [];

    /** @var list<JobMiddleware> */
    private array $middleware = [];

    private readonly BackoffStrategy $backoff;
    private readonly QueueConfiguration $config;
    private readonly ?QueueMetrics $metrics;
    private readonly ?WorkerEventHandler $events;

    private readonly ?ContextPropagator $propagator;

    private readonly ?ContextStorage $context;

    /** @var array<string, int> runs in progress in this process, by job id */
    private array $running = [];

    /** Dispatch order survives a millisecond: Redis breaks score ties by ID (ADR-015). */
    private readonly JobIdentifierSequence $identifiers;

    public function __construct(
        public readonly QueueDriver $driver,
        ?QueueConfiguration $config = null,
        ?QueueTelemetry $telemetry = null,
        ?BackoffStrategy $backoff = null,
    ) {
        $this->identifiers = new JobIdentifierSequence();
        $this->config = $config ?? new QueueConfiguration();
        $this->metrics = QueueMetrics::wrap($telemetry?->metrics);
        $this->events = $telemetry?->events;
        $this->propagator = $telemetry?->propagator;
        $this->context = $telemetry?->context;
        $this->backoff = $backoff ?? new ExponentialBackoff();
        $this->defaultQueue = $this->config->name;
    }

    /** @internal Check the storage actually used by this queue, even if the worker overrides its config. */
    public function verifyFiberContext(bool $multiTenant, ?QueueTelemetry $worker): void
    {
        if (!$multiTenant && !$this->config->multiTenant) {
            return;
        }
        if (!$this->context instanceof FiberContext || $this->propagator !== $this->context
            || ($worker->context ?? $this->context) !== $this->context
            || ($worker->propagator ?? $this->propagator) !== $this->propagator) {
            throw InvalidConfigurationException::invalidContext();
        }
    }

    // ── Configuration ────────────────────────────────────────────────────

    /**
     * @param class-string<Job> $jobClass
     */
    public function registerHandler(string $jobClass, JobHandler $handler): void
    {
        $this->handlers[$jobClass] = $handler;
    }

    /**
     * Append a middleware; the first one added is the outermost wrapper.
     */
    public function addMiddleware(JobMiddleware $middleware): void
    {
        $this->middleware[] = $middleware;
    }

    // ── Dispatch ─────────────────────────────────────────────────────────

    public function dispatch(Job $job, ?DispatchOptions $options = null): JobEnvelope
    {
        $now = $this->driver->clock->now();
        $queue = $options->queue ?? $this->defaultQueue;
        $envelope = new JobEnvelope(
            job: $job,
            id: $this->identifiers->next($now),
            createdAt: $now,
            priority: $options->priority ?? $this->config->defaultPriority,
            maxRetries: $options->maxRetries ?? $this->config->defaultMaxRetries,
            delaySeconds: $options === null ? 0 : $options->delaySeconds,
            queueName: $queue,
            context: $this->propagator?->capture() ?? [],
        );

        $start = (int) hrtime(true);

        try {
            $this->driver->push($queue, $envelope);
        } catch (\Throwable $throwable) {
            throw $throwable instanceof DriverFailureException
                ? $throwable
                : PushFailedException::onQueue($queue, $throwable);
        }

        $this->metrics?->recordLatency('queue.dispatch.duration', self::elapsedMs($start));
        $this->metrics?->increment('queue.dispatched');
        $this->emit(static fn(WorkerEventHandler $events) => $events->onJobDispatched($envelope));

        return $envelope;
    }

    /**
     * Dispatch several jobs sharing one batch ID and the same options.
     *
     * Atomic only when the driver supports DriverCapability::AtomicBatch.
     *
     * @param list<Job> $jobs
     */
    public function dispatchBatch(array $jobs, ?DispatchOptions $options = null): DispatchedBatch
    {
        $now = $this->driver->clock->now();
        $queue = $options->queue ?? $this->defaultQueue;
        $batchId = $this->identifiers->next($now)->value;
        $context = $this->propagator?->capture() ?? [];
        $envelopes = [];

        foreach ($jobs as $job) {
            $envelopes[] = new JobEnvelope(
                job: $job,
                id: $this->identifiers->next($now),
                createdAt: $now,
                priority: $options->priority ?? $this->config->defaultPriority,
                maxRetries: $options->maxRetries ?? $this->config->defaultMaxRetries,
                delaySeconds: $options === null ? 0 : $options->delaySeconds,
                queueName: $queue,
                batchId: $batchId,
                context: $context,
            );
        }

        try {
            $this->driver->pushBatch($queue, $envelopes);
        } catch (\Throwable $throwable) {
            throw $throwable instanceof DriverFailureException
                ? $throwable
                : PushFailedException::onQueue($queue, $throwable);
        }

        $this->metrics?->increment('queue.batch_dispatched');
        $this->metrics?->gauge('queue.batch_size', count($envelopes));

        foreach ($envelopes as $envelope) {
            $this->emit(static fn(WorkerEventHandler $events) => $events->onJobDispatched($envelope));
        }

        return new DispatchedBatch(id: $batchId, queue: $queue, envelopes: $envelopes);
    }

    // ── Processing ───────────────────────────────────────────────────────

    /**
     * Pop and process a single job through the middleware pipeline.
     *
     * @return JobResult|null Null when no job is available (or the pop failed)
     */
    public function processNext(?string $queueName = null): ?JobResult
    {
        $queue = $queueName ?? $this->defaultQueue;
        $envelope = $this->tryPop($queue);

        if ($envelope === null) {
            return null;
        }

        return $this->processEnvelope($queue, $envelope);
    }

    /**
     * Pop the next envelope, returning null on driver failure.
     *
     * Driver-level errors (connection loss, transient backend faults) are
     * recorded and surfaced as "no work available", so long-running
     * workers back off and retry instead of crashing (ADR-006). Returns
     * the raw envelope for callers that manage their own processing
     * lifecycle (e.g. FiberQueueWorker spawning fibers).
     */
    public function tryPop(?string $queueName = null): ?JobEnvelope
    {
        $queue = $queueName ?? $this->defaultQueue;

        for ($attempt = 0; $attempt < self::MAX_POP_ATTEMPTS; ++$attempt) {
            try {
                return $this->driver->pop($queue);
            } catch (\Throwable $error) {
                $this->metrics?->increment('queue.driver.pop_error');
                if (!$error instanceof PopFailedException || !$error->getPrevious() instanceof MalformedPayloadException) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Execute an envelope through the middleware + handler chain.
     *
     * When its lease expires, a job can be delivered again while its first run
     * is still in progress here. If a middleware skips that redelivery, it goes
     * back to the queue: acknowledging it would remove the only record of a job
     * whose outcome is not known yet.
     */
    public function processEnvelope(string $queueName, JobEnvelope $envelope): JobResult
    {
        $id = $envelope->id->value;
        $redelivered = isset($this->running[$id]);
        $this->running[$id] = ($this->running[$id] ?? 0) + 1;

        try {
            return $this->run(queueName: $queueName, envelope: $envelope, redelivered: $redelivered);
        } finally {
            if (--$this->running[$id] === 0) {
                unset($this->running[$id]);
            }
        }
    }

    private function run(string $queueName, JobEnvelope $envelope, bool $redelivered): JobResult
    {
        $processing = $envelope
            ->withStatus(JobStatus::Processing)
            ->withAttemptIncremented();

        $start = (int) hrtime(true);

        try {
            try {
                $this->propagator?->restore($envelope->context);
            } catch (InvalidConfigurationException $invalid) {
                throw PermanentFailureException::ofJob($envelope->id->value, $invalid);
            }
            $handled = $this->executeMiddlewareChain($processing);
        } catch (\Throwable $throwable) {
            return $this->handleFailure(queueName: $queueName, envelope: $processing, throwable: $throwable, durationMs: self::elapsedMs($start));
        }

        $durationMs = self::elapsedMs($start);

        if ($redelivered && !$handled) {
            return $this->deferRedelivery(queueName: $queueName, envelope: $envelope, durationMs: $durationMs);
        }

        // Do not spend the remaining lease on a potentially slow collector.
        $ackError = null;
        try {
            $this->driver->acknowledge($queueName, $processing);
        } catch (\Throwable $error) {
            $ackError = $error;
        }

        $this->metrics?->increment('queue.job.handler_succeeded');
        $this->metrics?->recordLatency('queue.job.duration', $durationMs);
        if ($ackError !== null) {
            $this->metrics?->increment('queue.driver.ack_error');
            $this->metrics?->increment('queue.job.ack_uncertain');
            return JobResult::uncertain($durationMs, $ackError);
        }
        $this->metrics?->increment('queue.job.ack_confirmed');
        $this->metrics?->increment('queue.job.completed');
        $this->emit(static fn(WorkerEventHandler $events) => $events->onJobProcessed($processing, $durationMs));

        return JobResult::success($durationMs);
    }

    /**
     * Push a skipped redelivery back, with the attempts it arrived with. When
     * the push fails its lease stays, and the driver delivers it once more.
     */
    private function deferRedelivery(string $queueName, JobEnvelope $envelope, float $durationMs): JobResult
    {
        $delaySeconds = max(1, $this->backoffSeconds(max(1, $envelope->attempts)));

        try {
            $this->driver->push($queueName, $envelope->withDelay($delaySeconds));
            $this->metrics?->increment('queue.job.redelivery_deferred');
        } catch (\Throwable) {
            $this->metrics?->increment('queue.driver.push_error');
        }

        // The reservation that expired is the one of the run still in progress
        return JobResult::failure($durationMs, OperationFailedException::staleLease($queueName));
    }

    // ── Query ────────────────────────────────────────────────────────────

    /**
     * End a job's context scope: clear the ContextStorage, when one was given,
     * so nothing a job stored (trace, tenant, identity) reaches the next one.
     * Workers call it after every job; code that runs a job inline keeps the
     * job's context, since the request around it owns the scope.
     */
    public function clearContext(): void
    {
        $this->context?->clear();
    }

    public function status(?string $queueName = null): QueueStatus
    {
        return $this->driver->status($queueName ?? $this->defaultQueue);
    }

    /**
     * Progress of a batch from dispatchBatch(), or null when the store has no
     * record of it: never dispatched, or expired.
     */
    public function batch(string $batchId, ?string $queueName = null): ?BatchProgress
    {
        return $this->driver->batch($queueName ?? $this->defaultQueue, $batchId);
    }

    // ── Pipeline ─────────────────────────────────────────────────────────

    /** @return bool false when a middleware ended the job without running its handler */
    private function executeMiddlewareChain(JobEnvelope $envelope): bool
    {
        $handler = $this->resolveHandler($envelope->job);
        $handled = false;

        $chain = static function (JobEnvelope $env) use ($handler, &$handled): void {
            $handled = true;
            $handler->handle($env->job, $env);
        };

        foreach (array_reverse($this->middleware) as $middleware) {
            $next = $chain;
            $chain = static function (JobEnvelope $env) use ($middleware, $next): void {
                $middleware->process($env, $next);
            };
        }

        $chain($envelope);

        return $handled;
    }

    private function resolveHandler(Job $job): JobHandler
    {
        return $this->handlers[$job::class]
            ?? throw HandlerNotFoundException::forJobClass($job::class);
    }

    // ── Failure Handling ─────────────────────────────────────────────────

    private function handleFailure(
        string $queueName,
        JobEnvelope $envelope,
        \Throwable $throwable,
        float $durationMs,
    ): JobResult {
        $permanent = $throwable instanceof UnprocessableJobException;
        $failed = $envelope->withFailed(self::failureReason($throwable), $this->driver->clock->now());

        $this->metrics?->recordLatency('queue.job.duration', $durationMs);
        $this->metrics?->increment('queue.job.failed');
        $this->emit(static fn(WorkerEventHandler $events) => $events->onJobFailed($failed, $throwable));

        if ($permanent) {
            $this->metrics?->increment('queue.job.permanent_failure');
            $this->moveToDeadLetter($queueName, $failed);
        } elseif ($failed->canRetry()) {
            $this->scheduleRetry(queueName: $queueName, failed: $failed, throwable: $throwable);
        } else {
            $this->moveToDeadLetter($queueName, $failed);
        }

        return JobResult::failure($durationMs, $throwable);
    }

    /** The backoff's delay, or the failure's own when it is longer (ADR-018). */
    private function scheduleRetry(string $queueName, JobEnvelope $failed, \Throwable $throwable): void
    {
        $delaySeconds = max(
            $this->backoffSeconds($failed->attempts),
            Failure::of($throwable)->retryAfterSeconds ?? 0,
        );

        $retrying = $failed
            ->withStatus(JobStatus::Retrying)
            ->withDelay($delaySeconds);

        try {
            $this->driver->push($queueName, $retrying);
        } catch (\Throwable) {
            $this->metrics?->increment('queue.driver.push_error');
            $this->moveToDeadLetter($queueName, $failed);
            return;
        }

        $this->metrics?->increment('queue.job.retried');
        $this->emit(static fn(WorkerEventHandler $events) => $events->onJobRetried($retrying, $delaySeconds));
    }

    private function backoffSeconds(int $attempts): int
    {
        return (int) ceil($this->backoff->calculateDelay($attempts) / 1000);
    }

    private function moveToDeadLetter(string $queueName, JobEnvelope $envelope): void
    {
        $deadLetter = $envelope->withStatus(JobStatus::DeadLetter);

        try {
            $this->driver->fail(queueName: $queueName, envelope: $deadLetter, reason: $deadLetter->failReason ?? 'unknown');
        } catch (\Throwable) {
            $this->metrics?->increment('queue.driver.dead_letter_error');
            return;
        }

        $this->metrics?->increment('queue.job.dead_letter');
    }

    /**
     * Deliver a lifecycle callback; listener failures never reach the job.
     *
     * @param \Closure(WorkerEventHandler): void $callback
     */
    private function emit(\Closure $callback): void
    {
        if ($this->events === null) {
            return;
        }

        try {
            $callback($this->events);
        } catch (\Throwable) {
            $this->metrics?->increment('queue.events.listener_error');
        }
    }

    /**
     * Keep the root cause as the recorded reason for classified failures.
     */
    private static function failureReason(\Throwable $throwable): string
    {
        $cause = $throwable instanceof UnprocessableJobException
            ? $throwable->getPrevious()
            : null;

        return ($cause ?? $throwable)->getMessage();
    }

    private static function elapsedMs(int $start): float
    {
        return ((int) hrtime(true) - $start) / 1_000_000;
    }
}
