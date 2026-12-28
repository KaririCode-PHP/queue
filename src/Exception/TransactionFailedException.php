<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;

// ── Exception: TransactionFailedException ────────────────────────────
// A Redis transaction Redis aborted (code 4017).
// ─────────────────────────────────────────────────────────────────────

/**
 * Redis aborted the MULTI/EXEC transaction of a driver operation
 * (EXECABORT). What Redis reported is typed data, never part of the
 * message (E-047).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4017
 * (QuCode::TransactionFailed). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * DriverFailureException, so a catch of that name takes it with the other
 * failures of its block.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value a client supplied (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Exception\TransactionFailedException;
 *
 * // RedisDriver throws it when Redis aborts a MULTI/EXEC
 * try {
 *     throw TransactionFailedException::aborted('push', 'mail', 'EXECABORT');
 * } catch (TransactionFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->operation === 'push' && $refused->redisError === 'EXECABORT');
 * ```
 *
 * References: ADR-009; KaririCode Specification 4.8.1 §8.4; ADR-012,
 * ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class TransactionFailedException extends RuntimeException implements DriverFailureException
{
    /** The driver operation, by the name this package gives it. */
    public private(set) string $operation = '';

    /** The queue, by the name the application gave it. */
    public private(set) string $queueName = '';

    /** What Redis reported, as data only: a dependency's text never reaches the message (E-047). */
    public private(set) string $redisError = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::TransactionFailed, message: $message);
    }

    public static function aborted(string $operation, string $queueName, string $redisError): self
    {
        $failure = new self('Redis aborted the transaction of the ' . self::quote($operation) . ' operation on queue ' . self::quote($queueName) . '.');
        $failure->operation = $operation;
        $failure->queueName = $queueName;
        $failure->redisError = $redisError;

        return $failure;
    }

    /** Zero-based failing EXEC reply. Earlier writes may have committed. */
    public private(set) ?int $failedReply = null;

    public static function partial(string $operation, string $queueName, string $redisError, int $offset): self
    {
        $failure = new self('Redis reported an unsuccessful command in the transaction. Reconcile the queue before retrying.');
        $failure->operation = $operation;
        $failure->queueName = $queueName;
        $failure->redisError = $redisError;
        $failure->failedReply = $offset;
        return $failure;
    }
}
