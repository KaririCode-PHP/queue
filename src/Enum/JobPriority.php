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
 *     use KaririCode\Queue\Enum\JobPriority;
 *     use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 *     $queue->dispatch(new SendPasswordReset($email), new DispatchOptions(priority: JobPriority::High));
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
