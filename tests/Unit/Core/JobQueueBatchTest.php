<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Driver\MemoryDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\DispatchOptions;
use PHPUnit\Framework\TestCase;

final class JobQueueBatchTest extends TestCase
{
    public function testABatchIsFollowedFromDispatchToItsEnd(): void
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
}
