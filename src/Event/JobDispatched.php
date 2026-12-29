<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Announced through PSR-14 when JobQueue has put a job on a queue.
 *
 * Preconditions: built by EventDispatchBridge from the envelope; jobId is
 * the RFC 9562 UUID of the job.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Event\JobDispatched;
 * use KaririCode\Queue\Integration\EventDispatchBridge;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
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
 * $queue->dispatch(new SendInvoice(42), new DispatchOptions(queue: 'billing'));
 *
 * $event = $dispatcher->events[0];
 * assert($event instanceof JobDispatched);
 * assert($event->queueName === 'billing' && $event->jobClass === SendInvoice::class);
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
final readonly class JobDispatched
{
    public function __construct(
        public string $jobId,
        public string $jobClass,
        public string $queueName,
    ) {}
}
