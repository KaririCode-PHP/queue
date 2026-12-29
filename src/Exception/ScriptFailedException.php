<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;

// ── Exception: ScriptFailedException ─────────────────────────────────
// A Redis script that ended with an error reply (code 4015).
// ─────────────────────────────────────────────────────────────────────

/**
 * The Lua script of a driver operation ended with an error reply. What
 * Redis reported is typed data, never part of the message, since a
 * dependency's text can carry anything (E-047).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4015
 * (QuCode::ScriptFailed). Its private constructor fixes the code; each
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
 * use KaririCode\Queue\Exception\ScriptFailedException;
 *
 * // RedisDriver throws it when a Lua script ends with an error reply
 * try {
 *     throw ScriptFailedException::errorReply('acknowledge', 'mail', 'OOM command');
 * } catch (ScriptFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->redisError === 'OOM command');
 * assert($refused->operation === 'acknowledge');
 * ```
 *
 * References: ADR-009; KaririCode Specification 4.8.1 §8.4; ADR-012,
 * ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class ScriptFailedException extends RuntimeException implements DriverFailureException
{
    /** The driver operation, by the name this package gives it. */
    public private(set) string $operation = '';

    /** The queue, by the name the application gave it. */
    public private(set) string $queueName = '';

    /** What Redis reported, as data only: a dependency's text never reaches the message (E-047). */
    public private(set) string $redisError = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::ScriptFailed, message: $message);
    }

    public static function errorReply(string $operation, string $queueName, string $redisError): self
    {
        $failure = new self('The script of the ' . self::quote($operation) . ' operation on queue ' . self::quote($queueName) . ' ended with an error reply.');
        $failure->operation = $operation;
        $failure->queueName = $queueName;
        $failure->redisError = $redisError;

        return $failure;
    }
}
