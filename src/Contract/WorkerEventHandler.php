<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

use KaririCode\Queue\Core\JobEnvelope;

/**
 * Lifecycle observer for dispatching, processing and worker state.
 *
 * Per-job callbacks come from JobQueue, so they fire for every worker
 * type; worker callbacks come from QueueWorker. Delivery is fail-open: an
 * exception thrown by an implementation is counted as
 * queue.events.listener_error and never affects the job.
 *
 * EventDispatchBridge implements this contract on top of PSR-14.
 *
 * Preconditions: $durationMs is in milliseconds, $delaySeconds in seconds.
 * Callbacks run synchronously inside the worker, so keep them short and non-
 * blocking; an exception is caught and dropped (fail-open), so it can
 * neither fail a job nor be noticed.
 *
 * Thread-safety: one handler instance receives the events of every worker in
 * the process.
 *
 * Side effects: implementations publish or record each event; the queue
 * calls them fail-open, so a throwing handler never fails a job.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Event\JobDispatched;
 * use KaririCode\Queue\Integration\EventDispatchBridge;
 * use KaririCode\Queue\ValueObject\QueueTelemetry;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * // EventDispatchBridge is the shipped implementation: it forwards to PSR-14
 * $dispatcher = new class implements EventDispatcherInterface {
 *     public array $events = [];
 *     public function dispatch(object $event): object { return $this->events[] = $event; }
 * };
 * $telemetry = new QueueTelemetry(events: new EventDispatchBridge($dispatcher));
 * $queue = new JobQueue(new MemoryDriver(), telemetry: $telemetry);
 * $queue->dispatch(new SendInvoice(42));
 *
 * assert($dispatcher->events[0] instanceof JobDispatched);
 * ```
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-006
 * (Worker Resilience to Driver Faults).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
interface WorkerEventHandler
{
    public function onJobDispatched(JobEnvelope $envelope): void;

    public function onJobProcessed(JobEnvelope $envelope, float $durationMs): void;

    public function onJobFailed(JobEnvelope $envelope, \Throwable $exception): void;

    public function onJobRetried(JobEnvelope $envelope, int $delaySeconds): void;

    public function onWorkerStarted(string $workerId, string $queueName): void;

    public function onWorkerStopped(string $workerId): void;

    public function onQueueEmpty(string $queueName): void;
}
