<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a worker started.
 *
 * Preconditions: built by EventDispatchBridge when a worker starts polling a
 * queue.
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
 * use KaririCode\Queue\Core\Worker\QueueWorker;
 * use KaririCode\Queue\Event\WorkerStarted;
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
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42));
 * $worker = new QueueWorker($queue, telemetry: $telemetry);
 * $worker->run(maxJobs: 1);
 *
 * $event = $dispatcher->events[0];
 * assert($event instanceof WorkerStarted);
 * assert($event->workerId === $worker->workerId && $event->queueName === 'default');
 * ```
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-005
 * (Fiber-Native Workers for In-Process Concurrency).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class WorkerStarted
{
    public function __construct(
        public string $workerId,
        public string $queueName,
    ) {}
}
