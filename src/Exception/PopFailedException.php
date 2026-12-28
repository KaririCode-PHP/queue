<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;
use Throwable;

// ── Exception: PopFailedException ────────────────────────────────────
// A job the driver could not hand over (code 4011).
// ─────────────────────────────────────────────────────────────────────

/**
 * The driver could not take a job from a queue: the backend failed, or the
 * payload it held could not be decoded and went to quarantine. The cause
 * is chained.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4011
 * (QuCode::PopFailed). Its private constructor fixes the code; each named
 * constructor states one rule. It implements DriverFailureException, so a
 * catch of that name takes it with the other failures of its block.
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
 * use KaririCode\Queue\Exception\PopFailedException;
 * use KaririCode\Queue\Exception\QuCode;
 *
 * // A driver throws it when it cannot take the next job
 * try {
 *     throw PopFailedException::onQueue('mail', new RuntimeException('connection lost'));
 * } catch (PopFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->queueName === 'mail' && $refused->errorCode === QuCode::PopFailed);
 * ```
 *
 * References: ADR-009; ADR-010 (payload integrity); KaririCode
 * Specification 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class PopFailedException extends RuntimeException implements DriverFailureException
{
    /** The queue, by the name the application gave it. */
    public private(set) string $queueName = '';

    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: QuCode::PopFailed, message: $message, previous: $previous);
    }

    public static function onQueue(string $queueName, Throwable $previous): self
    {
        $failure = new self('Taking a job from queue ' . self::quote($queueName) . ' failed; the cause is chained.', $previous);
        $failure->queueName = $queueName;

        return $failure;
    }
}
