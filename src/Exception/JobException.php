<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

/**
 * Thrown when job processing fails.
 *
 * References: ADR-005 (Fiber-Native Workers for In-Process Concurrency);
 * ADR-008 (Failure Classification and Timeout Semantics); ADR-012 (Contract
 * Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
abstract class JobException extends QueueException
{
    /** Codes for failures that retrying cannot fix. */
    private const array PERMANENT_CODES = [4020, 4023];

    public static function handlerNotFound(string $jobClass): UnprocessableJobException
    {
        return new UnprocessableJobException(
            "No handler registered for job class '{$jobClass}'.",
            4020,
        );
    }

    public static function processingFailed(string $jobId, \Throwable $previous): JobFailedException
    {
        return new JobFailedException(
            "Job '{$jobId}' processing failed: {$previous->getMessage()}",
            4021,
            $previous,
        );
    }

    public static function maxRetriesExceeded(string $jobId, int $attempts): JobFailedException
    {
        return new JobFailedException(
            "Job '{$jobId}' exceeded max retries ({$attempts} attempts).",
            4022,
        );
    }

    public static function permanentFailure(string $jobId, \Throwable $cause): UnprocessableJobException
    {
        return new UnprocessableJobException(
            "Job '{$jobId}' failed permanently: {$cause->getMessage()}",
            4023,
            $cause,
        );
    }

    /**
     * Whether retrying cannot succeed: the failure was classified as
     * permanent, or no handler is registered for the job class.
     */
    public function isPermanent(): bool
    {
        return \in_array($this->getCode(), self::PERMANENT_CODES, true);
    }

    public static function invalidIdentifier(string $value): UnprocessableJobException
    {
        return new UnprocessableJobException("'{$value}' is not an RFC 9562 UUID.", 4024);
    }

    public static function invalidOption(string $field, string $rule): UnprocessableJobException
    {
        return new UnprocessableJobException("Invalid dispatch option: {$field} {$rule}.", 4025);
    }
}
