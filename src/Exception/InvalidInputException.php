<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ValidationException;

/**
 * Input the caller passed was rejected: a job identifier that is not an
 * RFC 9562 UUID, or dispatch options out of range. The caller can correct
 * the input and try again.
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Validation
 * failure, built by named constructors.
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     new JobIdentifier('42');   // InvalidInputException 4024
 *
 * References: KaririCode Spec V4.3.3 §8.4, E-047; ADR-012; ADR-015.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9562
 *
 * @api
 */
final class InvalidInputException extends ValidationException
{
    public static function invalidIdentifier(string $value): self
    {
        return new self(QuCode::InvalidIdentifier, sprintf('%s is not an RFC 9562 UUID.', self::quote($value)));
    }

    /**
     * @param string $field the option, named by this package
     * @param string $rule  what the value must be, in this package's words
     */
    public static function invalidDispatchOption(string $field, string $rule): self
    {
        return new self(QuCode::InvalidDispatchOption, sprintf('Invalid dispatch option: %s %s.', self::quote($field), $rule));
    }
}
