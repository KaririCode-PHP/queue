<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Worker;

use KaririCode\AsyncPrimitives\Monitor\InMemoryMetricsCollector;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use KaririCode\Queue\Worker\FiberQueueWorker;
use KaririCode\Queue\Worker\JobFibers;
use PHPUnit\Framework\TestCase;

final class FiberQueueWorkerTest extends TestCase
{
    use ReadsMetrics;

    public function testEachJobRunsInsideAFiber(): void
    {
        $insideFiber = [];
        [$driver, $manager] = $this->queue(3, static function () use (&$insideFiber): void {
            $insideFiber[] = \Fiber::getCurrent() !== null;
        });

        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerConcurrency: 2, workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0));
        $worker->run(maxJobs: 3);

        self::assertSame([true, true, true], $insideFiber);
        self::assertSame(3, $worker->processedCount);
        self::assertSame(0, $driver->size('default'));
    }

    public function testCooperatingJobsInterleave(): void
    {
        $trace = [];
        $fibers = new JobFibers();
        [, $manager] = $this->queue(2, static function (JobEnvelope $envelope) use (&$trace, $fibers): void {
            $name = $envelope->job instanceof SampleJob ? $envelope->job->payload : '?';
            $trace[] = "{$name}:1";
            $fibers->cooperate();
            $trace[] = "{$name}:2";
        });

        (new FiberQueueWorker($manager, new QueueConfiguration(workerConcurrency: 2, workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0), null, $fibers))->run(maxJobs: 2);

        self::assertSame(['job-0:1', 'job-1:1', 'job-0:2', 'job-1:2'], $trace);
    }

    public function testBusyQueueIsNotThrottledByThePollInterval(): void
    {
        [$driver, $manager] = $this->queue(40);
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerConcurrency: 4, workerMinSleepMs: 200.0, workerMaxSleepMs: 200.0));

        $start = microtime(true);
        $worker->run(maxJobs: 40);

        self::assertSame(40, $worker->processedCount);
        self::assertSame(0, $driver->size('default'));
        self::assertLessThan(0.5, microtime(true) - $start, 'the old loop slept 200 ms per batch of 4: >= 1.8 s');
    }

    public function testForeignSuspensionFailsTheJobPermanentlyInsteadOfHoldingASlot(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver, telemetry: new QueueTelemetry(metrics: $metrics));
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function (): void {
            \Fiber::suspend('event-loop-suspension'); // what an EventLoop Suspension does
        }));
        $manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 5));

        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0), new QueueTelemetry(metrics: $metrics));
        $worker->run(maxJobs: 1);

        self::assertSame(1, $worker->failedCount);
        self::assertSame(0, $worker->activeFiberCount);
        self::assertCount(1, $driver->deadLettered, 'permanent: no retries');
        self::assertStringContainsString('cooperate()', (string) $driver->deadLettered[0]->failReason);
        self::assertSame(1, self::counter($metrics, 'queue.fiber_worker.foreign_suspension'));
    }

    public function testCooperateIsANoOpOutsideWorkerFibers(): void
    {
        $fibers = new JobFibers();
        $fibers->cooperate();

        $foreign = new \Fiber(static function () use ($fibers): string {
            $fibers->cooperate();

            return 'finished without suspending';
        });
        $foreign->start();

        self::assertTrue($foreign->isTerminated());
        self::assertSame('finished without suspending', $foreign->getReturn());
    }

    public function testDrainAbandonsJobsThatNeverFinish(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $fibers = new JobFibers();
        [, $manager] = $this->queue(1, static function () use ($fibers): void {
            while (true) {
                $fibers->cooperate();
            }
        });

        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0, workerDrainTimeoutSeconds: 0.05), new QueueTelemetry(metrics: $metrics), $fibers);
        $worker->run(maxJobs: 1);

        self::assertSame(0, $worker->processedCount);
        self::assertSame(0, $worker->activeFiberCount);
        self::assertSame(1, self::counter($metrics, 'queue.fiber_worker.abandoned'));
    }

    public function testSurvivesTransientDriverFaults(): void
    {
        [$driver, $manager, $handler] = $this->queue(1);
        $driver->popFailures = 2;

        (new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0)))->run(maxJobs: 1);

        self::assertSame(1, $handler->calls);
    }

    /**
     * @return array{FaultyDriver, JobQueue, ScriptedHandler}
     */
    private function queue(int $jobs, ?\Closure $onHandle = null): array
    {
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver);
        $handler = new ScriptedHandler(onHandle: $onHandle);
        $manager->registerHandler(SampleJob::class, $handler);

        for ($i = 0; $i < $jobs; ++$i) {
            $manager->dispatch(new SampleJob("job-{$i}"));
        }

        return [$driver, $manager, $handler];
    }

    public function testAnotherWorkersFibersDoNotCooperateHere(): void
    {
        $theirs = new JobFibers();
        $ran = [];
        [, $manager] = $this->queue(1, static function () use ($theirs, &$ran): void {
            $theirs->cooperate(); // not this worker's JobFibers: no suspension
            $ran[] = 'finished in one step';
        });

        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0));
        $worker->run(maxJobs: 1);

        self::assertSame(['finished in one step'], $ran);
        self::assertSame(1, $worker->processedCount);
        self::assertNotSame($theirs, $worker->jobFibers);
    }
}
