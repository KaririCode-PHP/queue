<?php

declare(strict_types=1);

namespace KaririCode\Queue\Enum;

/**
 * Job lifecycle state machine.
 *
 * Transitions:
 *   Pending → Processing → Completed
 *                        → Failed → Retrying → Processing
 *                                 → DeadLetter (max retries exceeded)
 *
 * @since 4.0.0
 */
enum JobStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Retrying = 'retrying';

    /// Terminal — max retries exceeded, moved to DLQ.
    case DeadLetter = 'dead_letter';

    public function isTerminal(): bool
    {
        return $this === self::Completed || $this === self::DeadLetter;
    }

    public function allowsRetry(): bool
    {
        return $this === self::Failed;
    }
}
