<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Serializer;

use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Exception\SerializerMisuseException;
use KaririCode\Queue\Exception\SignatureMismatchException;
use KaririCode\Queue\Exception\WeakSigningKeyException;

/**
 * HMAC-SHA256 integrity layer around any JobSerializer.
 *
 * Wire format: "<64 hex chars of HMAC>.<inner payload>". The signature is
 * verified with a constant-time comparison before the inner serializer
 * sees a single byte, so a payload forged or altered by anyone without
 * the key never reaches unserialize(). This follows the OWASP guidance for
 * native deserialization formats: integrity checks on the serialized data.
 *
 * Integrity only — payloads remain readable in the backend. The key must
 * be at least 32 bytes and shared by every producer and worker.
 *
 * Preconditions: the key has 32 bytes or more (SerializerMisuseException
 * 4043 otherwise); a payload without a valid signature throws
 * MalformedPayloadException (4042) before the inner serializer runs.
 *
 * Thread-safety: immutable; producers and workers share the key, not the
 * instance.
 *
 * Side effects: none beyond the inner serializer's.
 *
 * Example:
 *
 *     use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 *     use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
 *
 *     // A long random key (short keys are rejected, 4043); tampered payloads fail before decoding
 *     $serializer = new SignedJobSerializer(new JsonJobSerializer([SendInvoice::class]), $_ENV['QUEUE_KEY']);
 *
 * References: ADR-010 (Payload Integrity for Serialized Jobs); ADR-012
 * (Exceptions, the QU Code Block 4000–4099 and the Service Provider).
 *
 * @see https://www.rfc-editor.org/rfc/rfc2104
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class SignedJobSerializer implements JobSerializer
{
    private const string ALGORITHM = 'sha256';
    private const int SIGNATURE_LENGTH = 64;
    private const int MIN_KEY_BYTES = 32;

    public function __construct(
        private JobSerializer $inner,
        #[\SensitiveParameter]
        private string $key,
    ) {
        if (\strlen($key) < self::MIN_KEY_BYTES) {
            throw WeakSigningKeyException::belowMinimum(\strlen($key), self::MIN_KEY_BYTES);
        }
    }

    #[\Override]
    public function serialize(JobEnvelope $envelope): string
    {
        $payload = $this->inner->serialize($envelope);

        return hash_hmac(self::ALGORITHM, $payload, $this->key) . '.' . $payload;
    }

    #[\Override]
    public function deserialize(string $payload): JobEnvelope
    {
        if (\strlen($payload) <= self::SIGNATURE_LENGTH || $payload[self::SIGNATURE_LENGTH] !== '.') {
            throw SignatureMismatchException::missing();
        }

        $signature = substr($payload, 0, self::SIGNATURE_LENGTH);
        $body = substr($payload, self::SIGNATURE_LENGTH + 1);

        if (!hash_equals(hash_hmac(self::ALGORITHM, $body, $this->key), $signature)) {
            throw SignatureMismatchException::invalid();
        }

        return $this->inner->deserialize($body);
    }
}
