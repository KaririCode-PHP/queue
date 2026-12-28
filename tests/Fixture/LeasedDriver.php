<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Exception\OperationFailedException;
use Psr\Clock\ClockInterface;

/**
 * MemoryDriver with the leases of RedisDriver: each reservation carries a
 * receipt, an expired one is delivered again as a spent attempt, and only the
 * current receipt settles or requeues the job.
 */
final class LeasedDriver implements QueueDriver
{
    public const int LEASE_SECONDS = 60;

    public bool $failPush = false;

    /** @var array<string, array{queue: string, receipt: string, expiresAt: int, deliveries: int}> leases by job id */
    private array $leases = [];

    private int $receipts = 0;

    private readonly MemoryDriver $inner;

    public function __construct(ManualClock $clock)
    {
        $this->inner = new MemoryDriver($clock);
    }

    public string $name {
        get => 'leased';
    }

    public ClockInterface $clock {
        get => $this->inner->clock;
    }

    public function supports(DriverCapability $capability): bool
    {
        return $this->inner->supports($capability);
    }

    public function push(string $queueName, JobEnvelope $envelope): void
    {
        if ($this->failPush) {
            throw new \RuntimeException('backend unavailable');
        }
        if ($envelope->leaseReceipt !== null || isset($this->leases[$envelope->id->value])) {
            $this->assertOwner($queueName, $envelope);
        }

        unset($this->leases[$envelope->id->value]);
        $this->inner->push($queueName, $envelope->withLeaseReceipt(null));
    }

    public function pushBatch(string $queueName, array $envelopes): void
    {
        $this->inner->pushBatch($queueName, $envelopes);
    }

    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope
    {
        $this->reclaimExpired();
        $envelope = $this->inner->pop($queueName);
        if ($envelope === null) {
            return null;
        }

        $id = $envelope->id->value;
        $deliveries = ($this->leases[$id]['deliveries'] ?? 0) + 1;
        $receipt = 'receipt-' . ++$this->receipts;
        $this->leases[$id] = ['queue' => $queueName, 'receipt' => $receipt, 'expiresAt' => $this->now() + self::LEASE_SECONDS, 'deliveries' => $deliveries];

        for ($crashed = 1; $crashed < $deliveries; ++$crashed) {
            $envelope = $envelope->withAttemptIncremented();
        }

        return $envelope->withLeaseReceipt($receipt);
    }

    public function acknowledge(string $queueName, JobEnvelope $envelope): void
    {
        if ($this->settles($queueName, $envelope)) {
            $this->inner->acknowledge($queueName, $envelope);
        }
    }

    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void
    {
        if ($this->settles($queueName, $envelope)) {
            $this->inner->fail($queueName, $envelope, $reason);
        }
    }

    /** As SETTLE_SCRIPT: a missing record is already settled, a stale receipt is refused. */
    private function settles(string $queueName, JobEnvelope $envelope): bool
    {
        if ($this->inner->find($queueName, $envelope->id->value) === null) {
            return false;
        }
        $this->assertOwner($queueName, $envelope);
        unset($this->leases[$envelope->id->value]);

        return true;
    }

    private function assertOwner(string $queueName, JobEnvelope $envelope): void
    {
        $lease = $this->leases[$envelope->id->value] ?? null;
        if ($lease === null || $lease['receipt'] !== $envelope->leaseReceipt || $lease['expiresAt'] <= $this->now()) {
            throw OperationFailedException::staleLease($queueName);
        }
    }

    private function reclaimExpired(): void
    {
        foreach ($this->leases as $id => $lease) {
            $held = $lease['expiresAt'] <= $this->now() ? $this->inner->find($lease['queue'], $id) : null;
            if ($held !== null) {
                $this->inner->push($lease['queue'], $held);
            }
        }
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    public function size(string $queueName): int
    {
        return $this->inner->size($queueName);
    }

    public function flush(string $queueName): int
    {
        $this->leases = [];

        return $this->inner->flush($queueName);
    }

    #[\Override]
    public function peek(string $queueName, int $limit = 50, int $offset = 0): array
    {
        return $this->inner->peek($queueName, $limit, $offset);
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
        return $this->inner->move($jobId, $fromQueue, $toQueue);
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
