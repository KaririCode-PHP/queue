<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

/**
 * Snapshot of a queue's current state.
 *
 * Preconditions: pending counts waiting and delayed jobs, processing the
 * jobs in flight, failed the dead letters and the refused payloads; capturedAt is the driver's clock
 * when it counted, and the counts may have moved since.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * References: ADR-011 (Complexity Budgets and Parameter Objects).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42), new DispatchOptions(queue: 'billing'));
 *
 * $status = $queue->status('billing');
 *
 * assert($status->pending === 1 && $status->total === 1 && !$status->isEmpty());
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/MessageStore.html
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class QueueStatus
{
    public int $total;

    public function __construct(
        public string $name,
        public int $pending,
        public \DateTimeImmutable $capturedAt,
        public int $processing = 0,
        public int $failed = 0,
    ) {
        $this->total = $this->pending + $this->processing + $this->failed;
    }

    public function isEmpty(): bool
    {
        return $this->pending === 0;
    }
}
