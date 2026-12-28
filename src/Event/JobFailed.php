<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job failed.
 *
 * Preconditions: built by EventDispatchBridge when an attempt fails; attempt
 * counts the runs so far, this one included, and errorMessage is the
 * failure's message as the job threw it.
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
 * use KaririCode\Queue\Event\JobFailed;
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
 * [, $event] = $dispatcher->events;   // after JobDispatched
 * assert($event instanceof JobFailed);
 * assert($event->attempt === 1 && $event->errorMessage === 'mail server unavailable');
 * ```
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-008
 * (Failure Classification and Timeout Semantics).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class JobFailed
{
    public function __construct(
        public string $jobId,
        public string $jobClass,
        public string $errorMessage,
        public int $attempt,
    ) {}
}
