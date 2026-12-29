<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Serializer;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Core\Serializer\PhpJobSerializer;
use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JsonJobSerializer::class)]
#[CoversClass(PhpJobSerializer::class)]
final class ContextSerializationTest extends TestCase
{
    private const array HEADERS = [
        'traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
        'tracestate' => 'congo=t61rcWkgMzE',
    ];

    #[Test]
    public function contextHeadersSurviveJsonAndSignedPayloads(): void
    {
        foreach ([new JsonJobSerializer(), new SignedJobSerializer(new JsonJobSerializer(), str_repeat('k', 32))] as $serializer) {
            $restored = $serializer->deserialize($serializer->serialize(self::envelope()));

            self::assertSame(self::HEADERS, $restored->context);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aHeaderValueMustBeAString(): void
    {
        $serializer = new JsonJobSerializer();
        $data = json_decode($serializer->serialize(self::envelope()), true, flags: JSON_THROW_ON_ERROR);
        \assert(\is_array($data));
        $data['context'] = ['traceparent' => 42];

        $this->expectException(MalformedPayloadException::class);

        $serializer->deserialize(json_encode($data, JSON_THROW_ON_ERROR));
    }

    private static function envelope(): JobEnvelope
    {
        $now = new \DateTimeImmutable();

        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at($now), createdAt: $now, context: self::HEADERS);
    }
}
