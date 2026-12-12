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
 * Preconditions: a status is set by JobQueue and the drivers as the job
 * moves; Completed and DeadLetter are terminal (isTerminal()).
 *
 * Thread-safety: enum cases are immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     use KaririCode\Queue\Enum\JobStatus;
 *
 *     foreach ($queue->driver->failed('billing') as $deadLetter) {
 *         assert($deadLetter->status === JobStatus::DeadLetter);
 *     }
 *
 * References: ADR-008 (Failure Classification and Timeout Semantics).
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/DeadLetterChannel.html
 *
 * @since 4.0.0
 *
 * @api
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
