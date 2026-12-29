<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

/**
 * What dispatchBatch() put on the queue: the batch ID to follow its progress
 * with, the queue it went to and the envelopes it created.
 *
 * Preconditions: built by JobQueue::dispatchBatch(); every envelope carries
 * the batch ID and the queue.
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
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $batch = $queue->dispatchBatch(
 *     [new SendInvoice(42), new SendInvoice(43)],
 *     new DispatchOptions(queue: 'billing'),
 * );
 *
 * assert($batch->queue === 'billing' && count($batch->envelopes) === 2);
 * assert($queue->batch($batch->id, $batch->queue)?->total === 2);
 * ```
 *
 * References: ADR-014 (Inspection and Batch Progress in the Driver).
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/Aggregator.html
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class DispatchedBatch
{
    /**
     * @param list<JobEnvelope> $envelopes
     */
    public function __construct(
        public string $id,
        public string $queue,
        public array $envelopes,
    ) {}
}
