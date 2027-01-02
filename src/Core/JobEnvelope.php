<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;

/**
 * One dispatched job with what the queue must know to run it: identity, priority, attempts, delay and context.
 *
 * The envelope travels through the entire lifecycle: dispatch →
 * serialize → driver → deserialize → middleware → handler.
 * Immutability guarantees audit trail integrity (ARFA 1.3 P1).
 *
 * withX() methods return new instances — the original is never
 * mutated. This design prevents race conditions in concurrent
 * worker scenarios and enables safe middleware chaining.
 *
 * Preconditions: attempts counts the runs so far, the current one included
 * once JobQueue starts it; maxRetries counts the runs allowed after the
 * first; stamps hold what middleware reads (a 'timeout' in seconds, a
 * 'dedup_key'), and context holds the string headers of ADR-016.
 *
 * Thread-safety: immutable; withX() returns a new envelope.
 *
 * Side effects: none.
 *
 * References: ADR-004 (Middleware Pipeline over Stamp and Trait Patterns);
 * ADR-006 (Worker Resilience to Driver Faults); ADR-011 (Complexity Budgets
 * and Parameter Objects), ADR-016 (Context Propagation Through the
 * Envelope).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobIdentifier;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $now = new DateTimeImmutable('2026-03-01 12:00:00');
 * $envelope = new JobEnvelope(new SendInvoice(42), JobIdentifier::at($now), $now, maxRetries: 5);
 * $next = $envelope->withAttemptIncremented()->withStamp('tenant', 'shop');
 *
 * assert($envelope->attempts === 0 && $next->attempts === 1);   // the original is unchanged
 * assert($next->stamp('tenant') === 'shop' && !$envelope->hasStamp('tenant'));
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/EnvelopeWrapper.html
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class JobEnvelope
{
    public function __construct(
        public Job $job,
        public JobIdentifier $id,
        public \DateTimeImmutable $createdAt,
        public JobPriority $priority = JobPriority::Normal,
        public JobStatus $status = JobStatus::Pending,
        public int $attempts = 0,
        public int $maxRetries = 3,
        public int $delaySeconds = 0,
        public ?string $queueName = null,
        public ?string $batchId = null,
        public ?\DateTimeImmutable $processedAt = null,
        public ?\DateTimeImmutable $failedAt = null,
        public ?string $failReason = null,

        /** @var array<array-key, mixed> Custom stamps for middleware */
        public array $stamps = [],
        /** @var array<string, string> Headers that carry the dispatching context, such as the trace (ADR-016) */
        public array $context = [],
        /** Opaque delivery identity. Never persist this with the job. */
        public ?string $leaseReceipt = null,
    ) {}

    // ── Immutable Transformers ───────────────────────────────────────────

    public function withLeaseReceipt(?string $receipt): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $this->priority,
            status: $this->status,
            attempts: $this->attempts,
            maxRetries: $this->maxRetries,
            delaySeconds: $this->delaySeconds,
            queueName: $this->queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $this->processedAt,
            failedAt: $this->failedAt,
            failReason: $this->failReason,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $receipt,
        );
    }

    public function withStatus(JobStatus $status): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $this->priority,
            status: $status,
            attempts: $this->attempts,
            maxRetries: $this->maxRetries,
            delaySeconds: $this->delaySeconds,
            queueName: $this->queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $this->processedAt,
            failedAt: $this->failedAt,
            failReason: $this->failReason,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    /**
     * A copy ready to run again after dead-lettering: pending, with no
     * attempts, failure, delay or processing time recorded.
     */
    public function withFailureCleared(): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            createdAt: $this->createdAt,
            priority: $this->priority,
            status: JobStatus::Pending,
            maxRetries: $this->maxRetries,
            queueName: $this->queueName,
            batchId: $this->batchId,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    public function withAttemptIncremented(): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $this->priority,
            status: $this->status,
            attempts: $this->attempts + 1,
            maxRetries: $this->maxRetries,
            delaySeconds: $this->delaySeconds,
            queueName: $this->queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $this->processedAt,
            failedAt: $this->failedAt,
            failReason: $this->failReason,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    public function withProcessedAt(\DateTimeImmutable $at): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $this->priority,
            status: JobStatus::Completed,
            attempts: $this->attempts,
            maxRetries: $this->maxRetries,
            delaySeconds: $this->delaySeconds,
            queueName: $this->queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $at,
            failedAt: $this->failedAt,
            failReason: $this->failReason,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    public function withFailed(string $reason, \DateTimeImmutable $at): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $this->priority,
            status: JobStatus::Failed,
            attempts: $this->attempts,
            maxRetries: $this->maxRetries,
            delaySeconds: $this->delaySeconds,
            queueName: $this->queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $this->processedAt,
            failedAt: $at,
            failReason: $reason,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    public function withDelay(int $seconds): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $this->priority,
            status: $this->status,
            attempts: $this->attempts,
            maxRetries: $this->maxRetries,
            delaySeconds: $seconds,
            queueName: $this->queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $this->processedAt,
            failedAt: $this->failedAt,
            failReason: $this->failReason,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    public function withPriority(JobPriority $priority): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $priority,
            status: $this->status,
            attempts: $this->attempts,
            maxRetries: $this->maxRetries,
            delaySeconds: $this->delaySeconds,
            queueName: $this->queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $this->processedAt,
            failedAt: $this->failedAt,
            failReason: $this->failReason,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    public function withStamp(string $key, mixed $value): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $this->priority,
            status: $this->status,
            attempts: $this->attempts,
            maxRetries: $this->maxRetries,
            delaySeconds: $this->delaySeconds,
            queueName: $this->queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $this->processedAt,
            failedAt: $this->failedAt,
            failReason: $this->failReason,
            stamps: array_replace($this->stamps, [$key => $value]),
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    public function withQueue(string $queueName): self
    {
        return new self(
            job: $this->job,
            id: $this->id,
            priority: $this->priority,
            status: $this->status,
            attempts: $this->attempts,
            maxRetries: $this->maxRetries,
            delaySeconds: $this->delaySeconds,
            queueName: $queueName,
            batchId: $this->batchId,
            createdAt: $this->createdAt,
            processedAt: $this->processedAt,
            failedAt: $this->failedAt,
            failReason: $this->failReason,
            stamps: $this->stamps,
            context: $this->context,
            leaseReceipt: $this->leaseReceipt ?? null,
        );
    }

    // ── Query Methods ────────────────────────────────────────────────────

    public function canRetry(): bool
    {
        // attempts counts the failed run itself: maxRetries = 3 → 4 runs in total
        return $this->status->allowsRetry() && $this->attempts <= $this->maxRetries;
    }

    public function isDelayed(): bool
    {
        return $this->delaySeconds > 0;
    }

    public function hasStamp(string $key): bool
    {
        return array_key_exists($key, $this->stamps);
    }

    public function stamp(string $key, mixed $default = null): mixed
    {
        return $this->stamps[$key] ?? $default;
    }
}
