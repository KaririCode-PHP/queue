<?php

declare(strict_types=1);

namespace KaririCode\Queue\Event;

/**
 * Dispatched when a job failed.
 *
 * Preconditions: built by EventDispatchBridge when an attempt fails; attempt
 * counts the runs so far, this one included, and errorMessage is the
 * failure's message as the job threw it.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     use KaririCode\Queue\Event\JobFailed;
 *
 *     $listener = static function (JobFailed $event) use ($logger): void {
 *         $logger->warning('job failed', ['job' => $event->jobId, 'class' => $event->jobClass, 'attempt' => $event->attempt, 'error' => $event->errorMessage]);
 *     };
 *
 * References: ADR-003 (Optional Ecosystem Bridges via suggest); ADR-008
 * (Failure Classification and Timeout Semantics).
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @since 4.0.0
 *
 * @api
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
