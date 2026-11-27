<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job failed.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\JobFailed;
 *
 *     $listener = static function (JobFailed $event): void {
 *         error_log("{$event->jobClass} {$event->jobId} failed on attempt {$event->attempt}: {$event->errorMessage}");
 *     };
 *
 * @since 4.0.0
 */
final readonly class JobFailed
{
    public function __construct(
        public string $jobId,
        public string $jobClass,
        public string $errorMessage,
        public int $attempt,
    ) {}
}
