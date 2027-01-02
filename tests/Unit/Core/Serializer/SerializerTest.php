<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Serializer;

use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Core\Serializer\PhpJobSerializer;
use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
use KaririCode\Queue\Core\Serializer\UnserializeGuard;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\EncodeFailedException;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Exception\SerializerMisuseException;
use KaririCode\Queue\Exception\SignatureMismatchException;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\UnencodableJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JsonJobSerializer::class)]
#[CoversClass(PhpJobSerializer::class)]
#[CoversClass(SignedJobSerializer::class)]
#[CoversClass(UnserializeGuard::class)]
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
    #[Test]
    public function decimalStampNamesSurviveSerializationAndFurtherStamps(JobSerializer $serializer): void
    {
        $first = $this->envelope()->withStamp('0', 'zero');
        $next = $serializer->deserialize($serializer->serialize($first))->withStamp('2026', 'year')->withStamp('other', true);
        $copy = $serializer->deserialize($serializer->serialize($next));

        self::assertSame('zero', $copy->stamp('0'));
        self::assertSame('year', $copy->stamp('2026'));
        self::assertTrue($copy->stamp('other'));
    }

    #[DataProvider('serializers')]
    #[Test]
    public function roundTripPreservesTheEnvelope(JobSerializer $serializer): void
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

        self::assertSame($envelope->id->value, $decoded->id->value);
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
        yield 'context not an object' => [json_encode(['context' => 'x'] + $valid, JSON_THROW_ON_ERROR)];
        yield 'stamps not an object' => [json_encode(['stamps' => 'x'] + $valid, JSON_THROW_ON_ERROR)];
        yield 'stamp names not strings' => [json_encode(['stamps' => ['first']] + $valid, JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('malformedJson')]
    #[Test]
    #[Group('fail-closed')]
    public function malformedJsonPayloadsRaiseMalformedPayloadException(string $payload): void
    {
        $this->expectException(MalformedPayloadException::class);
        (new JsonJobSerializer())->deserialize($payload);
    }

    #[Test]
    #[Group('fail-closed')]
    public function corruptNativePayloadRaisesMalformedPayloadExceptionWithoutWarnings(): void
    {
        $this->expectException(MalformedPayloadException::class);
        (new PhpJobSerializer())->deserialize('O:8:"Garbage');
    }

    #[Test]
    #[Group('fail-closed')]
    public function allowListBlocksUndeclaredClasses(): void
    {
        $payload = (new JsonJobSerializer())->serialize($this->envelope());

        $this->expectException(MalformedPayloadException::class);
        (new JsonJobSerializer(allowedClasses: [\stdClass::class]))->deserialize($payload);
    }

    #[Test]
    #[Group('fail-closed')]
    public function tamperedSignedPayloadIsRejectedBeforeDecoding(): void
    {
        $signed = new SignedJobSerializer(new PhpJobSerializer(), self::KEY);
        $tampered = substr_replace($signed->serialize($this->envelope()), 'X', -5, 1);

        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionCode(4042);
        $this->expectExceptionMessage(SignatureMismatchException::invalid()->getMessage());
        $signed->deserialize($tampered);
    }

    #[Test]
    #[Group('fail-closed')]
    public function payloadSignedWithAnotherKeyIsRejected(): void
    {
        $producer = new SignedJobSerializer(new JsonJobSerializer(), str_repeat('a', 32));
        $consumer = new SignedJobSerializer(new JsonJobSerializer(), str_repeat('b', 32));

        $this->expectExceptionCode(4042);
        $consumer->deserialize($producer->serialize($this->envelope()));
    }

    #[Test]
    #[Group('fail-closed')]
    public function unsignedPayloadIsRejected(): void
    {
        $signed = new SignedJobSerializer(new PhpJobSerializer(), self::KEY);

        $this->expectExceptionCode(4042);
        $this->expectExceptionMessage(SignatureMismatchException::missing()->getMessage());
        $signed->deserialize((new PhpJobSerializer())->serialize($this->envelope()));
    }

    /** @return iterable<string, array{JobSerializer}> */
    public static function encoders(): iterable
    {
        yield 'json' => [new JsonJobSerializer()];
        yield 'php' => [new PhpJobSerializer()];
    }

    #[Group('fail-closed')]
    #[Test]
    public function aFailureReasonThatIsNotUtf8IsStoredReadable(): void
    {
        $envelope = new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
        $serializer = new JsonJobSerializer();
        $reasons = [
            "Cart\xE3o recusado" => "Cart\u{FFFD}o recusado",
            "conex\xC3" => "conex\u{FFFD}",
            'Cartão recusado / "42"' => 'Cartão recusado / "42"',
            '' => '',
        ];

        foreach ($reasons as $reason => $stored) {
            $failed = $envelope->withFailed($reason, new \DateTimeImmutable());

            self::assertSame($stored, $serializer->deserialize($serializer->serialize($failed))->failReason);
        }

        self::assertNull($serializer->deserialize($serializer->serialize($envelope))->failReason);
    }

    #[DataProvider('encoders')]
    #[Test]
    public function aJobThatCannotBeEncodedIsReportedWithItsCause(JobSerializer $serializer): void
    {
        $envelope = new JobEnvelope(job: new UnencodableJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());

        try {
            $serializer->serialize($envelope);
            self::fail('a closure does not encode');
        } catch (EncodeFailedException $e) {
            self::assertSame(4040, $e->getCode());
            self::assertSame($envelope->id->value, $e->jobId);
            self::assertStringNotContainsString($envelope->id->value, $e->getMessage(), 'an identifier is data, not text (E-047)');
            self::assertInstanceOf(\Exception::class, $e->getPrevious(), 'what PHP reported is chained');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function nativePayloadsThatAreNotEnvelopes(): iterable
    {
        yield 'empty' => [''];
        yield 'a job alone' => [serialize(new SampleJob())];
        yield 'false' => [serialize(false)];
    }

    #[DataProvider('nativePayloadsThatAreNotEnvelopes')]
    #[Test]
    #[Group('fail-closed')]
    public function aNativePayloadMustHoldAnEnvelope(string $payload): void
    {
        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionCode(4041);
        (new PhpJobSerializer())->deserialize($payload);
    }

    #[Test]
    public function everyFieldSurvivesTheJsonRoundTrip(): void
    {
        $now = new \DateTimeImmutable('2026-11-27 12:00:00.250+00:00');
        $envelope = new JobEnvelope(
            job: new SampleJob('payload'),
            id: JobIdentifier::at($now),
            createdAt: $now,
            priority: JobPriority::High,
            status: JobStatus::DeadLetter,
            attempts: 2,
            maxRetries: 5,
            delaySeconds: 7,
            queueName: 'mail',
            batchId: 'batch-1',
            processedAt: $now->modify('+1 second'),
            failedAt: $now->modify('+2 seconds'),
            failReason: 'boom',
            stamps: ['path' => 'a/b', 'timeout' => 30],
            context: ['traceparent' => '00-abc-def-01'],
        );

        $payload = (new JsonJobSerializer())->serialize($envelope);
        $copy = (new JsonJobSerializer())->deserialize($payload);

        self::assertStringContainsString('"a/b"', $payload, 'slashes are not escaped');
        self::assertSame(
            ['batch-1', '2026-11-27T12:00:01.250+00:00', '2026-11-27T12:00:02.250+00:00', 'boom', ['path' => 'a/b', 'timeout' => 30], ['traceparent' => '00-abc-def-01'], 'mail', 7, 5, 2],
            [$copy->batchId, $copy->processedAt?->format(\DateTimeInterface::RFC3339_EXTENDED), $copy->failedAt?->format(\DateTimeInterface::RFC3339_EXTENDED), $copy->failReason, $copy->stamps, $copy->context, $copy->queueName, $copy->delaySeconds, $copy->maxRetries, $copy->attempts],
        );
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function namedFieldFailures(): iterable
    {
        yield 'attempts' => [['attempts' => '2'], 'The envelope field "attempts" must be an integer.'];
        yield 'stamps' => [['stamps' => 'x'], 'The envelope field "stamps" must be an object.'];
        yield 'context' => [['context' => 'x'], 'The envelope field "context" must be an object.'];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('namedFieldFailures')]
    #[Test]
    #[Group('fail-closed')]
    public function anInvalidFieldIsNamedInTheMessage(array $override, string $reason): void
    {
        $valid = json_decode((new JsonJobSerializer())->serialize($this->envelope()), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($valid);

        $this->expectException(DecodeFailedException::class);
        $this->expectExceptionMessage("[QU_4041] {$reason}");
        (new JsonJobSerializer())->deserialize(json_encode($override + $valid, JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[Group('fail-closed')]
    public function nestingStopsAtTheJsonDepthLimit(): void
    {
        $serializer = new JsonJobSerializer();
        $deepest = $serializer->serialize($this->envelope(stamps: ['deep' => self::nested(61)]));
        $tooDeep = $serializer->serialize($this->envelope(stamps: ['deep' => self::nested(62)]));

        self::assertSame(self::nested(61), $serializer->deserialize($deepest)->stamp('deep'));
        $this->expectException(DecodeFailedException::class);
        $this->expectExceptionMessage('The payload is not valid JSON');
        $serializer->deserialize($tooDeep);
    }

    #[Test]
    public function thePhpAllowListAdmitsEveryListedClass(): void
    {
        $serializer = new PhpJobSerializer([\stdClass::class, SampleJob::class]);

        self::assertInstanceOf(SampleJob::class, $serializer->deserialize($serializer->serialize($this->envelope()))->job);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSignatureWithNothingAfterItIsRefused(): void
    {
        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionCode(4042);
        $this->expectExceptionMessage(SignatureMismatchException::missing()->getMessage());
        (new SignedJobSerializer(new JsonJobSerializer(), self::KEY))->deserialize(str_repeat('a', 64));
    }

    #[Test]
    public function theGuardTellsAnEncodedFalseFromAFailure(): void
    {
        self::assertFalse(UnserializeGuard::unserialize(serialize(false), null));

        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionCode(4041);
        UnserializeGuard::unserialize('', null);
    }

    #[Test]
    public function theGuardChainsWhatPhpReported(): void
    {
        try {
            UnserializeGuard::unserialize('O:8:"Garbage', null);
            self::fail('the payload is corrupt');
        } catch (MalformedPayloadException $e) {
            $warning = $e->getPrevious();
            self::assertInstanceOf(\ErrorException::class, $warning);
            self::assertSame(0, $warning->getCode());
            self::assertContains($warning->getSeverity(), [\E_WARNING, \E_NOTICE]);
            self::assertStringNotContainsString('Garbage', $e->getMessage(), 'payload bytes stay out of the message');
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function shortSigningKeysAreRefused(): void
    {
        $this->expectException(SerializerMisuseException::class);
        $this->expectExceptionCode(4043);
        new SignedJobSerializer(new JsonJobSerializer(), 'too-short');
    }

    #[Group('fail-closed')]
    #[Test]
    public function aRefusedKeyStaysOutOfTheStackTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            new SignedJobSerializer(new JsonJobSerializer(), 'too-short');
            self::fail('the key holds fewer than 32 bytes');
        } catch (SerializerMisuseException $refused) {
            $trace = print_r(array_column($refused->getTrace(), 'args'), true);
            self::assertStringContainsString(\SensitiveParameterValue::class, $trace);
            self::assertStringNotContainsString('too-short', $trace . $refused);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    #[Group('fail-closed')]
    #[Test]
    public function thePhpAllowListBlocksUndeclaredClasses(): void
    {
        $payload = (new PhpJobSerializer())->serialize($this->envelope());

        $this->expectException(MalformedPayloadException::class);
        $this->expectExceptionCode(4041);
        (new PhpJobSerializer([\stdClass::class]))->deserialize($payload);
    }

    /** @return iterable<string, array{string}> */
    public static function objectsThatDoNotFitTheirClass(): iterable
    {
        yield 'a property of another type' => [str_replace('s:5:"hello"', 'i:12345', serialize(new SampleJob('hello')))];
        yield 'a date that is not one' => ['O:17:"DateTimeImmutable":0:{}'];
    }

    #[DataProvider('objectsThatDoNotFitTheirClass')]
    #[Group('fail-closed')]
    #[Test]
    public function anObjectThatDoesNotFitItsClassIsAMalformedPayload(string $bytes): void
    {
        try {
            UnserializeGuard::unserialize($bytes, null);
            self::fail('PHP cannot restore the object');
        } catch (MalformedPayloadException $e) {
            self::assertSame(4041, $e->getCode());
            self::assertInstanceOf(\Error::class, $e->getPrevious(), 'what PHP raised is chained');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function envelopesThatAreNotWhole(): iterable
    {
        $id = '0192f3a4-7b1c-7def-8a12-3456789abcde';
        $envelope = new JobEnvelope(new SampleJob(), new JobIdentifier($id), new \DateTimeImmutable());

        foreach (array_keys(get_object_vars($envelope)) as $field) {
            if ($field !== 'leaseReceipt') {
                yield "without {$field}" => [self::without($envelope, $field)];
            }
        }

        $payload = serialize($envelope);
        yield 'an identifier without its value' => [str_replace(serialize($envelope->id), self::without($envelope->id, 'value'), $payload)];
        yield 'an identifier that is no UUID' => [str_replace($id, str_repeat('x', 36), $payload)];
        yield 'an identifier in capitals' => [str_replace($id, strtoupper($id), $payload)];
    }

    #[DataProvider('envelopesThatAreNotWhole')]
    #[Group('fail-closed')]
    #[Test]
    public function theNativePayloadOfAnEnvelopeThatIsNotWholeIsMalformed(string $payload): void
    {
        foreach ([null, [SampleJob::class]] as $allowedClasses) {
            try {
                (new PhpJobSerializer($allowedClasses))->deserialize($payload);
                self::fail('an envelope that is not whole was returned');
            } catch (DecodeFailedException $e) {
                self::assertSame(4041, $e->getCode());
            }
        }
    }

    #[Test]
    public function aNativePayloadWrittenBeforeLeaseReceiptsIsStillRead(): void
    {
        $envelope = $this->envelope(['tenant' => 'shop']);
        $restored = (new PhpJobSerializer())->deserialize(self::without($envelope, 'leaseReceipt'));

        self::assertEquals($envelope, $restored);
        self::assertNull($restored->leaseReceipt);
    }

    #[Test]
    public function aNativePayloadKeepsTheLeaseReceiptItCarries(): void
    {
        $serializer = new PhpJobSerializer();
        $envelope = $this->envelope()->withLeaseReceipt('receipt');

        self::assertEquals($envelope, $serializer->deserialize($serializer->serialize($envelope)));
    }

    /** What serialize() writes for the object, with one property left out. */
    private static function without(object $object, string $property): string
    {
        $fields = get_object_vars($object);
        unset($fields[$property]);
        $body = '';

        foreach ($fields as $name => $value) {
            $body .= serialize($name) . serialize($value);
        }

        return \sprintf('O:%d:"%s":%d:{%s}', \strlen($object::class), $object::class, \count($fields), $body);
    }

    /** @param array<string, mixed> $stamps */
    private function envelope(array $stamps = []): JobEnvelope
    {
        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable(), stamps: $stamps);
    }

    /** @return array<mixed> arrays nested $levels deep */
    private static function nested(int $levels): array
    {
        $value = [];

        for ($level = 1; $level < $levels; ++$level) {
            $value = [$value];
        }

        return $value;
    }
}
