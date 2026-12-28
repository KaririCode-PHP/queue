<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ValidationException;

// ── Exception: InvalidIdentifierException ────────────────────────────
// A job identifier that is not a UUID (code 4024).
// ─────────────────────────────────────────────────────────────────────

/**
 * A job identifier given to the queue is not an RFC 9562 UUID. It can come
 * from a request, such as a job looked up by its identifier, so the caller
 * fixes it; the text is typed data and never part of the message (E-047).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Validation failure, code QU_4024
 * (QuCode::InvalidIdentifier). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * InvalidInputException, so a catch of that name takes it with the other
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
 * use KaririCode\Queue\Core\JobIdentifier;
 * use KaririCode\Queue\Exception\InvalidIdentifierException;
 *
 * try {
 *     new JobIdentifier('42');   // such as an id taken from a URL
 * } catch (InvalidIdentifierException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->value === '42');
 * ```
 *
 * References: RFC 9562; ADR-015 (monotonic identifiers); KaririCode
 * Specification 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class InvalidIdentifierException extends ValidationException implements InvalidInputException
{
    /** The rejected text, as given; never in the message (E-047). */
    public private(set) string $value = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::InvalidIdentifier, message: $message);
    }

    public static function notUuid(string $value): self
    {
        $failure = new self('A job identifier is an RFC 9562 UUID.');
        $failure->value = $value;

        return $failure;
    }
}
