<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ProtocolException;

/**
 * Stored data cannot be read back: a payload that does not decode to an
 * allowed job, a signature that does not match, batch counts that do not
 * add up. Retrying reads the same bytes, so drivers quarantine such a
 * payload instead of delivering it again.
 *
 * ARFA 1.3: P5. Spec V4.3.3: final, a kariricode/contract Protocol
 * failure, built by named constructors. What the decoder reported is
 * chained, never repeated: it may hold payload bytes (E-047).
 *
 * Preconditions: none.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $serializer->deserialize('{"id":');   // MalformedPayloadException 4041
 *
 * References: KaririCode Spec V4.3.3 §8.4, E-047; ADR-009; ADR-010;
 * ADR-012; ADR-014.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class MalformedPayloadException extends ProtocolException
{
    public static function inconsistentBatch(string $batchId): self
    {
        return new self(QuCode::InconsistentBatch, sprintf('Batch %s has progress counts that do not add up.', self::quote($batchId)));
    }

    /**
     * @param string $reason what is wrong, in this package's words
     */
    public static function decodeFailed(string $reason, ?\Throwable $previous = null): self
    {
        return new self(errorCode: QuCode::DecodeFailed, message: sprintf('The job payload cannot be decoded: %s.', $reason), previous: $previous);
    }

    public static function signatureMismatch(): self
    {
        return new self(QuCode::SignatureMismatch, 'The payload signature is missing or invalid; the job was not decoded.');
    }
}
