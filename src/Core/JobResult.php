<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

/**
 * Immutable result of job processing.
 *
 * References: ADR-006 (Worker Resilience to Driver Faults).
 *
 * Example:
 *
 *     $result = $queue->processNext('billing');
 *     if ($result !== null && !$result->success) {
 *         error_log("job failed after {$result->durationMs} ms: {$result->errorMessage}");
 *     }
 *
 * @since 4.0.0
 */
final readonly class JobResult
{
    private function __construct(
        public bool $success,
        public float $durationMs,
        public ?string $errorMessage = null,
        public ?\Throwable $exception = null,
    ) {}

    public static function success(float $durationMs): self
    {
        return new self(success: true, durationMs: $durationMs);
    }

    public static function failure(float $durationMs, \Throwable $exception): self
    {
        return new self(
            success: false,
            durationMs: $durationMs,
            errorMessage: $exception->getMessage(),
            exception: $exception,
        );
    }
}
