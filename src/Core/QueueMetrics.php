<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;

/**
 * Keep optional metric writes outside the queue's failure policy.
 *
 * Preconditions: the collector must bound its own I/O.
 * Thread-safety: immutable, with the same collector shared across fibers.
 * Side effects: writes to the collector. A failed sample is dropped without
 * invoking the failing collector again to report its own error.
 *
 * Example:
 *
 *     QueueMetrics::wrap($collector)?->increment('queue.dispatched');
 *
 * References: ADR-006 (Worker Resilience to Driver Faults).
 *
 * @see https://github.com/KaririCode-PHP/async-primitives
 * @internal
 */
final readonly class QueueMetrics
{
    private function __construct(private MetricsCollector $collector) {}

    public static function wrap(?MetricsCollector $collector): ?self
    {
        return $collector === null ? null : new self($collector);
    }

    public function increment(string $metric, int $delta = 1): void
    {
        try {
            $this->collector->increment($metric, $delta);
        } catch (\Throwable) {
            // A counter failure cannot change the delivery outcome.
        }
    }

    public function recordLatency(string $operation, float $durationMs): void
    {
        try {
            $this->collector->recordLatency($operation, $durationMs);
        } catch (\Throwable) {
            // A failed measurement must not trigger a retry.
        }
    }

    public function gauge(string $metric, int|float $value): void
    {
        try {
            $this->collector->gauge($metric, $value);
        } catch (\Throwable) {
            // Batch dispatch or worker shutdown has already completed.
        }
    }
}
