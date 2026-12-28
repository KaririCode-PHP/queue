<?php

declare(strict_types=1);

namespace KaririCode\Queue\Enum;

/**
 * Job execution priority levels.
 *
 * Higher numeric value = higher priority. Workers dequeue
 * high-priority jobs first. FIFO order within same priority
 * is preserved via insertion-order tiebreaker.
 *
 * Preconditions: drivers that support DriverCapability::Priority pop the
 * higher value first; a driver without it keeps arrival order.
 *
 * Thread-safety: enum cases are immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Enum\JobPriority;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42));
 * $queue->dispatch(new SendInvoice(43), new DispatchOptions(priority: JobPriority::High));
 *
 * assert($queue->tryPop()?->job->invoiceId === 43);
 * assert(JobPriority::High->value > JobPriority::Normal->value);
 * ```
 *
 * References: ADR-011 (Complexity Budgets and Parameter Objects).
 *
 * @see https://redis.io/docs/latest/develop/data-types/sorted-sets/
 *
 * @since 4.0.0
 *
 * @api
 */
enum JobPriority: int
{
    case Low = 10;
    case Normal = 50;
    case High = 80;
    case Critical = 100;
}
