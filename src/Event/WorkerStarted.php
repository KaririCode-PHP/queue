<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a worker started.
 *
 * Preconditions: built by EventDispatchBridge when a worker starts polling a
 * queue.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\WorkerStarted;
 *
 *     $listener = static function (WorkerStarted $event) use ($logger): void {
 *         $logger->info('worker started', ['worker' => $event->workerId, 'queue' => $event->queueName]);
 *     };
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-005
 * (Fiber-Native Workers for In-Process Concurrency).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class WorkerStarted
{
    public function __construct(
        public string $workerId,
        public string $queueName,
    ) {}
}
