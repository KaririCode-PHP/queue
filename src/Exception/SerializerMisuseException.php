<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

/**
 * A serializer cannot do its work with what it was given: a job that does
 * not encode (a closure or a resource in its properties), or a signing key
 * too short to be safe.
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Configuration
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
 *     new SignedJobSerializer(new JsonJobSerializer(), 'short');   // SerializerMisuseException 4043
 *
 * References: KaririCode Spec V4.3.3 §8.4, E-047; ADR-010; ADR-012.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class SerializerMisuseException extends ConfigurationException
{
    public static function encodeFailed(string $jobId, \Throwable $previous): self
    {
        return new self(errorCode: QuCode::EncodeFailed, message: sprintf('Job %s cannot be encoded; the cause is chained.', self::quote($jobId)), previous: $previous);
    }

    public static function weakSigningKey(int $length, int $minimum): self
    {
        return new self(QuCode::WeakSigningKey, sprintf('The signing key has %d bytes; at least %d are required.', $length, $minimum));
    }
}
