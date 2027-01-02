<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Enum\DriverCapability;
use Psr\Clock\ClockInterface;

/**
 * MemoryDriver decorator that records calls and injects backend faults.
 */
final class FaultyDriver implements QueueDriver
{
    public int $popFailures = 0;
    public ?\Throwable $popError = null;
    public ?\Throwable $pushError = null;
    public bool $failAcknowledge = false;
    public bool $failDeadLetter = false;

    /** @var list<string> */
    public array $acknowledged = [];

    /** @var list<JobEnvelope> */
    public array $deadLettered = [];

    /** @var list<string> the reason given with each dead letter */
    public array $deadLetterReasons = [];

    public readonly MemoryDriver $inner;

    public function __construct(?MemoryDriver $inner = null)
    {
        $this->inner = $inner ?? new MemoryDriver();
    }

    public string $name {
        get => 'faulty';
    }

    public function supports(DriverCapability $capability): bool
    {
        return $this->inner->supports($capability);
    }

    public function push(string $queueName, JobEnvelope $envelope): void
    {
        if ($this->pushError !== null) {
            throw $this->pushError;
        }

        $this->inner->push($queueName, $envelope);
    }

    public function pushBatch(string $queueName, array $envelopes): void
    {
        foreach ($envelopes as $envelope) {
            $this->push($queueName, $envelope);
        }
    }

    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope
    {
        if ($this->popFailures > 0) {
            --$this->popFailures;

            throw $this->popError ?? new \RuntimeException('backend unavailable');
        }

        return $this->inner->pop($queueName, $timeoutSeconds);
    }

    public function acknowledge(string $queueName, JobEnvelope $envelope): void
    {
        if ($this->failAcknowledge) {
            throw new \RuntimeException('acknowledgement lost');
        }

        $this->acknowledged[] = $envelope->id->value;
        $this->inner->acknowledge($queueName, $envelope);
    }

    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void
    {
        if ($this->failDeadLetter) {
            throw new \RuntimeException('dead-letter store down');
        }

        $this->deadLettered[] = $envelope;
        $this->deadLetterReasons[] = $reason;
        $this->inner->fail($queueName, $envelope, $reason);
    }

    public function size(string $queueName): int
    {
        return $this->inner->size($queueName);
    }

    public function flush(string $queueName): int
    {
        return $this->inner->flush($queueName);
    }

    public ClockInterface $clock {
        get => $this->inner->clock;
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
