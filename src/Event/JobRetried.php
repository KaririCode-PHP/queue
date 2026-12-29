<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job retried.
 *
 * Preconditions: built by EventDispatchBridge when JobQueue schedules
 * another attempt; delaySeconds is the backoff before it.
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
 * use KaririCode\Queue\Event\JobRetried;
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
 *     public function handle(Job $job, JobEnvelope $envelope): void
 *     {
 *         throw new RuntimeException('mail server unavailable');
 *     }
 * });
 * $queue->dispatch(new SendInvoice(42));
 * $queue->processNext();
 *
 * $event = $dispatcher->events[2];   // after JobDispatched and JobFailed
 * assert($event instanceof JobRetried);
 * assert($event->attempt === 1 && $event->delaySeconds > 0);
 * ```
 *
 * References: ADR-002 (Retry Backoff Delegated to AsyncPrimitives'
 * BackoffStrategy); ADR-003 (Optional Ecosystem Bridges via suggest).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class JobRetried
{
    public function __construct(
        public string $jobId,
        public int $attempt,
        public int $delaySeconds,
    ) {}
}
