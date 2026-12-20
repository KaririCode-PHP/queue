<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Worker;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\FiberQueueWorker;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\InMemoryContextStorage;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(FiberQueueWorker::class)]
#[CoversClass(QueueWorker::class)]
final class WorkerContextCleanupTest extends TestCase
{
    use RequiresProgress;

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function telemetryFailureAfterTheHandlerCannotRetainJobState(bool $fiber): void
    {
        $driver = new FaultyDriver();
        (new JobQueue($driver))->dispatch(new SampleJob());
        $storage = new InMemoryContextStorage();
        $failure = new \RuntimeException('telemetry unavailable');
        $metrics = $this->createMock(MetricsCollector::class);
        $metrics->expects(self::once())->method('recordLatency')->with('queue.job.duration')->willThrowException($failure);
        $queue = new JobQueue($driver, telemetry: new QueueTelemetry(metrics: $metrics, context: $storage));
        $handler = new ScriptedHandler(onHandle: static function () use ($storage): void {
            $storage->store(SampleJob::class, new SampleJob());
        });
        $queue->registerHandler(SampleJob::class, $handler);
        $worker = $fiber ? new FiberQueueWorker($queue) : new QueueWorker($queue);
        try {
            $worker->run(maxJobs: 1);
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(1, $handler->calls);
        self::assertNull($storage->find(SampleJob::class));
    }
}
