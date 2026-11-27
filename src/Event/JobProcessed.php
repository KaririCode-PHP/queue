<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job processed.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\JobProcessed;
 *
 *     $listener = static function (JobProcessed $event) use ($histogram): void {
 *         $histogram->observe($event->durationMs, ['job' => $event->jobClass]);
 *     };
 *
 * @since 4.0.0
 */
final readonly class JobProcessed
{
    public function __construct(
        public string $jobId,
        public string $jobClass,
        public float $durationMs,
    ) {}
}
