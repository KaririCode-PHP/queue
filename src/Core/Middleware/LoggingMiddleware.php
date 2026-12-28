<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Middleware;

use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;

/**
 * Structured logging middleware for job lifecycle events.
 *
 * Logs job start, completion (with duration), and failure
 * through the callable it is given; a PSR-3 logger fits behind one.
 *
 * Side effects: calls the logger when a job starts, finishes or fails.
 *
 * Preconditions: the logger takes a message and a context array, as PSR-3's
 * log methods do; the context holds the job ID, class, attempt and queue,
 * plus the duration and the failure's message when the job ends.
 *
 * Thread-safety: holds only the logger; one instance may serve every queue
 * of the process.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobHandler;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Middleware\LoggingMiddleware;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $log = [];
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->addMiddleware(new LoggingMiddleware(
 *     function (string $message, array $context) use (&$log): void { $log[] = $message; },
 * ));
 * $queue->registerHandler(SendInvoice::class, new class implements JobHandler {
 *     public function handle(Job $job, JobEnvelope $envelope): void {}
 * });
 * $queue->dispatch(new SendInvoice(42));
 * $queue->processNext();
 *
 * assert($log === ['Processing job', 'Job completed']);
 * ```
 *
 * References: ADR-004 (Middleware Pipeline over Stamp and Trait Patterns).
 *
 * @see https://www.php-fig.org/psr/psr-3/
 *
 * @since 4.0.0
 *
 * @api
 */
final class LoggingMiddleware implements JobMiddleware
{
    /** @var \Closure(string, array<string, mixed>): void */
    private readonly \Closure $logger;

    /**
     * @param callable(string, array<string, mixed>): void $logger receives the message and its context, as PSR-3's log methods do
     */
    public function __construct(callable $logger)
    {
        $this->logger = $logger(...);
    }

    #[\Override]
    public function process(JobEnvelope $envelope, callable $next): void
    {
        $context = [
            'job_id' => $envelope->id->value,
            'job_class' => $envelope->job::class,
            'attempt' => $envelope->attempts, // already counts this run
            'queue' => $envelope->queueName,
        ];

        ($this->logger)('Processing job', $context);

        $start = (int) hrtime(true);

        try {
            $next($envelope);

            $durationMs = ((int) hrtime(true) - $start) / 1_000_000;
            ($this->logger)('Job completed', [...$context, 'duration_ms' => round($durationMs, 2)]);
        } catch (\Throwable $throwable) {
            $durationMs = ((int) hrtime(true) - $start) / 1_000_000;

            ($this->logger)('Job failed', [
                ...$context,
                'duration_ms' => round($durationMs, 2),
                'error' => $throwable->getMessage(),
            ]);

            throw $throwable;
        }
    }
}
