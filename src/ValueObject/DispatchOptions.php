<?php

declare(strict_types=1);

namespace KaririCode\Queue\ValueObject;

use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Exception\JobException;

/**
 * Per-dispatch choices: target queue, priority, delay and retry budget.
 *
 * Fields left null fall back to QueueConfiguration (queue name, default
 * priority, default retry budget). The Parameter Object of
 * JobQueue::dispatch() (Spec V4.3.3 §5.1, §13).
 *
 * References: ADR-011 (Complexity Budgets and Parameter Objects).
 *
 * Example:
 *
 *     use KaririCode\Queue\Enum\JobPriority;
 *     use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 *     $queue->dispatch(new SendInvoice(42), new DispatchOptions(queue: 'billing', priority: JobPriority::High, delaySeconds: 60));
 *
 * @since 4.0.0
 */
final readonly class DispatchOptions
{
    public function __construct(
        public ?string $queue = null,
        public ?JobPriority $priority = null,
        public int $delaySeconds = 0,
        public ?int $maxRetries = null,
    ) {
        match (true) {
            $queue === '' => throw JobException::invalidOption('queue', 'must not be empty'),
            $delaySeconds < 0 => throw JobException::invalidOption('delaySeconds', 'must be >= 0'),
            $maxRetries !== null && $maxRetries < 0 => throw JobException::invalidOption('maxRetries', 'must be >= 0'),
            default => null,
        };
    }
}
