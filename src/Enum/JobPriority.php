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
 * References: ADR-011 (Complexity Budgets and Parameter Objects).
 *
 * @since 4.0.0
 */
enum JobPriority: int
{
    case Low = 10;
    case Normal = 50;
    case High = 80;
    case Critical = 100;
}
