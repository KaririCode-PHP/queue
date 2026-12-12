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
 *     $batch = $queue->dispatchBatch($jobs);
 *     $progress = $queue->batch($batch->id, $batch->queue);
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
