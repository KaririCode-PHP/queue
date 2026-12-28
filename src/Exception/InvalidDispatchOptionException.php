<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: InvalidDispatchOptionException ────────────────────────
// A dispatch option out of its range (code 4025).
// ─────────────────────────────────────────────────────────────────────

/**
 * An option of DispatchOptions is out of its range. The application's code
 * builds the options it passes to dispatch(), so a wrong one is misuse of
 * the API that only a change of that code fixes (E-076); the option is
 * named.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Configuration failure, code QU_4025
 * (QuCode::InvalidDispatchOption). Its private constructor fixes the code;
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
 * use KaririCode\Queue\Exception\InvalidDispatchOptionException;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 * try {
 *     new DispatchOptions(delaySeconds: -1);
 * } catch (InvalidDispatchOptionException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->option === 'delaySeconds');
 * ```
 *
 * References: ADR-011 (parameter objects); KaririCode Specification 4.8.1
 * §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class InvalidDispatchOptionException extends ConfigurationException implements InvalidInputException
{
    /** The option, by the name this package gives it. */
    public private(set) string $option = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::InvalidDispatchOption, message: $message);
    }

    public static function blank(string $option): self
    {
        $failure = new self('The dispatch option ' . self::quote($option) . ' must not be empty.');
        $failure->option = $option;

        return $failure;
    }

    public static function negative(string $option): self
    {
        $failure = new self('The dispatch option ' . self::quote($option) . ' must be zero or more.');
        $failure->option = $option;

        return $failure;
    }
}
