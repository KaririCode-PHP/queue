<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;

/**
 * The queue backend failed an operation: a push, a pop, an
 * acknowledgement, an inspection or one of its scripts. The cause, such as
 * a RedisException, is chained, so its text stays out of this message.
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Runtime failure
 * — the same operation may succeed once the backend recovers — built by
 * named constructors.
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     try {
 *         $queue->dispatch($job);
 *     } catch (DriverFailureException $e) {
 *         $e->getPrevious();   // what the backend reported
 *     }
 *
 * References: KaririCode Spec V4.3.3 §8.4, E-047; ADR-006; ADR-009;
 * ADR-012.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class DriverFailureException extends RuntimeException
{
    public static function pushFailed(string $queueName, \Throwable $previous): self
    {
        return new self(errorCode: QuCode::PushFailed, message: sprintf('Pushing a job to queue %s failed; the cause is chained.', self::quote($queueName)), previous: $previous);
    }

    public static function popFailed(string $queueName, \Throwable $previous): self
    {
        return new self(errorCode: QuCode::PopFailed, message: sprintf('Taking a job from queue %s failed; the cause is chained.', self::quote($queueName)), previous: $previous);
    }

    public static function acknowledgeFailed(string $jobId, \Throwable $previous): self
    {
        return new self(errorCode: QuCode::AcknowledgeFailed, message: sprintf('Acknowledging job %s failed; the cause is chained.', self::quote($jobId)), previous: $previous);
    }

    /**
     * @param string $operation the driver operation, named by this package
     */
    public static function operationFailed(string $operation, string $queueName, \Throwable $previous): self
    {
        return new self(errorCode: QuCode::OperationFailed, message: sprintf('The %s operation failed on queue %s; the cause is chained.', $operation, self::quote($queueName)), previous: $previous);
    }

    /**
     * @param string $operation the driver operation, named by this package
     * @param string $error     what the backend reported for the transaction
     */
    public static function transactionFailed(string $operation, string $queueName, string $error): self
    {
        return new self(QuCode::TransactionFailed, sprintf('Redis aborted the transaction of the %s operation on queue %s: %s.', $operation, self::quote($queueName), self::quote($error)));
    }

    /**
     * @param string $operation the driver operation, named by this package
     * @param string $error     what the backend reported for the script
     */
    public static function scriptFailed(string $operation, string $queueName, string $error): self
    {
        return new self(QuCode::ScriptFailed, sprintf('The script of the %s operation failed on queue %s: %s.', $operation, self::quote($queueName), self::quote($error)));
    }
}
