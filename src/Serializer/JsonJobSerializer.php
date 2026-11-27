<?php

declare(strict_types=1);

namespace KaririCode\Queue\Serializer;

use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\SerializationException;

/**
 * JSON envelope with the job object PHP-serialized in a base64 field.
 *
 * Envelope metadata stays human-readable in the backend; the job keeps
 * arbitrary PHP types. Decoding validates the structure first and turns
 * every malformed payload into SerializationException.
 *
 * Security: the job field goes through unserialize(). Payloads written by
 * anyone other than this application can instantiate arbitrary classes
 * (CWE-502). Wrap the serializer in SignedJobSerializer, restrict
 * $allowedClasses, or both, whenever the backend is shared or reachable
 * from outside the application (ADR-010).
 *
 * Example:
 *
 *     use KaririCode\Queue\Serializer\JsonJobSerializer;
 *
 *     // Only the listed job classes are rebuilt from a payload
 *     $serializer = new JsonJobSerializer([SendInvoice::class, SendWelcomeEmail::class]);
 *
 * @since 4.0.0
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
                'id' => (string) $envelope->id,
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
                'fail_reason' => $envelope->failReason,
                'stamps' => $envelope->stamps,
                'context' => $envelope->context,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable $throwable) {
            throw SerializationException::encodeFailed((string) $envelope->id, $throwable);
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
                stamps: self::stamps($data),
                context: self::context($data),
            );
        } catch (SerializationException $exception) {
            throw $exception;
        } catch (\Throwable $throwable) {
            throw SerializationException::decodeFailed("invalid envelope field: {$throwable->getMessage()}");
        }
    }

    /**
     * @return array<mixed>
     */
    private static function decodeObject(string $payload): array
    {
        try {
            $data = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw SerializationException::decodeFailed($exception->getMessage());
        }

        if (!\is_array($data)) {
            throw SerializationException::decodeFailed('payload is not a JSON object');
        }

        return $data;
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        return \is_string($value) ? $value : throw SerializationException::decodeFailed("field '{$field}' must be a string");
    }

    /** @param array<mixed> $data */
    private static function integer(array $data, string $field): int
    {
        $value = $data[$field] ?? null;

        return \is_int($value) ? $value : throw SerializationException::decodeFailed("field '{$field}' must be an integer");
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
            throw SerializationException::decodeFailed("field 'context' must be an object");
        }

        $headers = [];

        foreach ($context as $name => $value) {
            if (!\is_string($name) || !\is_string($value)) {
                throw SerializationException::decodeFailed('context headers must map strings to strings');
            }

            $headers[$name] = $value;
        }

        return $headers;
    }

    /**
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    private static function stamps(array $data): array
    {
        $stamps = $data['stamps'] ?? [];

        if (!\is_array($stamps)) {
            throw SerializationException::decodeFailed("field 'stamps' must be an object");
        }

        $typed = [];

        foreach ($stamps as $name => $value) {
            if (!\is_string($name)) {
                throw SerializationException::decodeFailed('stamp names must be strings');
            }

            $typed[$name] = $value;
        }

        return $typed;
    }

    private function decodeJob(string $encoded, string $expectedClass): Job
    {
        $bytes = base64_decode($encoded, true);

        if ($bytes === false) {
            throw SerializationException::decodeFailed("field 'job_data' is not valid base64");
        }

        $job = UnserializeGuard::unserialize($bytes, $this->allowedClasses);

        if (!$job instanceof Job || $job::class !== $expectedClass) {
            throw SerializationException::decodeFailed("job_data does not contain an allowed {$expectedClass} job");
        }

        return $job;
    }
}
