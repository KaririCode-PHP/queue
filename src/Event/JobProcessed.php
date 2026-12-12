<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job processed.
 *
 * Preconditions: built by EventDispatchBridge when a job succeeded;
 * durationMs covers the middleware and the handler.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\JobProcessed;
 *
 *     $listener = static function (JobProcessed $event) use ($histogram): void {
 *         $histogram->observe($event->durationMs, ['job' => $event->jobClass]);
 *     };
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class JobProcessed
{
    public function __construct(
        public string $jobId,
        public string $jobClass,
        public float $durationMs,
    ) {}
}
