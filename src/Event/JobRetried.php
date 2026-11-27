<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job retried.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\JobRetried;
 *
 *     $listener = static function (JobRetried $event): void {
 *         error_log("{$event->jobId} runs again in {$event->delaySeconds} s (attempt {$event->attempt})");
 *     };
 *
 * @since 4.0.0
 */
final readonly class JobRetried
{
    public function __construct(
        public string $jobId,
        public int $attempt,
        public int $delaySeconds,
    ) {}
}
