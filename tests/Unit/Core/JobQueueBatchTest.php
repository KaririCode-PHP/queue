<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\DispatchedBatch;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Exception\PushFailedException;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\DispatchOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobQueue::class)]
#[CoversClass(DispatchedBatch::class)]
#[CoversClass(BatchProgress::class)]
final class JobQueueBatchTest extends TestCase
{
    #[Test]
    public function aBatchIsFollowedFromDispatchToItsEnd(): void
    {
        $queue = new JobQueue(new MemoryDriver());
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));

        $batch = $queue->dispatchBatch([new SampleJob(), new SampleJob()], new DispatchOptions(maxRetries: 0));

        self::assertCount(2, $batch->envelopes);
        self::assertSame([$batch->id, $batch->id], array_map(static fn(JobEnvelope $envelope): ?string => $envelope->batchId, $batch->envelopes));
        self::assertSame(2, $queue->batch($batch->id, $batch->queue)?->pending);

        $queue->processNext(); // fails with no retries left: dead-lettered
        $queue->processNext(); // succeeds

        $progress = $queue->batch($batch->id);
        self::assertNotNull($progress);
        self::assertSame([1, 1, true], [$progress->completed, $progress->failed, $progress->finished]);
        self::assertSame(1, $queue->status()->failed, 'status counts the dead letter instead of reporting 0');
    }

    #[Test]
    public function aBatchThatTheDriverCannotStoreIsADriverFailure(): void
    {
        $driver = new FaultyDriver();
        $queue = new JobQueue($driver);
        $refused = new \RuntimeException('connection refused');
        $driver->pushError = $refused;

        try {
            $queue->dispatchBatch([new SampleJob()]);
            self::fail('the driver refused the batch');
        } catch (DriverFailureException $e) {
            self::assertSame(4010, $e->getCode());
            self::assertSame($refused, $e->getPrevious(), 'the cause is chained');
        }

        $original = PushFailedException::onQueue('default', $refused);
        $driver->pushError = $original;

        try {
            $queue->dispatchBatch([new SampleJob()]);
            self::fail('the driver refused the batch');
        } catch (DriverFailureException $e) {
            self::assertSame($original, $e, 'a driver failure is not wrapped twice');
        }
    }
}
