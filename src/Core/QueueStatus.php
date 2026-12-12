<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

/**
 * Snapshot of a queue's current state.
 *
 * Preconditions: pending counts waiting and delayed jobs, processing the
 * jobs in flight, failed the dead letters; capturedAt is the driver's clock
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
 *     $status = $queue->status('billing');
 *     printf("%s: %d pending, %d failed at %s\n", $status->name, $status->pending, $status->failed, $status->capturedAt->format(DATE_ATOM));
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
