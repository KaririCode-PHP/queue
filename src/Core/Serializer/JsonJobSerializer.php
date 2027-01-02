<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Serializer;

use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\EncodeFailedException;
use KaririCode\Queue\Exception\MalformedPayloadException;

/**
 * JSON envelope with the job object PHP-serialized in a base64 field.
 *
 * Envelope metadata stays human-readable in the backend; the job keeps
 * arbitrary PHP types. A failure reason that is not UTF-8 is stored with
 * U+FFFD in place of the bytes that are not. Decoding validates the structure first and turns
 * every malformed payload into MalformedPayloadException.
 *
 * Security: the job field goes through unserialize(). Payloads written by
 * anyone other than this application can instantiate arbitrary classes
 * (CWE-502). Wrap the serializer in SignedJobSerializer, restrict
 * $allowedClasses, or both, whenever the backend is shared or reachable
 * from outside the application (ADR-010).
 *
 * Preconditions: deserialize() reads payloads this serializer wrote; with
 * $allowedClasses only those job classes are instantiated, the envelope's
 * own classes aside.
 *
 * Thread-safety: stateless.
 *
 * Side effects: deserialize() runs unserialize() on the job field, which may
 * call the job class's __unserialize() or __wakeup().
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobIdentifier;
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $now = new DateTimeImmutable('2026-03-01 12:00:00');
 * $envelope = new JobEnvelope(new SendInvoice(42), JobIdentifier::at($now), $now);
 * // Only the listed job classes are rebuilt from a payload
 * $serializer = new JsonJobSerializer([SendInvoice::class]);
 * $payload = $serializer->serialize($envelope);
 *
 * assert(json_decode($payload, true)['job_class'] === SendInvoice::class);
 * assert($serializer->deserialize($payload)->job->invoiceId === 42);
 * ```
 *
 * References: ADR-010 (Payload Integrity for Serialized Jobs); ADR-016
 * (Context Propagation Through the Envelope).
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Deserialization_Cheat_Sheet.html
 *
 * @since 4.0.0
 *
 * @api
 */
final class JsonJobSerializer implements JobSerializer
{
    /**
     * @param list<class-string>|null $allowedClasses Classes the job payload may
     *        instantiate (the job class and its nested objects); null allows any
     */
    public function __construct(
        private readonly ?array $allowedClasses = null,
    ) {}

    #[\Override]
    public function serialize(JobEnvelope $envelope): string
    {
        try {
            return json_encode([
                'id' => $envelope->id->value,
                'job_class' => $envelope->job::class,
                'job_data' => base64_encode(\serialize($envelope->job)),
                'priority' => $envelope->priority->value,
                'status' => $envelope->status->value,
                'attempts' => $envelope->attempts,
                'max_retries' => $envelope->maxRetries,
                'delay_seconds' => $envelope->delaySeconds,
                'queue_name' => $envelope->queueName,
                'batch_id' => $envelope->batchId,
                'created_at' => $envelope->createdAt->format(\DateTimeInterface::RFC3339_EXTENDED),
                'processed_at' => $envelope->processedAt?->format(\DateTimeInterface::RFC3339_EXTENDED),
                'failed_at' => $envelope->failedAt?->format(\DateTimeInterface::RFC3339_EXTENDED),
                'fail_reason' => $envelope->failReason === null ? null : self::readableReason($envelope->failReason),
                'stamps' => (object) $envelope->stamps,
                'context' => $envelope->context,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable $throwable) {
            throw EncodeFailedException::ofJob($envelope->id->value, $throwable);
        }
    }

    #[\Override]
    public function deserialize(string $payload): JobEnvelope
    {
        $data = self::decodeObject($payload);
        $job = $this->decodeJob(self::text($data, 'job_data'), self::text($data, 'job_class'));

        try {
            return new JobEnvelope(
                job: $job,
                id: new JobIdentifier(self::text($data, 'id')),
                priority: JobPriority::from(self::integer($data, 'priority')),
                status: JobStatus::from(self::text($data, 'status')),
                attempts: self::integer($data, 'attempts'),
                maxRetries: self::integer($data, 'max_retries'),
                delaySeconds: self::integer($data, 'delay_seconds'),
                queueName: self::optionalText($data, 'queue_name'),
                batchId: self::optionalText($data, 'batch_id'),
                createdAt: new \DateTimeImmutable(self::text($data, 'created_at')),
                processedAt: self::optionalDate($data, 'processed_at'),
                failedAt: self::optionalDate($data, 'failed_at'),
                failReason: self::optionalText($data, 'fail_reason'),
                stamps: self::stamps($data, $payload),
                context: self::context($data),
            );
        } catch (MalformedPayloadException $exception) {
            throw $exception;
        } catch (\Throwable $throwable) {
            throw DecodeFailedException::fieldInvalid($throwable);
        }
    }

    /**
     * The reason comes from any exception, so its text can hold bytes JSON
     * does not take: a database that answers in Latin-1, a string cut inside
     * a character. The job must reach its dead letter all the same.
     */
    private static function readableReason(string $reason): string
    {
        /** @var string */
        return json_decode(json_encode($reason, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<mixed>
     */
    private static function decodeObject(string $payload): array
    {
        try {
            $data = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw DecodeFailedException::notJson($exception);
        }

        if (!\is_array($data)) {
            throw DecodeFailedException::notAnObject();
        }

        return $data;
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $field): string
    {
        /** @var mixed $value */
        $value = $data[$field] ?? null;

        return \is_string($value) ? $value : throw DecodeFailedException::fieldNotString($field);
    }

    /** @param array<mixed> $data */
    private static function integer(array $data, string $field): int
    {
        /** @var mixed $value */
        $value = $data[$field] ?? null;

        return \is_int($value) ? $value : throw DecodeFailedException::fieldNotInteger($field);
    }

    /** @param array<mixed> $data */
    private static function optionalText(array $data, string $field): ?string
    {
        return ($data[$field] ?? null) === null ? null : self::text($data, $field);
    }

    /** @param array<mixed> $data */
    private static function optionalDate(array $data, string $field): ?\DateTimeImmutable
    {
        $value = self::optionalText($data, $field);

        return $value === null ? null : new \DateTimeImmutable($value);
    }

    /**
     * The context headers: strings to strings, as an untrusted payload must prove.
     *
     * @param array<array-key, mixed> $data
     * @return array<string, string>
     */
    private static function context(array $data): array
    {
        $context = $data['context'] ?? [];

        if (!\is_array($context)) {
            throw DecodeFailedException::fieldNotObject('context');
        }

        $headers = [];

        foreach ($context as $name => $value) {
            if (!\is_string($name) || !\is_string($value)) {
                throw DecodeFailedException::headersNotStrings();
            }

            $headers[$name] = $value;
        }

        return $headers;
    }

    /**
     * @param array<mixed> $data
     * @return array<array-key, mixed>
     */
    private static function stamps(array $data, string $payload): array
    {
        $stamps = $data['stamps'] ?? [];

        if (!\is_array($stamps)) {
            throw DecodeFailedException::fieldNotObject('stamps');
        }

        // PHP casts decimal property names to int keys. Only a sequential
        // map needs a second look to distinguish {"0":...} from a JSON list.
        if ($stamps !== [] && array_is_list($stamps)) {
            /** @var \stdClass $object */
            $object = json_decode($payload, false, 64, JSON_THROW_ON_ERROR);
            if (!($object->stamps instanceof \stdClass)) {
                throw DecodeFailedException::stampNamesNotStrings();
            }
        }

        return $stamps;
    }

    private function decodeJob(string $encoded, string $expectedClass): Job
    {
        $bytes = base64_decode($encoded, true);

        if ($bytes === false) {
            throw DecodeFailedException::jobDataNotBase64();
        }

        $job = UnserializeGuard::unserialize($bytes, $this->allowedClasses);

        if (!$job instanceof Job || $job::class !== $expectedClass) {
            throw DecodeFailedException::jobNotAllowed();
        }

        return $job;
    }
}
