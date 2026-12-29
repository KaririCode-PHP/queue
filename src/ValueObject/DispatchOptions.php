<?php

declare(strict_types=1);

namespace KaririCode\Queue\ValueObject;

use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Exception\InvalidDispatchOptionException;
use KaririCode\Queue\Exception\InvalidInputException;

/**
 * Per-dispatch choices: target queue, priority, delay and retry budget.
 *
 * Fields left null fall back to QueueConfiguration (queue name, default
 * priority, default retry budget). The Parameter Object of
 * JobQueue::dispatch() (Spec V4.3.3 §5.1, §13).
 *
 * Preconditions: a queue name, when given, is not empty; delaySeconds and
 * maxRetries are 0 or more; anything else throws InvalidInputException
 * (4025).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * References: ADR-011 (Complexity Budgets and Parameter Objects); ADR-012
 * (Exceptions, the QU Code Block 4000–4099 and the Service Provider).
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
 * $envelope = $queue->dispatch(new SendInvoice(42), new DispatchOptions(
 *     queue: 'billing',
 *     priority: JobPriority::High,
 *     delaySeconds: 60,
 * ));
 *
 * assert($envelope->queueName === 'billing' && $envelope->delaySeconds === 60);
 * assert($queue->tryPop('billing') === null);   // not due yet
 * ```
 *
 * @see https://refactoring.guru/introduce-parameter-object
 *
 * @since 4.0.0
 *
 * @api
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
            $queue === '' => throw InvalidDispatchOptionException::blank('queue'),
            $delaySeconds < 0 => throw InvalidDispatchOptionException::negative('delaySeconds'),
            $maxRetries !== null && $maxRetries < 0 => throw InvalidDispatchOptionException::negative('maxRetries'),
            default => null,
        };
    }
}
