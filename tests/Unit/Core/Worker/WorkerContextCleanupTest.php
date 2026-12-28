<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Worker;

use KaririCode\AsyncPrimitives\Contract\BackoffStrategy;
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
use PHPUnit\Framework\Attributes\Group;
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
    public function collectorFailureDoesNotPreventStartOrShutdown(bool $fiber): void
    {
        $metrics = $this->createMock(MetricsCollector::class);
        $metrics->expects(self::exactly(2))->method('increment')->willThrowException(new \RuntimeException('counter offline'));
        $metrics->expects(self::once())->method('gauge')->willThrowException(new \RuntimeException('gauge offline'));
        $telemetry = new QueueTelemetry(metrics: $metrics);
        $driver = new FaultyDriver();
        $queue = new JobQueue($driver);
        $queue->registerHandler(SampleJob::class, new ScriptedHandler());
        $queue->dispatch(new SampleJob());
        $worker = $fiber ? new FiberQueueWorker($queue, telemetry: $telemetry) : new QueueWorker($queue, telemetry: $telemetry);
        $worker->run(maxJobs: 1);
        self::assertFalse($worker->isRunning());
        self::assertSame(1, $worker->processedCount);
        self::assertCount(1, $driver->acknowledged);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    #[Group('fail-closed')]
    public function telemetryFailureAfterTheHandlerCannotRetainJobState(bool $fiber): void
    {
        $driver = new FaultyDriver();
        (new JobQueue($driver))->dispatch(new SampleJob());
        $storage = new InMemoryContextStorage();
        $metrics = $this->createMock(MetricsCollector::class);
        $metrics->expects(self::once())->method('recordLatency')->with('queue.job.duration')->willThrowException(new \RuntimeException('telemetry unavailable'));
        $queue = new JobQueue($driver, telemetry: new QueueTelemetry(metrics: $metrics, context: $storage));
        $handler = new ScriptedHandler(onHandle: static function () use ($storage): void {
            $storage->store(SampleJob::class, new SampleJob());
        });
        $queue->registerHandler(SampleJob::class, $handler);
        $worker = $fiber ? new FiberQueueWorker($queue) : new QueueWorker($queue);
        $worker->run(maxJobs: 1);
        self::assertSame(1, $worker->processedCount);
        self::assertSame(0, $worker->failedCount);
        self::assertCount(1, $driver->acknowledged);
        self::assertSame(1, $handler->calls);
        self::assertNull($storage->find(SampleJob::class));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    #[Group('fail-closed')]
    public function anUnexpectedBackoffFailureStillClearsTheJobContext(bool $fiber): void
    {
        $driver = new FaultyDriver();
        $storage = new InMemoryContextStorage();
        $failure = new \RuntimeException('backoff unavailable');
        $backoff = $this->createMock(BackoffStrategy::class);
        $backoff->expects(self::once())->method('calculateDelay')->willThrowException($failure);
        $queue = new JobQueue($driver, telemetry: new QueueTelemetry(context: $storage), backoff: $backoff);
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1, onHandle: static function () use ($storage): void {
            $storage->store(SampleJob::class, new SampleJob());
        }));
        $queue->dispatch(new SampleJob());
        $worker = $fiber ? new FiberQueueWorker($queue) : new QueueWorker($queue);
        try {
            $worker->run(maxJobs: 1);
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame([], $driver->acknowledged);
        self::assertNull($storage->find(SampleJob::class));
    }
}
