<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Serializer;

use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\EncodeFailedException;
use KaririCode\Queue\Exception\InvalidIdentifierException;

/**
 * Native PHP serialization of the whole envelope.
 *
 * Fastest option and lossless for any job type, but opaque in the
 * backend. Same trust model as JsonJobSerializer: use SignedJobSerializer
 * or $allowedClasses when the backend is not exclusively written by this
 * application (ADR-010). The envelope's own classes are always allowed.
 *
 * Preconditions: deserialize() reads payloads this serializer wrote; with
 * $allowedClasses only those job classes are instantiated, besides the
 * envelope's own. An envelope with a field missing, or whose identifier is no
 * lowercase UUID, is refused (4041).
 *
 * Thread-safety: stateless.
 *
 * Side effects: deserialize() runs unserialize(), which may call a class's
 * __unserialize() or __wakeup().
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobIdentifier;
 * use KaririCode\Queue\Core\Serializer\PhpJobSerializer;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $now = new DateTimeImmutable('2026-03-01 12:00:00');
 * $envelope = new JobEnvelope(new SendInvoice(42), JobIdentifier::at($now), $now);
 * // unserialize() is limited to the listed classes; sign payloads that cross a trust boundary
 * $serializer = new PhpJobSerializer([SendInvoice::class]);
 * $restored = $serializer->deserialize($serializer->serialize($envelope));
 *
 * assert($restored->id->equals($envelope->id) && $restored->job->invoiceId === 42);
 * ```
 *
 * References: ADR-010 (Payload Integrity for Serialized Jobs).
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Deserialization_Cheat_Sheet.html
 *
 * @since 4.0.0
 *
 * @api
 */
final class PhpJobSerializer implements JobSerializer
{
    private const array ENVELOPE_CLASSES = [
        JobEnvelope::class,
        JobIdentifier::class,
        JobPriority::class,
        JobStatus::class,
        \DateTimeImmutable::class,
    ];

    /**
     * @param list<class-string>|null $allowedClasses Job classes (and their nested
     *        objects) that may be instantiated; null allows any
     */
    public function __construct(
        private readonly ?array $allowedClasses = null,
    ) {}

    #[\Override]
    public function serialize(JobEnvelope $envelope): string
    {
        try {
            return \serialize($envelope);
        } catch (\Throwable $throwable) {
            throw EncodeFailedException::ofJob($envelope->id->value, $throwable);
        }
    }

    #[\Override]
    public function deserialize(string $payload): JobEnvelope
    {
        $allowed = $this->allowedClasses === null
            ? null
            : [...self::ENVELOPE_CLASSES, ...$this->allowedClasses];

        $result = UnserializeGuard::unserialize($payload, $allowed);

        if (!$result instanceof JobEnvelope) {
            throw DecodeFailedException::envelopeNotAllowed();
        }

        return self::whole($result);
    }

    /** unserialize() leaves a field that the payload does not name without a value, and takes any text as identifier. */
    private static function whole(JobEnvelope $envelope): JobEnvelope
    {
        try {
            // Reads every field. A payload written before lease receipts has none.
            $whole = $envelope->withLeaseReceipt($envelope->leaseReceipt ?? null);
            $valid = $whole->id->equals(new JobIdentifier($whole->id->value));
        } catch (\Error|InvalidIdentifierException $invalid) {
            throw DecodeFailedException::fieldInvalid($invalid);
        }

        return $valid ? $whole : throw DecodeFailedException::envelopeNotAllowed();
    }
}
