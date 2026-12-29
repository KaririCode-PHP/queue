<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\Queue\Contract\WorkerEventHandler;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Event\JobDispatched;
use KaririCode\Queue\Event\JobFailed;
use KaririCode\Queue\Event\JobProcessed;
use KaririCode\Queue\Event\JobRetried;
use KaririCode\Queue\Event\WorkerStarted;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Bridges worker events to PSR-14 EventDispatcher.
 *
 * Side effects: dispatches a PSR-14 event for each job callback and for a
 * worker start; the queue calls it fail-open, so a listener that throws
 * never fails a job.
 *
 * Preconditions: the dispatcher is the application's PSR-14 dispatcher; the
 * bridge maps each WorkerEventHandler callback to one event class of Event\
 * and ignores the callbacks it has none for.
 *
 * Thread-safety: holds only the dispatcher; it runs in the process of the
 * queue that calls it.
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Event\JobDispatched;
 * use KaririCode\Queue\Integration\EventDispatchBridge;
 * use KaririCode\Queue\Provider\QueueServiceProvider;
 * use KaririCode\Queue\ValueObject\QueueTelemetry;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $dispatcher = new class implements EventDispatcherInterface {
 *     public array $events = [];
 *     public function dispatch(object $event): object { return $this->events[] = $event; }
 * };
 * $telemetry = new QueueTelemetry(events: new EventDispatchBridge($dispatcher));
 * $queue = QueueServiceProvider::create(telemetry: $telemetry);
 * $queue->dispatch(new SendInvoice(42));
 *
 * assert($dispatcher->events[0] instanceof JobDispatched);
 * ```
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
final class EventDispatchBridge implements WorkerEventHandler
{
    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
    ) {}

    #[\Override]
    public function onJobProcessed(JobEnvelope $envelope, float $durationMs): void
    {
        $this->dispatcher->dispatch(new JobProcessed(
            jobId: $envelope->id->value,
            jobClass: $envelope->job::class,
            durationMs: $durationMs,
        ));
    }

    #[\Override]
    public function onJobFailed(JobEnvelope $envelope, \Throwable $exception): void
    {
        $this->dispatcher->dispatch(new JobFailed(
            jobId: $envelope->id->value,
            jobClass: $envelope->job::class,
            errorMessage: $exception->getMessage(),
            attempt: $envelope->attempts,
        ));
    }

    #[\Override]
    public function onJobDispatched(JobEnvelope $envelope): void
    {
        $this->dispatcher->dispatch(new JobDispatched(
            jobId: $envelope->id->value,
            jobClass: $envelope->job::class,
            queueName: $envelope->queueName ?? 'default',
        ));
    }

    #[\Override]
    public function onJobRetried(JobEnvelope $envelope, int $delaySeconds): void
    {
        $this->dispatcher->dispatch(new JobRetried(
            jobId: $envelope->id->value,
            attempt: $envelope->attempts,
            delaySeconds: $delaySeconds,
        ));
    }

    #[\Override]
    public function onWorkerStarted(string $workerId, string $queueName): void
    {
        $this->dispatcher->dispatch(new WorkerStarted(
            workerId: $workerId,
            queueName: $queueName,
        ));
    }

    #[\Override]
    public function onWorkerStopped(string $workerId): void {}

    #[\Override]
    public function onQueueEmpty(string $queueName): void {}
}
