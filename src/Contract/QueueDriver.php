<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Enum\DriverCapability;
use Psr\Clock\ClockInterface;

/**
 * Backend-agnostic queue storage contract.
 *
 * Implementations handle the physical storage and retrieval
 * of job envelopes. Each driver declares its capabilities via
 * supports() so upper layers can adapt (ARFA 1.3 P4).
 *
 * Required atomicity guarantees:
 *   push()  — either fully enqueued or exception thrown
 *   pop()   — atomic dequeue + move to processing set
 *   acknowledge() — remove from processing (idempotent)
 *   fail()  — move to failed/DLQ (idempotent)
 *
 * Preconditions: acknowledge() and fail() apply to a job this driver handed
 * out through pop(), once each; a job neither acknowledged nor failed is
 * delivered again (at-least-once). pop() returns null when nothing is ready,
 * and $timeoutSeconds is a hint that drivers without
 * DriverCapability::BlockingPop ignore — check supports() before relying on
 * a capability.
 *
 * Thread-safety: implementations hold a connection or in-memory state: share
 * one driver among the fibers of a process, never between processes or
 * between coroutines that run with hooked I/O (Spec V4.3.3 §12).
 *
 * Side effects: push(), pushBatch(), acknowledge(), fail() and flush() write
 * to the backing store; pop() reserves a job — a lease where the driver has
 * one — so no other worker takes it; size() only reads.
 *
 * Batch progress: pushBatch() counts a batch's jobs, and acknowledge() and
 * fail() count each job once, as completed or failed, in the same atomic step
 * as the write; flush() does not touch batch progress.
 *
 * References: ADR-021 (queue:work and the recipe); ADR-002 (Retry Backoff Delegated to AsyncPrimitives'
 * BackoffStrategy); ADR-007 (Rate Limiting Delegated to
 * KaririCode\RateLimiter); ADR-013 (The Driver Owns the Clock), ADR-014
 * (Inspection and Batch Progress in the Driver).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Enum\DriverCapability;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $driver = new MemoryDriver();
 * $envelope = (new JobQueue($driver))->dispatch(new SendInvoice(42), new DispatchOptions('billing'));
 *
 * $reserved = $driver->pop('billing');   // nobody else gets it until acknowledge() or fail()
 * assert($reserved !== null && $reserved->id->equals($envelope->id));
 * $driver->acknowledge('billing', $reserved);
 *
 * assert($driver->size('billing') === 0);
 * assert($driver->supports(DriverCapability::AtomicBatch));
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/GuaranteedMessaging.html
 *
 * @since 4.0.0
 *
 * @api
 */
interface QueueDriver extends QueueInspector
{
    public string $name { get; }

    public function supports(DriverCapability $capability): bool;

    public function push(string $queueName, JobEnvelope $envelope): void;

    /**
     * @param list<JobEnvelope> $envelopes
     */
    public function pushBatch(string $queueName, array $envelopes): void;

    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope;

    public function acknowledge(string $queueName, JobEnvelope $envelope): void;

    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void;

    public function size(string $queueName): int;

    public function flush(string $queueName): int;

    /**
     * The store's notion of now: delays and leases are measured against it,
     * and JobQueue stamps envelopes and identifiers on the same timeline.
     */
    public ClockInterface $clock { get; }
}
