<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JobEnvelopeTest extends TestCase
{
    public function testTransformersReturnNewInstancesAndKeepTheOriginal(): void
    {
        $envelope = new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
        $failed = $envelope->withFailed('boom', new \DateTimeImmutable());

        self::assertNotSame($envelope, $failed);
        self::assertSame(JobStatus::Pending, $envelope->status);
        self::assertSame(JobStatus::Failed, $failed->status);
        self::assertSame('boom', $failed->failReason);
        self::assertTrue((new \ReflectionClass(JobEnvelope::class))->isReadOnly());
    }

    public function testStampsAreImmutable(): void
    {
        $envelope = new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
        $stamped = $envelope->withStamp('timeout', 5);

        self::assertNull($envelope->stamp('timeout'));
        self::assertSame(5, $stamped->stamp('timeout'));
    }

    #[DataProvider('retryBudgets')]
    public function testMaxRetriesCountsRetriesAfterTheFirstRun(int $maxRetries, int $expectedRuns): void
    {
        $envelope = new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable(), maxRetries: $maxRetries);
        $runs = 0;

        do {
            $envelope = $envelope->withAttemptIncremented()->withFailed('boom', new \DateTimeImmutable());
            ++$runs;
        } while ($envelope->canRetry() && $runs < 50);

        self::assertSame($expectedRuns, $runs);
    }

    /** @return iterable<string, array{int, int}> */
    public static function retryBudgets(): iterable
    {
        yield 'no retries' => [0, 1];
        yield 'one retry' => [1, 2];
        yield 'three retries' => [3, 4];
    }
}
