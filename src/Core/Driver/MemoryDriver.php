<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Driver;

use KaririCode\AsyncPrimitives\Core\Clock\SystemClock;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use Psr\Clock\ClockInterface;

/**
 * In-process driver for tests and single-process tools.
 *
 * Order: higher priority first, then enqueue order. A retry is a new
 * enqueue, so it goes behind the jobs already waiting at its priority.
 * Delays are measured from push time with millisecond precision.
 *
 * pop() scans the queue (O(n)); the state lives in this object only and is
 * lost when the process exits.
 *
 * Preconditions: pop() never blocks — $timeoutSeconds is ignored (no
 * BlockingPop); delays are measured with the injected clock, so a test can
 * move time forward instead of sleeping.
 *
 * Thread-safety: plain process memory: share it among the fibers of one
 * process; other processes do not see it.
 *
 * Side effects: keeps jobs in this process's memory; nothing survives the
 * process or is shared with another one.
 *
 * References: ADR-021 (queue:work and the recipe); ADR-003 (Optional Ecosystem Bridges via suggest); ADR-013 (The
 * Driver Owns the Clock).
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
 * $driver = new MemoryDriver();   // nothing is shared between processes or kept after exit
 * $queue = new JobQueue($driver);
 * $queue->dispatch(new SendInvoice(42), new DispatchOptions(priority: JobPriority::Low));
 * $queue->dispatch(new SendInvoice(43), new DispatchOptions(priority: JobPriority::Critical));
 *
 * assert($driver->size('default') === 2);
 * assert($driver->pop('default')?->job->invoiceId === 43);
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/PointToPointChannel.html
 *
 * @since 4.0.0
 *
 * @api
 */
final class MemoryDriver implements QueueDriver
{
    public function __construct(
        public readonly ClockInterface $clock = new SystemClock(),
    ) {}

    /** @var array<string, array<string, array{envelope: JobEnvelope, priority: int, sequence: int, availableAtMs: int}>> */
    private array $pending = [];

    /** @var array<string, array<string, JobEnvelope>> */
    private array $processing = [];

    /** @var array<string, list<JobEnvelope>> */
    private array $failed = [];

    /** @var array<string, array<string, array{total: int, completed: int, failed: int, cancelled: int}>> */
    private array $batches = [];

    private int $sequence = 0;

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public string $name {
        get => 'memory';
    }

    #[\Override]
    public function supports(DriverCapability $capability): bool
    {
        return match ($capability) {
            DriverCapability::Priority,
            DriverCapability::DelayedDispatch,
            DriverCapability::AtomicBatch,
            DriverCapability::DeadLetterQueue,
            DriverCapability::Acknowledgment => true,
            DriverCapability::BlockingPop => false,
        };
    }

    // ── Producing ────────────────────────────────────────────────────────

    #[\Override]
    public function push(string $queueName, JobEnvelope $envelope): void
    {
        $jobId = $envelope->id->value;
        unset($this->processing[$queueName][$jobId]);
        $this->pending[$queueName][$jobId] = [
            'envelope' => $envelope,
            'priority' => $envelope->priority->value,
            'sequence' => ++$this->sequence,
            'availableAtMs' => $envelope->isDelayed() ? $this->nowMs() + $envelope->delaySeconds * 1000 : 0,
        ];
    }

    #[\Override]
    public function pushBatch(string $queueName, array $envelopes): void
    {
        foreach ($envelopes as $envelope) {
            $this->push($queueName, $envelope);
            if ($envelope->batchId !== null) {
                $this->tally(queueName: $queueName, batchId: $envelope->batchId, field: 'total');
            }
        }
    }

    // ── Consuming ────────────────────────────────────────────────────────

    #[\Override]
    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope
    {
        $selected = $this->waiting($queueName)[0] ?? null;
        if ($selected === null) {
            return null;
        }
        $jobId = $selected->id->value;
        unset($this->pending[$queueName][$jobId]);
        $this->processing[$queueName][$jobId] = $selected;

        return $selected;
    }

    #[\Override]
    public function acknowledge(string $queueName, JobEnvelope $envelope): void
    {
        $this->settle(queueName: $queueName, envelope: $envelope, outcome: 'completed');
    }

    #[\Override]
    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void
    {
        $this->settle(queueName: $queueName, envelope: $envelope, outcome: 'failed');
        $this->failed[$queueName][] = $envelope->status === JobStatus::DeadLetter
            ? $envelope
            : $envelope->withFailed($envelope->failReason ?? $reason, $this->clock->now())->withStatus(JobStatus::DeadLetter);
    }

    #[\Override]
    public function size(string $queueName): int
    {
        return \count($this->pending[$queueName] ?? []);
    }

    #[\Override]
    public function flush(string $queueName): int
    {
        $count = $this->size($queueName);
        $this->pending[$queueName] = [];
        $this->processing[$queueName] = [];

        return $count;
    }

    // ── Inspection ───────────────────────────────────────────────────────

    #[\Override]
    public function peek(string $queueName, int $limit = 50, int $offset = 0): array
    {
        self::assertPage($limit, $offset);

        return \array_slice($this->waiting($queueName), $offset, $limit);
    }

    #[\Override]
    public function find(string $queueName, string $jobId): ?JobEnvelope
    {
        return $this->pending[$queueName][$jobId]['envelope'] ?? $this->processing[$queueName][$jobId] ?? null;
    }

    #[\Override]
    public function remove(string $queueName, string $jobId): bool
    {
        $entry = $this->pending[$queueName][$jobId] ?? null;
        if ($entry === null) {
            return false;
        }
        unset($this->pending[$queueName][$jobId]);
        if ($entry['envelope']->batchId !== null) {
            $this->tally(queueName: $queueName, batchId: $entry['envelope']->batchId, field: 'cancelled');
        }

        return true;
    }

    #[\Override]
    public function move(string $jobId, string $fromQueue, string $toQueue): bool
    {
        $entry = $this->pending[$fromQueue][$jobId] ?? null;
        if ($entry === null || $entry['envelope']->batchId !== null) {
            return false;
        }
        unset($this->pending[$fromQueue][$jobId]);
        $entry['envelope'] = $entry['envelope']->withQueue($toQueue);
        $this->pending[$toQueue][$jobId] = $entry;

        return true;
    }

    #[\Override]
    public function failed(string $queueName, int $limit = 50): array
    {
        self::assertPage($limit, 0);

        return \array_slice(array_reverse($this->failed[$queueName] ?? []), 0, $limit);
    }

    #[\Override]
    public function retryFailed(string $queueName, string $jobId): bool
    {
        foreach ($this->failed[$queueName] ?? [] as $index => $deadLetter) {
            if ($deadLetter->id->value !== $jobId) {
                continue;
            }
            array_splice($this->failed[$queueName], $index, 1);
            $this->push($queueName, $deadLetter->withFailureCleared());
            if ($deadLetter->batchId !== null) {
                $this->tally(queueName: $queueName, batchId: $deadLetter->batchId, field: 'failed', by: -1);
            }

            return true;
        }

        return false;
    }

    #[\Override]
    public function status(string $queueName): QueueStatus
    {
        return new QueueStatus(
            name: $queueName,
            pending: $this->size($queueName),
            capturedAt: $this->clock->now(),
            processing: \count($this->processing[$queueName] ?? []),
            failed: \count($this->failed[$queueName] ?? []),
        );
    }

    #[\Override]
    public function batch(string $queueName, string $batchId): ?BatchProgress
    {
        $counts = $this->batches[$queueName][$batchId] ?? null;

        return $counts === null ? null : new BatchProgress($batchId, ...$counts);
    }

    // ── Internal ─────────────────────────────────────────────────────────

    /**
     * Available jobs in pop order: highest priority first, then first in.
     *
     * @return list<JobEnvelope>
     */
    private function waiting(string $queueName): array
    {
        $now = $this->nowMs();
        $available = array_filter($this->pending[$queueName] ?? [], static fn(array $entry): bool => $entry['availableAtMs'] <= $now);
        usort($available, static fn(array $a, array $b): int => [$b['priority'], $a['sequence']] <=> [$a['priority'], $b['sequence']]);

        return array_map(static fn(array $entry): JobEnvelope => $entry['envelope'], $available);
    }

    /**
     * A job is counted into its batch only when this call is the one that settles it.
     *
     * @param 'completed'|'failed' $outcome
     */
    private function settle(string $queueName, JobEnvelope $envelope, string $outcome): void
    {
        $jobId = $envelope->id->value;
        $held = isset($this->processing[$queueName][$jobId]);
        unset($this->processing[$queueName][$jobId]);
        if ($held && $envelope->batchId !== null) {
            $this->tally(queueName: $queueName, batchId: $envelope->batchId, field: $outcome);
        }
    }

    /**
     * @param 'total'|'completed'|'failed'|'cancelled' $field
     */
    private function tally(string $queueName, string $batchId, string $field, int $by = 1): void
    {
        $this->batches[$queueName][$batchId] ??= ['total' => 0, 'completed' => 0, 'failed' => 0, 'cancelled' => 0];
        $this->batches[$queueName][$batchId][$field] += $by;
    }

    private static function assertPage(int $limit, int $offset): void
    {
        if ($limit < 1) {
            throw InvalidConfigurationException::belowOne('limit');
        }
        if ($offset < 0) {
            throw InvalidConfigurationException::negative('offset');
        }
    }

    private function nowMs(): int
    {
        // Integer arithmetic: going through a float can lose the last millisecond
        $now = $this->clock->now();

        return (int) $now->format('U') * 1000 + (int) $now->format('v');
    }
}
