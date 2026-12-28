<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Middleware;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\AsyncPrimitives\Core\Clock\SystemClock;
use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueMetrics;
use Psr\Clock\ClockInterface;

/**
 * Skips jobs whose dedup key already completed within a TTL window.
 *
 * The key is the 'dedup_key' stamp when present (logical duplicates, e.g.
 * two dispatches of "send welcome e-mail to user 42"), otherwise the job
 * ID (at-least-once redelivery of the same job).
 *
 * Only successful executions are remembered: a failed attempt leaves no
 * trace, so the retry of the same job runs normally. A duplicate that
 * arrives while the original is still running (FiberQueueWorker) is also
 * skipped. Skipped jobs are acknowledged without running the handler and
 * counted as queue.job.deduplicated. One exception: when the lease of a
 * running job expires and the same job is delivered again, JobQueue pushes
 * the skipped delivery back, so a failure of the first run loses nothing.
 *
 * Scope: memory of a single worker process. Deduplication across several
 * worker processes needs a shared store and is not provided here.
 *
 * Preconditions: the key is the envelope's 'dedup_key' stamp, or its id when
 * there is none; $ttlSeconds is in seconds, and memory holds one entry per
 * successful key until its TTL passes. Add an instance to one JobQueue: a
 * second one cannot see that the first still runs the job.
 *
 * Thread-safety: the keys live in this process only: a duplicate delivered
 * to another worker process is not detected — rely on idempotent handlers or
 * a shared store for that.
 *
 * Side effects: remembers the keys of jobs that succeeded, in memory until
 * their TTL passes, and counts skipped duplicates in its metrics.
 *
 * References: ADR-004 (Middleware Pipeline over Stamp and Trait Patterns);
 * ADR-009 (At-Least-Once Delivery in RedisDriver); ADR-013 (The Driver Owns
 * the Clock).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobIdentifier;
 * use KaririCode\Queue\Core\Middleware\DeduplicationMiddleware;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $now = new DateTimeImmutable('2026-03-01 12:00:00');
 * $envelope = new JobEnvelope(new SendInvoice(42), JobIdentifier::at($now), $now);
 * $payment = $envelope->withStamp('dedup_key', 'invoice-42');
 *
 * $middleware = new DeduplicationMiddleware(ttlSeconds: 3600.0);
 * $runs = 0;
 * $handler = function (JobEnvelope $envelope) use (&$runs): void { ++$runs; };
 * $middleware->process($payment, $handler);
 * $middleware->process($payment, $handler);   // delivered again within the hour: skipped
 *
 * assert($runs === 1);
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/IdempotentReceiver.html
 *
 * @since 4.0.0
 *
 * @api
 */
final class DeduplicationMiddleware implements JobMiddleware
{
    /** @var array<string, float> key => completion time, in chronological order */
    private array $completed = [];

    /** @var array<string, true> */
    private array $inFlight = [];

    public function __construct(
        private readonly float $ttlSeconds = 300.0,
        private readonly ?MetricsCollector $metrics = null,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    #[\Override]
    public function process(JobEnvelope $envelope, callable $next): void
    {
        /** @var mixed $stamp a stamp holds any value the dispatcher set */
        $stamp = $envelope->stamp('dedup_key');
        $key = \is_string($stamp) && $stamp !== '' ? $stamp : $envelope->id->value;
        $this->prune($this->seconds());

        if (isset($this->inFlight[$key]) || isset($this->completed[$key])) {
            QueueMetrics::wrap($this->metrics)?->increment('queue.job.deduplicated');

            return;
        }

        $this->inFlight[$key] = true;

        try {
            $next($envelope);
        } finally {
            unset($this->inFlight[$key]);
        }

        // Reached only on success; re-insert to keep chronological order
        unset($this->completed[$key]);
        $this->completed[$key] = $this->seconds();
    }

    private function prune(float $now): void
    {
        foreach ($this->completed as $key => $completedAt) {
            if ($now - $completedAt < $this->ttlSeconds) {
                return;
            }

            unset($this->completed[$key]);
        }
    }

    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
