<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;
use Throwable;

// ── Exception: OperationFailedException ──────────────────────────────
// A driver operation the backend failed (code 4014).
// ─────────────────────────────────────────────────────────────────────

/**
 * An operation of the driver other than push, pop and acknowledge (an
 * inspection, a move, a retry of failed jobs, a batch) failed in the
 * backend. The operation and the queue are named; the cause is chained.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4014
 * (QuCode::OperationFailed). Its private constructor fixes the code; each
 * named constructor states one rule. It implements DriverFailureException,
 * so a catch of that name takes it with the other failures of its block.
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
 * use KaririCode\Queue\Exception\OperationFailedException;
 *
 * // A driver throws it when its backend fails an inspection, a move or a batch read
 * try {
 *     throw OperationFailedException::onQueue('peek', 'mail', new RuntimeException('gone'));
 * } catch (OperationFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->operation === 'peek' && $refused->queueName === 'mail');
 * ```
 *
 * References: ADR-009; ADR-014; KaririCode Specification 4.8.1 §8.4;
 * ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class OperationFailedException extends RuntimeException implements DriverFailureException
{
    /** The driver operation, by the name this package gives it. */
    public private(set) string $operation = '';

    /** The queue, by the name the application gave it. */
    public private(set) string $queueName = '';

    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: QuCode::OperationFailed, message: $message, previous: $previous);
    }

    public static function onQueue(string $operation, string $queueName, Throwable $previous): self
    {
        $failure = new self('The ' . self::quote($operation) . ' operation failed on queue ' . self::quote($queueName) . '; the cause is chained.', $previous);
        $failure->operation = $operation;
        $failure->queueName = $queueName;

        return $failure;
    }

    public private(set) ?string $reason = null;

    public static function staleLease(string $queueName): self
    {
        $failure = new self('The delivery no longer owns an unexpired reservation.');
        $failure->operation = 'lease';
        $failure->queueName = $queueName;
        $failure->reason = 'STALE_LEASE';
        return $failure;
    }
}
