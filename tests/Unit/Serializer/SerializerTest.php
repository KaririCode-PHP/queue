<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Serializer;

use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\SerializationException;
use KaririCode\Queue\Serializer\JsonJobSerializer;
use KaririCode\Queue\Serializer\PhpJobSerializer;
use KaririCode\Queue\Serializer\SignedJobSerializer;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SerializerTest extends TestCase
{
    private const string KEY = 'test-key-with-at-least-32-bytes!';

    /** @return iterable<string, array{JobSerializer}> */
    public static function serializers(): iterable
    {
        yield 'json' => [new JsonJobSerializer()];
        yield 'php' => [new PhpJobSerializer()];
        yield 'json, allow-listed' => [new JsonJobSerializer([SampleJob::class])];
        yield 'php, allow-listed' => [new PhpJobSerializer([SampleJob::class])];
        yield 'signed json' => [new SignedJobSerializer(new JsonJobSerializer(), self::KEY)];
    }

    #[DataProvider('serializers')]
    public function testRoundTripPreservesTheEnvelope(JobSerializer $serializer): void
    {
        $envelope = (new JobEnvelope(
            job: new SampleJob('hello'),
            id: JobIdentifier::at(new \DateTimeImmutable()),
            createdAt: new \DateTimeImmutable(),
            priority: JobPriority::High,
            maxRetries: 5,
            queueName: 'mail',
        ))->withAttemptIncremented()->withFailed('boom', new \DateTimeImmutable())->withStamp('timeout', 30);

        $decoded = $serializer->deserialize($serializer->serialize($envelope));

        self::assertSame((string) $envelope->id, (string) $decoded->id);
        self::assertEquals($envelope->job, $decoded->job);
        self::assertSame(JobPriority::High, $decoded->priority);
        self::assertSame(JobStatus::Failed, $decoded->status);
        self::assertSame(1, $decoded->attempts);
        self::assertSame(5, $decoded->maxRetries);
        self::assertSame('mail', $decoded->queueName);
        self::assertSame('boom', $decoded->failReason);
        self::assertSame(30, $decoded->stamp('timeout'));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedJson(): iterable
    {
        $valid = [
            'id' => (JobIdentifier::at(new \DateTimeImmutable()))->value, 'job_class' => SampleJob::class, 'job_data' => base64_encode(serialize(new SampleJob())),
            'priority' => 50, 'status' => 'pending', 'attempts' => 0, 'max_retries' => 3,
            'delay_seconds' => 0, 'queue_name' => 'default', 'created_at' => '2026-01-01T00:00:00.000+00:00',
        ];

        yield 'not json' => ['{'];
        yield 'scalar' => ['42'];
        yield 'missing fields' => ['{"id":"x"}'];
        yield 'invalid identifier' => [json_encode(['id' => 'job-1'] + $valid, JSON_THROW_ON_ERROR)];
        yield 'unknown priority' => [json_encode(['priority' => 999] + $valid, JSON_THROW_ON_ERROR)];
        yield 'invalid base64' => [json_encode(['job_data' => '***'] + $valid, JSON_THROW_ON_ERROR)];
        yield 'corrupt job bytes' => [json_encode(['job_data' => base64_encode('garbage')] + $valid, JSON_THROW_ON_ERROR)];
        yield 'class mismatch' => [json_encode(['job_class' => 'Other\\Job'] + $valid, JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('malformedJson')]
    public function testMalformedJsonPayloadsRaiseSerializationException(string $payload): void
    {
        $this->expectException(SerializationException::class);
        (new JsonJobSerializer())->deserialize($payload);
    }

    public function testCorruptNativePayloadRaisesSerializationExceptionWithoutWarnings(): void
    {
        $this->expectException(SerializationException::class);
        (new PhpJobSerializer())->deserialize('O:8:"Garbage');
    }

    public function testAllowListBlocksUndeclaredClasses(): void
    {
        $payload = (new JsonJobSerializer())->serialize($this->envelope());

        $this->expectException(SerializationException::class);
        (new JsonJobSerializer(allowedClasses: [\stdClass::class]))->deserialize($payload);
    }

    public function testTamperedSignedPayloadIsRejectedBeforeDecoding(): void
    {
        $signed = new SignedJobSerializer(new PhpJobSerializer(), self::KEY);
        $tampered = substr_replace($signed->serialize($this->envelope()), 'X', -5, 1);

        $this->expectException(SerializationException::class);
        $this->expectExceptionCode(4042);
        $signed->deserialize($tampered);
    }

    public function testPayloadSignedWithAnotherKeyIsRejected(): void
    {
        $producer = new SignedJobSerializer(new JsonJobSerializer(), str_repeat('a', 32));
        $consumer = new SignedJobSerializer(new JsonJobSerializer(), str_repeat('b', 32));

        $this->expectExceptionCode(4042);
        $consumer->deserialize($producer->serialize($this->envelope()));
    }

    public function testUnsignedPayloadIsRejected(): void
    {
        $signed = new SignedJobSerializer(new PhpJobSerializer(), self::KEY);

        $this->expectExceptionCode(4042);
        $signed->deserialize((new PhpJobSerializer())->serialize($this->envelope()));
    }

    public function testShortSigningKeysAreRefused(): void
    {
        $this->expectException(SerializationException::class);
        $this->expectExceptionCode(4043);
        new SignedJobSerializer(new JsonJobSerializer(), 'too-short');
    }

    private function envelope(): JobEnvelope
    {
        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
    }
}
