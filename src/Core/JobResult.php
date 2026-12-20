<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

/**
 * Immutable result of job processing.
 *
 * Preconditions: success requires both handler success and a confirmed ACK; errorMessage
 * and exception then describe the failure, and durationMs covers the
 * middleware and the handler.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * References: ADR-006 (Worker Resilience to Driver Faults).
 *
 * Example:
 *
 *     $result = $queue->processNext('billing');
 *     if ($result !== null && !$result->success) {
 *         $logger->warning('job failed', ['ms' => $result->durationMs, 'error' => $result->errorMessage]);
 *     }
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/PollingConsumer.html
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class JobResult
{
    private function __construct(
        public bool $success,
        public float $durationMs,
        public ?string $errorMessage = null,
        public ?\Throwable $exception = null,
        public bool $handlerSucceeded = false,
        public string $ackStatus = 'not_attempted',
    ) {}

    public static function success(float $durationMs): self
    {
        return new self(success: true, durationMs: $durationMs, handlerSucceeded: true, ackStatus: 'ack_confirmed');
    }

    public static function uncertain(float $durationMs, \Throwable $exception): self
    {
        return new self(
            success: false,
            durationMs: $durationMs,
            errorMessage: $exception->getMessage(),
            exception: $exception,
            handlerSucceeded: true,
            ackStatus: 'ack_uncertain',
        );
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
