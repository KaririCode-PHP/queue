<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job processed.
 *
 * Preconditions: built by EventDispatchBridge when a job succeeded;
 * durationMs covers the middleware and the handler.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Event\JobProcessed;
 * use KaririCode\Queue\Integration\EventDispatchBridge;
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
 * $queue = new JobQueue(new MemoryDriver(), telemetry: $telemetry);
 * $queue->registerHandler(SendInvoice::class, new class implements JobHandler {
 *     public function handle(Job $job, JobEnvelope $envelope): void {}
 * });
 * $queue->dispatch(new SendInvoice(42));
 * $queue->processNext();
 *
 * $event = $dispatcher->events[1];
 * assert($event instanceof JobProcessed && $event->durationMs >= 0.0);
 * ```
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class JobProcessed
{
    public function __construct(
        public string $jobId,
        public string $jobClass,
        public float $durationMs,
    ) {}
}
