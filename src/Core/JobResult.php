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
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Exception\HandlerNotFoundException;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $queue->dispatch(new SendInvoice(42));   // nobody registered a handler
 *
 * $result = $queue->processNext();   // a failing job is reported here, not thrown
 *
 * assert($result !== null && !$result->success);
 * assert($result->exception instanceof HandlerNotFoundException && !$result->handlerSucceeded);
 * ```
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
