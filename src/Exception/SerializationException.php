<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

/**
 * Thrown when job serialization or deserialization fails.
 *
 * References: ADR-010 (Payload Integrity for Serialized Jobs); ADR-012
 * (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
abstract class SerializationException extends QueueException
{
    public static function encodeFailed(string $jobId, \Throwable $previous): SerializerMisuseException
    {
        return new SerializerMisuseException(
            "Failed to serialize job '{$jobId}': {$previous->getMessage()}",
            4040,
            $previous,
        );
    }

    public static function decodeFailed(string $reason): MalformedPayloadException
    {
        return new MalformedPayloadException(
            "Failed to deserialize job payload: {$reason}",
            4041,
        );
    }

    public static function signatureMismatch(): MalformedPayloadException
    {
        return new MalformedPayloadException('Payload signature is missing or invalid; the job was not decoded.', 4042);
    }

    public static function weakSigningKey(int $length, int $minimum): SerializerMisuseException
    {
        return new SerializerMisuseException("Signing key has {$length} bytes; at least {$minimum} are required.", 4043);
    }
}
