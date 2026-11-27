<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a worker started.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\WorkerStarted;
 *
 *     $listener = static function (WorkerStarted $event): void {
 *         error_log("worker {$event->workerId} consuming {$event->queueName}");
 *     };
 *
 * @since 4.0.0
 */
final readonly class WorkerStarted
{
    public function __construct(
        public string $workerId,
        public string $queueName,
    ) {}
}
