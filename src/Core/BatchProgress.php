<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

use KaririCode\Queue\Exception\InconsistentBatchException;
use KaririCode\Queue\Exception\MalformedPayloadException;

/**
 * How far a dispatched batch has come: how many of its jobs completed, were
 * dead-lettered or were removed, and how many are still to run.
 *
 * The driver counts each job once, in the same atomic step that acknowledges
 * or dead-letters it, so a redelivered job is not counted twice. pending
 * covers waiting, delayed and in-flight jobs, including those waiting for a
 * retry; a job retried out of the dead-letter list is pending again.
 *
 * Preconditions: no count is negative and completed, failed and cancelled
 * together never exceed total; a driver that reports otherwise has lost
 * track of the batch, and the constructor throws MalformedPayloadException
 * (4016).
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
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $batch = $queue->dispatchBatch([new SendInvoice(42), new SendInvoice(43)]);
 * $queue->processNext();   // no handler is registered: this job is dead-lettered
 *
 * $progress = $queue->batch($batch->id, $batch->queue);
 *
 * assert($progress !== null && $progress->total === 2);
 * assert($progress->failed === 1 && $progress->pending === 1 && !$progress->finished);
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
final readonly class BatchProgress
{
    public int $pending;

    public bool $finished;

    public function __construct(
        public string $id,
        public int $total,
        public int $completed = 0,
        public int $failed = 0,
        public int $cancelled = 0,
    ) {
        $settled = $completed + $failed + $cancelled;
        if (min($total, $completed, $failed, $cancelled) < 0 || $settled > $total) {
            throw InconsistentBatchException::countsDoNotAddUp($id);
        }
        $this->pending = $total - $settled;
        $this->finished = $this->pending === 0;
    }
}
