<?php

declare(strict_types=1);

namespace KaririCode\Queue\ValueObject;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Queue\Contract\ContextPropagator;
use KaririCode\Queue\Contract\WorkerEventHandler;

/**
 * Where the queue reports: metrics and lifecycle callbacks.
 *
 * One Parameter Object shared by JobQueue and the three workers, so the
 * pair travels together instead of as two loose arguments (Spec V4.3.3 §13).
 * Both are optional, and reporting is fail-open.
 *
 * The propagator carries the dispatching context to where each job runs, and
 * the storage is cleared by workers after every job (ADR-016).
 *
 * Preconditions: every part is optional; the events and the propagator are
 * called fail-open.
 *
 * Thread-safety: immutable; the collaborators it holds are shared by the
 * queue and its workers.
 *
 * Side effects: none of its own.
 *
 * References: ADR-011 (Complexity Budgets and Parameter Objects), ADR-016
 * (Context Propagation Through the Envelope).
 *
 * Example:
 *
 * ```php
 * use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\ValueObject\QueueTelemetry;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $metrics = new InMemoryMetricsCollector();
 * $queue = new JobQueue(new MemoryDriver(), telemetry: new QueueTelemetry(metrics: $metrics));
 * $queue->dispatch(new SendInvoice(42));
 *
 * assert($metrics->snapshot()->counters['queue.dispatched'] === 1);
 * ```
 *
 * @see https://opentelemetry.io/docs/specs/otel/context/
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class QueueTelemetry
{
    public function __construct(
        public ?MetricsCollector $metrics = null,
        public ?WorkerEventHandler $events = null,
        public ?ContextPropagator $propagator = null,
        public ?ContextStorage $context = null,
    ) {}
}
