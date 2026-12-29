<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

// ── Exception: UnprocessableJobException ─────────────────────────────
// A job the queue cannot process (codes 4020, 4023).
// ─────────────────────────────────────────────────────────────────────

/**
 * A job class without a handler, or a job that failed permanently. Both
 * are Configuration; RetryMiddleware lets them through unchanged, and the
 * job goes to the dead-letter queue.
 *
 * Implemented by the final failures HandlerNotFoundException (QU_4020),
 * PermanentFailureException (QU_4023). Since 6.0.0 it is an interface:
 * each failure is its own final class (ADR-019), and a catch of this name
 * keeps working.
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace.
 *
 * Thread-safety: an interface.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Exception\UnprocessableJobException;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42));   // no handler for this class
 *
 * $result = $queue->processNext();   // the failure comes back in the result, it is not thrown
 *
 * assert($result?->exception instanceof UnprocessableJobException);
 * assert($queue->status()->failed === 1);   // dead-lettered without a retry
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-005, ADR-008; ADR-012,
 * ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
interface UnprocessableJobException extends QueueException {}
