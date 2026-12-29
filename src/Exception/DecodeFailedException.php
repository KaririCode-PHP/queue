<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\RuntimeException;
use Throwable;

// ── Exception: DecodeFailedException ─────────────────────────────────
// A payload from the store that cannot be decoded (code 4041).
// ─────────────────────────────────────────────────────────────────────

/**
 * A payload taken from the store is not a job envelope the serializer
 * reads. The payload comes from a dependency, so the failure is Runtime
 * and not the caller's (E-075); the driver quarantines it. Each named
 * constructor states the rule the payload breaks.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Runtime failure, code QU_4041
 * (QuCode::DecodeFailed). Its private constructor fixes the code; each
 * named constructor states one rule. It implements
 * MalformedPayloadException, so a catch of that name takes it with the
 * other failures of its block.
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
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 * use KaririCode\Queue\Exception\DecodeFailedException;
 * use KaririCode\Queue\Exception\QuCode;
 *
 * try {
 *     (new JsonJobSerializer())->deserialize('not json');
 * } catch (DecodeFailedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->errorCode === QuCode::DecodeFailed);
 * ```
 *
 * References: ADR-010 (payload integrity); KaririCode Specification 4.8.1
 * §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class DecodeFailedException extends RuntimeException implements MalformedPayloadException
{
    /** The envelope field, by the name the payload format gives it; empty when the rule names none. */
    public private(set) string $field = '';

    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: QuCode::DecodeFailed, message: $message, previous: $previous);
    }

    public static function notJson(Throwable $previous): self
    {
        return new self('The payload is not valid JSON; the cause is chained.', $previous);
    }

    public static function notAnObject(): self
    {
        return new self('The payload is not a JSON object.');
    }

    public static function fieldInvalid(Throwable $previous): self
    {
        return new self('An envelope field holds a value of the wrong form; the cause is chained.', $previous);
    }

    public static function fieldNotString(string $field): self
    {
        $failure = new self('The envelope field ' . self::quote($field) . ' must be a string.');
        $failure->field = $field;

        return $failure;
    }

    public static function fieldNotInteger(string $field): self
    {
        $failure = new self('The envelope field ' . self::quote($field) . ' must be an integer.');
        $failure->field = $field;

        return $failure;
    }

    public static function fieldNotObject(string $field): self
    {
        $failure = new self('The envelope field ' . self::quote($field) . ' must be an object.');
        $failure->field = $field;

        return $failure;
    }

    public static function headersNotStrings(): self
    {
        return new self('The headers of the context must map strings to strings.');
    }

    public static function stampNamesNotStrings(): self
    {
        return new self('The names of the stamps must be strings.');
    }

    public static function jobDataNotBase64(): self
    {
        $failure = new self('The envelope field "job_data" is not valid base64.');
        $failure->field = 'job_data';

        return $failure;
    }

    public static function jobNotAllowed(): self
    {
        return new self('The job data does not hold an allowed job of the class the payload names.');
    }

    public static function ofAnotherRecord(): self
    {
        return new self('The payload names another job or batch than the record that holds it.');
    }

    public static function envelopeNotAllowed(): self
    {
        return new self('The payload does not deserialize to an allowed JobEnvelope.');
    }

    public static function unserializeRejected(?Throwable $previous = null): self
    {
        return new self('unserialize() rejected the payload.', $previous);
    }
}
