<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\Contract\Resilience\RateLimiter;
use KaririCode\Queue\Contract\LeaseHeartbeat;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueMetrics;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Enum\DriverCapability;
use Psr\Clock\ClockInterface;

/**
 * Throttles job consumption through the Resilience\RateLimiter port.
 *
 * Decorates any QueueDriver so that pop() hands out a job only when the
 * rate limiter grants a token for that queue. A denied token surfaces as
 * "no job available": every worker type backs off through its normal
 * adaptive polling, and the throttled jobs stay in the backend untouched —
 * they never consume a retry attempt (ADR-007).
 *
 * Token semantics are strict (consume, then pop): the limit is never
 * exceeded, even with many workers sharing a distributed limiter. The
 * trade-off is that a poll on an empty queue still spends one token,
 * which only under-uses the budget while the queue is idle.
 *
 * Granularity is per queue (key "{prefix}{queueName}"). Limits per job
 * type or tenant are modelled as separate queues.
 *
 * Types against KaririCode\Contract\Resilience\RateLimiter (kariricode/contract
 * 2.10), implemented by kariricode/rate-limiter 4.0 — Spec V4.0 §13.1.
 *
 * Bridge: Queue → contract port (suggest dependency).
 *
 * Preconditions: only consumption is limited: pop() asks the limiter for
 * "{keyPrefix}{queue}" and, when denied, returns null as an empty queue
 * would, so the worker backs off; push() goes straight to the inner driver.
 *
 * Thread-safety: keeps no counters of its own; the limiter decides, across
 * processes when it uses a shared store.
 *
 * Side effects: consumes rate-limiter quota before delegating to the inner
 * driver, which then writes; a denied call writes nothing.
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-004
 * (Middleware Pipeline over Stamp and Trait Patterns).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Contract\Resilience\RateLimitDecision;
 * use KaririCode\Contract\Resilience\RateLimiter;
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Integration\RateLimitedDriver;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * // Any Resilience RateLimiter will do, such as one of kariricode/rate-limiter
 * $limiter = new class implements RateLimiter {
 *     private int $left = 1;
 *     public function attempt(string $key, int $cost = 1): RateLimitDecision
 *     {
 *         return $this->peek($key);
 *     }
 *     public function reset(string $key): void {}
 *     public function peek(string $key): RateLimitDecision
 *     {
 *         return new class ($this->left-- > 0) implements RateLimitDecision {
 *             public int $limit = 1, $remaining = 0, $retryAfter = 60, $resetAfter = 60;
 *             public function __construct(public bool $allowed) {}
 *         };
 *     }
 * };
 * $driver = new RateLimitedDriver(new MemoryDriver(), $limiter);
 * $queue = new JobQueue($driver);
 * $queue->dispatch(new SendInvoice(42));
 * $queue->dispatch(new SendInvoice(43));
 *
 * assert($driver->pop('default') !== null);
 * assert($driver->pop('default') === null && $driver->size('default') === 1);   // throttled
 * ```
 *
 * @see https://github.com/KaririCode-PHP/contract
 *
 * @since 4.0.0
 *
 * @api
 */
final class RateLimitedDriver implements QueueDriver, LeaseHeartbeat
{
    public function __construct(
        private readonly QueueDriver $inner,
        private readonly RateLimiter $limiter,
        private readonly string $keyPrefix = 'queue:',
        private readonly ?MetricsCollector $metrics = null,
    ) {}

    #[\Override]
    public function supports(DriverCapability $capability): bool
    {
        return $this->inner->supports($capability);
    }

    #[\Override]
    public function push(string $queueName, JobEnvelope $envelope): void
    {
        $this->inner->push($queueName, $envelope);
    }

    #[\Override]
    public function pushBatch(string $queueName, array $envelopes): void
    {
        $this->inner->pushBatch($queueName, $envelopes);
    }

    #[\Override]
    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope
    {
        $decision = $this->limiter->attempt($this->keyPrefix . $queueName);

        if (!$decision->allowed) {
            QueueMetrics::wrap($this->metrics)?->increment('queue.rate_limited');

            return null;
        }

        return $this->inner->pop($queueName, $timeoutSeconds);
    }

    #[\Override]
    public function heartbeat(string $queueName, JobEnvelope $envelope): void
    {
        if ($this->inner instanceof LeaseHeartbeat) {
            $this->inner->heartbeat($queueName, $envelope);
        }
    }

    #[\Override]
    public function acknowledge(string $queueName, JobEnvelope $envelope): void
    {
        $this->inner->acknowledge($queueName, $envelope);
    }

    #[\Override]
    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void
    {
        $this->inner->fail(queueName: $queueName, envelope: $envelope, reason: $reason);
    }

    #[\Override]
    public function size(string $queueName): int
    {
        return $this->inner->size($queueName);
    }

    #[\Override]
    public function flush(string $queueName): int
    {
        return $this->inner->flush($queueName);
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public string $name {
        get => $this->inner->name . '+rate-limited';
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public ClockInterface $clock {
        get => $this->inner->clock;
    }

    #[\Override]
    public function peek(string $queueName, int $limit = 50, int $offset = 0): array
    {
        return $this->inner->peek(queueName: $queueName, limit: $limit, offset: $offset);
    }

    #[\Override]
    public function find(string $queueName, string $jobId): ?JobEnvelope
    {
        return $this->inner->find($queueName, $jobId);
    }

    #[\Override]
    public function remove(string $queueName, string $jobId): bool
    {
        return $this->inner->remove($queueName, $jobId);
    }

    #[\Override]
    public function move(string $jobId, string $fromQueue, string $toQueue): bool
    {
        return $this->inner->move(jobId: $jobId, fromQueue: $fromQueue, toQueue: $toQueue);
    }

    #[\Override]
    public function failed(string $queueName, int $limit = 50): array
    {
        return $this->inner->failed($queueName, $limit);
    }

    #[\Override]
    public function retryFailed(string $queueName, string $jobId): bool
    {
        return $this->inner->retryFailed($queueName, $jobId);
    }

    #[\Override]
    public function status(string $queueName): QueueStatus
    {
        return $this->inner->status($queueName);
    }

    #[\Override]
    public function batch(string $queueName, string $batchId): ?BatchProgress
    {
        return $this->inner->batch($queueName, $batchId);
    }
}
