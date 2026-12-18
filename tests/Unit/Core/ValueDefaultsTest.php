<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\Driver\RedisDriverOptions;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\InvalidInputException;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\ValueObject\DispatchOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What the value objects hold when a caller leaves an argument out, and where their ranges end. */
#[CoversClass(BatchProgress::class)]
#[CoversClass(QueueStatus::class)]
#[CoversClass(JobEnvelope::class)]
#[CoversClass(DispatchOptions::class)]
#[CoversClass(RedisDriverOptions::class)]
final class ValueDefaultsTest extends TestCase
{
    #[Test]
    public function aNewBatchHasEveryJobPending(): void
    {
        $progress = new BatchProgress(id: 'b-1', total: 3);

        self::assertSame([0, 0, 0, 3, false], [$progress->completed, $progress->failed, $progress->cancelled, $progress->pending, $progress->finished]);
    }

    #[Test]
    public function aStatusCountsOnlyWhatItIsGiven(): void
    {
        $status = new QueueStatus(name: 'q', pending: 2, capturedAt: new \DateTimeImmutable());

        self::assertSame([0, 0, 2], [$status->processing, $status->failed, $status->total]);
    }

    #[Test]
    public function anEnvelopeStartsPendingWithThreeRetries(): void
    {
        $now = new \DateTimeImmutable();
        $envelope = new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at($now), createdAt: $now);

        self::assertSame(
            [JobPriority::Normal, JobStatus::Pending, 0, 3, 0, null, null, [], []],
            [$envelope->priority, $envelope->status, $envelope->attempts, $envelope->maxRetries, $envelope->delaySeconds, $envelope->queueName, $envelope->batchId, $envelope->stamps, $envelope->context],
        );
    }

    #[Test]
    public function dispatchOptionsRefuseAnEmptyQueueName(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionCode(4025);
        $this->expectExceptionMessageMatches('/"queue"/');

        new DispatchOptions(queue: '');
    }

    #[Test]
    public function redisOptionsDefaultsAndLowestValues(): void
    {
        $defaults = new RedisDriverOptions();
        $lowest = new RedisDriverOptions(prefix: 'x', leaseSeconds: 1, batchTtlSeconds: 1);

        self::assertSame(['kc_queue:', 300, 604_800], [$defaults->prefix, $defaults->leaseSeconds, $defaults->batchTtlSeconds]);
        self::assertSame(['x', 1, 1], [$lowest->prefix, $lowest->leaseSeconds, $lowest->batchTtlSeconds]);
    }

    /** @param \Closure(): RedisDriverOptions $build */
    #[DataProvider('invalidRedisOptions')]
    #[Test]
    public function redisOptionsRefuseValuesOutOfRange(\Closure $build, string $field): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionCode(4001);
        $this->expectExceptionMessageMatches('/"' . $field . '"/');

        $build();
    }

    /** @return iterable<string, array{\Closure(): RedisDriverOptions, string}> */
    public static function invalidRedisOptions(): iterable
    {
        yield 'empty prefix' => [static fn() => new RedisDriverOptions(prefix: ''), 'prefix'];
        yield 'no lease' => [static fn() => new RedisDriverOptions(leaseSeconds: 0), 'leaseSeconds'];
        yield 'no batch lifetime' => [static fn() => new RedisDriverOptions(batchTtlSeconds: 0), 'batchTtlSeconds'];
    }
}
