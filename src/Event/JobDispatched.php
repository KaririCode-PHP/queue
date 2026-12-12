<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Announced through PSR-14 when JobQueue has put a job on a queue.
 *
 * Preconditions: built by EventDispatchBridge from the envelope; jobId is
 * the RFC 9562 UUID of the job.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\JobDispatched;
 *
 *     // A PSR-14 listener, reached through EventDispatchBridge
 *     $listener = static function (JobDispatched $event) use ($logger): void {
 *         $logger->info('job queued', ['job' => $event->jobId, 'class' => $event->jobClass, 'queue' => $event->queueName]);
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
final readonly class JobDispatched
{
    public function __construct(
        public string $jobId,
        public string $jobClass,
        public string $queueName,
    ) {}
}
