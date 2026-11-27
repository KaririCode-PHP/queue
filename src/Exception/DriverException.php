<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

/**
 * Thrown when a queue driver operation fails (push, pop, ack).
 *
 * References: ADR-009 (At-Least-Once Delivery in RedisDriver); ADR-012
 * (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
abstract class DriverException extends QueueException
{
    public static function pushFailed(string $queueName, \Throwable $previous): DriverFailureException
    {
        return new DriverFailureException(
            "Failed to push job to queue '{$queueName}': {$previous->getMessage()}",
            4010,
            $previous,
        );
    }

    public static function popFailed(string $queueName, \Throwable $previous): DriverFailureException
    {
        return new DriverFailureException(
            "Failed to pop job from queue '{$queueName}': {$previous->getMessage()}",
            4011,
            $previous,
        );
    }

    public static function acknowledgeFailed(string $jobId, \Throwable $previous): DriverFailureException
    {
        return new DriverFailureException(
            "Failed to acknowledge job '{$jobId}': {$previous->getMessage()}",
            4012,
            $previous,
        );
    }

    public static function unsupportedCapability(string $capability, string $driverName): UnsupportedCapabilityException
    {
        return new UnsupportedCapabilityException(
            "Driver '{$driverName}' does not support capability '{$capability}'.",
            4013,
        );
    }

    public static function operationFailed(string $operation, string $queueName, \Throwable $previous): DriverFailureException
    {
        return new DriverFailureException("Driver operation '{$operation}' failed for queue '{$queueName}': {$previous->getMessage()}", 4014, $previous);
    }

    public static function scriptFailed(string $operation, string $queueName, string $error): DriverFailureException
    {
        return new DriverFailureException("Driver script for '{$operation}' failed on queue '{$queueName}': {$error}", 4015);
    }

    public static function inconsistentBatch(string $batchId): MalformedPayloadException
    {
        return new MalformedPayloadException("Batch '{$batchId}' has progress counts that do not add up.", 4016);
    }
}
