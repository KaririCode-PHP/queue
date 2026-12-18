<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobEnvelope::class)]
final class JobEnvelopeTest extends TestCase
{
    #[Test]
    public function transformersReturnNewInstancesAndKeepTheOriginal(): void
    {
        $envelope = new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
        $failed = $envelope->withFailed('boom', new \DateTimeImmutable());

        self::assertNotSame($envelope, $failed);
        self::assertSame(JobStatus::Pending, $envelope->status);
        self::assertSame(JobStatus::Failed, $failed->status);
        self::assertSame('boom', $failed->failReason);
        self::assertTrue((new \ReflectionClass(JobEnvelope::class))->isReadOnly());
    }

    #[Test]
    public function stampsAreImmutable(): void
    {
        $envelope = new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable());
        $stamped = $envelope->withStamp('timeout', 5);

        self::assertNull($envelope->stamp('timeout'));
        self::assertSame(5, $stamped->stamp('timeout'));
    }

    #[DataProvider('retryBudgets')]
    #[Test]
    public function maxRetriesCountsRetriesAfterTheFirstRun(int $maxRetries, int $expectedRuns): void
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

    /** @return iterable<string, array{\Closure(JobEnvelope): JobEnvelope, array<string, mixed>}> */
    public static function transformers(): iterable
    {
        $at = new \DateTimeImmutable('2026-11-27 12:00:00');

        yield 'withStatus' => [static fn(JobEnvelope $e) => $e->withStatus(JobStatus::Retrying), ['status' => JobStatus::Retrying]];
        yield 'withAttemptIncremented' => [static fn(JobEnvelope $e) => $e->withAttemptIncremented(), ['attempts' => 3]];
        yield 'withProcessedAt' => [static fn(JobEnvelope $e) => $e->withProcessedAt($at), ['status' => JobStatus::Completed, 'processedAt' => $at]];
        yield 'withFailed' => [static fn(JobEnvelope $e) => $e->withFailed('timeout', $at), ['status' => JobStatus::Failed, 'failedAt' => $at, 'failReason' => 'timeout']];
        yield 'withDelay' => [static fn(JobEnvelope $e) => $e->withDelay(90), ['delaySeconds' => 90]];
        yield 'withPriority' => [static fn(JobEnvelope $e) => $e->withPriority(JobPriority::Critical), ['priority' => JobPriority::Critical]];
        yield 'withStamp' => [static fn(JobEnvelope $e) => $e->withStamp('timeout', 5), ['stamps' => ['dedup_key' => 'invoice-42', 'timeout' => 5]]];
        yield 'withQueue' => [static fn(JobEnvelope $e) => $e->withQueue('other'), ['queueName' => 'other']];
        yield 'withFailureCleared' => [static fn(JobEnvelope $e) => $e->withFailureCleared(), ['status' => JobStatus::Pending, 'attempts' => 0, 'delaySeconds' => 0, 'processedAt' => null, 'failedAt' => null, 'failReason' => null]];
    }

    /**
     * @param \Closure(JobEnvelope): JobEnvelope $transform
     * @param array<string, mixed>               $changed
     */
    #[DataProvider('transformers')]
    #[Test]
    public function aTransformerChangesOnlyItsFields(\Closure $transform, array $changed): void
    {
        $envelope = self::fullyPopulated();

        $result = $transform($envelope);

        self::assertNotSame($envelope, $result);
        self::assertEquals([...get_object_vars($envelope), ...$changed], get_object_vars($result));
        self::assertEquals(self::fullyPopulated(), $envelope, 'the original is unchanged');
    }

    #[Test]
    public function queriesReadTheEnvelope(): void
    {
        $envelope = self::fullyPopulated();

        self::assertTrue($envelope->isDelayed());
        self::assertFalse($envelope->withDelay(0)->isDelayed());
        self::assertTrue($envelope->hasStamp('dedup_key'));
        self::assertFalse($envelope->hasStamp('timeout'));
        self::assertSame('fallback', $envelope->stamp('timeout', 'fallback'));
        self::assertTrue($envelope->withStamp('nothing', null)->hasStamp('nothing'), 'a stamp set to null is present');
    }

    private static function fullyPopulated(): JobEnvelope
    {
        return new JobEnvelope(
            job: new SampleJob('invoice'),
            id: new JobIdentifier('01920f3e-5a4b-7c3d-9e8f-0a1b2c3d4e5f'),
            createdAt: new \DateTimeImmutable('2026-11-27 10:00:00'),
            priority: JobPriority::High,
            status: JobStatus::Failed,
            attempts: 2,
            maxRetries: 5,
            delaySeconds: 30,
            queueName: 'billing',
            batchId: 'b-1',
            processedAt: new \DateTimeImmutable('2026-11-27 10:01:00'),
            failedAt: new \DateTimeImmutable('2026-11-27 10:02:00'),
            failReason: 'smtp down',
            stamps: ['dedup_key' => 'invoice-42'],
            context: ['traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'],
        );
    }
}
