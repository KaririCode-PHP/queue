<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Driver;

use KaririCode\AsyncPrimitives\Core\Clock\SystemClock;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Enum\DriverCapability;
use Psr\Clock\ClockInterface;

/**
 * Discard driver for testing — all jobs are silently dropped.
 *
 * Preconditions: push() accepts and discards, pop() always returns null and
 * pushCount counts what was accepted — for tests, or to switch dispatching
 * off.
 *
 * Thread-safety: a counter in process memory.
 *
 * Side effects: push() and pushBatch() raise pushCount; nothing is stored.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\NullDriver;
 * use KaririCode\Queue\Core\JobQueue;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $driver = new NullDriver();
 * (new JobQueue($driver))->dispatch(new SendInvoice(42));
 *
 * assert($driver->pushCount === 1);   // accepted, counted and discarded
 * assert($driver->pop('default') === null);
 * ```
 *
 * References: ADR-014 (Inspection and Batch Progress in the Driver).
 *
 * @see https://en.wikipedia.org/wiki/Null_object_pattern
 *
 * @since 4.0.0
 *
 * @api
 */
final class NullDriver implements QueueDriver
{
    public function __construct(
        public readonly ClockInterface $clock = new SystemClock(),
    ) {}

    public private(set) int $pushCount = 0;

    #[\Override]
    public function supports(DriverCapability $capability): bool
    {
        return false;
    }

    #[\Override]
    public function push(string $queueName, JobEnvelope $envelope): void
    {
        ++$this->pushCount;
    }

    #[\Override]
    public function pushBatch(string $queueName, array $envelopes): void
    {
        $this->pushCount += count($envelopes);
    }

    #[\Override]
    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope
    {
        return null;
    }

    #[\Override]
    public function acknowledge(string $queueName, JobEnvelope $envelope): void {}

    #[\Override]
    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void {}

    #[\Override]
    public function size(string $queueName): int
    {
        return 0;
    }

    #[\Override]
    public function flush(string $queueName): int
    {
        return 0;
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public string $name {
        get => 'null';
    }

    #[\Override]
    public function peek(string $queueName, int $limit = 50, int $offset = 0): array
    {
        return [];
    }

    #[\Override]
    public function find(string $queueName, string $jobId): ?JobEnvelope
    {
        return null;
    }

    #[\Override]
    public function remove(string $queueName, string $jobId): bool
    {
        return false;
    }

    #[\Override]
    public function move(string $jobId, string $fromQueue, string $toQueue): bool
    {
        return false;
    }

    #[\Override]
    public function failed(string $queueName, int $limit = 50): array
    {
        return [];
    }

    #[\Override]
    public function retryFailed(string $queueName, string $jobId): bool
    {
        return false;
    }

    #[\Override]
    public function status(string $queueName): QueueStatus
    {
        return new QueueStatus(name: $queueName, pending: 0, capturedAt: $this->clock->now());
    }

    #[\Override]
    public function batch(string $queueName, string $batchId): ?BatchProgress
    {
        return null;
    }
}
