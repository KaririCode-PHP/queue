<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job dispatched.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\JobDispatched;
 *
 *     // A PSR-14 listener, reached through EventDispatchBridge
 *     $listener = static function (JobDispatched $event): void {
 *         error_log("{$event->jobClass} {$event->jobId} queued on {$event->queueName}");
 *     };
 *
 * @since 4.0.0
 */
final readonly class JobDispatched
{
    public function __construct(
        public string $jobId,
        public string $jobClass,
        public string $queueName,
    ) {}
}
