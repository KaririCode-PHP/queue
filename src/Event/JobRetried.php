<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job retried.
 *
 * Preconditions: built by EventDispatchBridge when JobQueue schedules
 * another attempt; delaySeconds is the backoff before it.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\JobRetried;
 *
 *     $listener = static function (JobRetried $event) use ($logger): void {
 *         $logger->info('job retried', ['job' => $event->jobId, 'in_seconds' => $event->delaySeconds, 'attempt' => $event->attempt]);
 *     };
 *
 * References: ADR-002 (Retry Backoff Delegated to AsyncPrimitives'
 * BackoffStrategy); ADR-003 (Optional Ecosystem Bridges via suggest).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class JobRetried
{
    public function __construct(
        public string $jobId,
        public int $attempt,
        public int $delaySeconds,
    ) {}
}
