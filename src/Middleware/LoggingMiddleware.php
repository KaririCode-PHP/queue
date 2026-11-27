<?php

declare(strict_types=1);

namespace KaririCode\Queue\Middleware;

use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;

/**
 * Structured logging middleware for job lifecycle events.
 *
 * Logs job start, completion (with duration), and failure
 * using a PSR-3-compatible callable. Falls back to error_log()
 * when no logger is configured.
 *
 * Side effects: writes a line when a job starts, finishes or fails, through
 * the given logger (error_log() by default).
 *
 * Example:
 *
 *     use KaririCode\Queue\Middleware\LoggingMiddleware;
 *
 *     $queue->addMiddleware(new LoggingMiddleware(static function (string $message, array $context) use ($logger): void {
 *         $logger->info($message, $context); // a PSR-3 logger instead of error_log()
 *     }));
 *
 * @since 4.0.0
 */
final class LoggingMiddleware implements JobMiddleware
{
    /** @var \Closure(string, array<string, mixed>): void */
    private readonly \Closure $logger;

    /**
     * @param (callable(string, array<string, mixed>): void)|null $logger
     */
    public function __construct(?callable $logger = null)
    {
        $this->logger = $logger === null
            ? static function (string $message, array $context): void {
                error_log("[Queue] {$message} " . json_encode($context));
            }
        : \Closure::fromCallable($logger);
    }

    #[\Override]
    public function process(JobEnvelope $envelope, callable $next): void
    {
        $context = [
            'job_id' => (string) $envelope->id,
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
