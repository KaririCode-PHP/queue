<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Worker;

use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\FiberQueueWorker;
use KaririCode\Queue\Core\Worker\JobFibers;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FiberQueueWorker::class)]
#[CoversClass(JobFibers::class)]
final class FiberQueueWorkerTest extends TestCase
{
    use ReadsMetrics;

    #[Test]
    public function eachJobRunsInsideAFiber(): void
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

    #[Test]
    public function cooperatingJobsInterleave(): void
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

    #[Test]
    public function busyQueueIsNotThrottledByThePollInterval(): void
    {
        [$driver, $manager] = $this->queue(40);
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerConcurrency: 4, workerMinSleepMs: 200.0, workerMaxSleepMs: 200.0));

        $start = microtime(true);
        $worker->run(maxJobs: 40);

        self::assertSame(40, $worker->processedCount);
        self::assertSame(0, $driver->size('default'));
        self::assertLessThan(0.5, microtime(true) - $start, 'the old loop slept 200 ms per batch of 4: >= 1.8 s');
    }

    #[Test]
    public function foreignSuspensionFailsTheJobPermanentlyInsteadOfHoldingASlot(): void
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

    #[Test]
    public function cooperateIsANoOpOutsideWorkerFibers(): void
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

    #[Test]
    public function drainAbandonsJobsThatNeverFinish(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $fibers = new JobFibers();
        [, $manager] = $this->queue(1, static function () use ($fibers): void {
            for ($turn = 0; $turn < \PHP_INT_MAX; ++$turn) { // outlives any drain timeout
                $fibers->cooperate();
            }
        });

        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0, workerDrainTimeoutSeconds: 0.05), new QueueTelemetry(metrics: $metrics), $fibers);
        $worker->run(maxJobs: 1);

        self::assertSame(0, $worker->processedCount);
        self::assertSame(0, $worker->activeFiberCount);
        self::assertSame(1, self::counter($metrics, 'queue.fiber_worker.abandoned'));
    }

    #[Test]
    public function survivesTransientDriverFaults(): void
    {
        [$driver, $manager, $handler] = $this->queue(1);
        $driver->popFailures = 2;

        (new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0)))->run(maxJobs: 1);

        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function anotherWorkersFibersDoNotCooperateHere(): void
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

    #[Test]
    public function aJobCanStopTheWorker(): void
    {
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver);
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerConcurrency: 1, workerMinSleepMs: 200.0, workerMaxSleepMs: 200.0));
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: $worker->stop(...)));
        $manager->dispatch(new SampleJob('first'));
        $manager->dispatch(new SampleJob('second'));

        $start = microtime(true);
        $worker->run();

        self::assertLessThan(0.15, microtime(true) - $start, 'a cycle that took a job does not sleep');
        self::assertSame(1, $worker->processedCount);
        self::assertFalse($worker->isRunning());
        self::assertSame(1, $driver->size('default'), 'no job is taken after stop()');
    }

    #[Test]
    public function aFiberThatEndsInAnErrorIsCountedAndForgotten(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $storage = new class implements ContextStorage {
            #[\Override]
            public function find(string $type): ?object
            {
                return null;
            }

            #[\Override]
            public function store(string $type, object $value): void {}

            #[\Override]
            public function clear(): void
            {
                throw new \LogicException('the storage is broken');
            }
        };
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver, telemetry: new QueueTelemetry(context: $storage));
        $manager->registerHandler(SampleJob::class, new ScriptedHandler());
        $manager->dispatch(new SampleJob());
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0), new QueueTelemetry(metrics: $metrics));

        $worker->run(maxJobs: 1);

        self::assertSame(1, self::counter($metrics, 'queue.fiber_worker.fiber_error'));
        self::assertSame(0, self::counter($metrics, 'queue.fiber_worker.abandoned'), 'forgotten, not left to the drain');
        self::assertSame(0, $worker->activeFiberCount);
        self::assertSame(0, $worker->processedCount, 'the fiber ended before it counted the job');
        self::assertCount(1, $driver->acknowledged, 'the job itself was done');
    }

    #[Test]
    public function aFiberErrorWithNothingObservingStillEndsTheFiber(): void
    {
        $storage = new class implements ContextStorage {
            #[\Override]
            public function find(string $type): ?object
            {
                return null;
            }

            #[\Override]
            public function store(string $type, object $value): void {}

            #[\Override]
            public function clear(): void
            {
                throw new \LogicException('the storage is broken');
            }
        };
        $manager = new JobQueue(new FaultyDriver(), telemetry: new QueueTelemetry(context: $storage));
        $manager->registerHandler(SampleJob::class, new ScriptedHandler());
        $manager->dispatch(new SampleJob());
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0));

        $worker->run(maxJobs: 1);

        self::assertSame(0, $worker->activeFiberCount);
    }

    #[Test]
    public function aJobThatSuspendsAgainAfterItsFailureIsAbandoned(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver);
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function (): void {
            try {
                \Fiber::suspend('event-loop-suspension');
            } catch (\Throwable) {
                \Fiber::suspend('and again'); // swallows the failure and suspends once more
            }
        }));
        $manager->dispatch(new SampleJob());
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0), new QueueTelemetry(metrics: $metrics));

        $worker->run(maxJobs: 1);

        self::assertSame(1, self::counter($metrics, 'queue.fiber_worker.foreign_suspension'));
        self::assertSame(1, self::counter($metrics, 'queue.fiber_worker.abandoned'));
        self::assertSame([0, 0], [$worker->activeFiberCount, $worker->processedCount]);
        self::assertSame(1, $driver->status('default')->processing, 'left reserved: a driver with leases delivers it again');
    }

    #[Test]
    public function maxJobsCountsTheJobsOfEachRun(): void
    {
        [$driver, $manager, $handler] = $this->queue(5);
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerConcurrency: 1, workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0));

        $worker->run(maxJobs: 2);
        $worker->run(maxJobs: 2);

        self::assertSame(4, $handler->calls);
        self::assertSame(4, $worker->processedCount, 'the counters keep the total');
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function theWorkerIdNamesItsKind(): void
    {
        [, $manager] = $this->queue(0);

        self::assertMatchesRegularExpression('/^fiber-worker-[0-9a-f]{8}$/', (new FiberQueueWorker($manager))->workerId);
    }

    #[Test]
    public function idleCyclesBackOffFromTheMinimumInterval(): void
    {
        [$driver, $manager, $handler] = $this->queue(1);
        $driver->popFailures = 3; // three idle cycles: 10, 20 and 40 ms of sleep
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 10.0, workerMaxSleepMs: 1000.0, workerBackoffMultiplier: 2.0));

        $start = microtime(true);
        $worker->run(maxJobs: 1);
        $elapsed = microtime(true) - $start;

        self::assertSame(1, $handler->calls);
        self::assertGreaterThanOrEqual(0.065, $elapsed);
        self::assertLessThan(0.5, $elapsed);
    }

    #[Test]
    public function cooperatingJobsAreNotThrottledByThePollInterval(): void
    {
        $fibers = new JobFibers();
        /** @var FiberQueueWorker|null $worker set below, before the worker runs the job */
        $worker = null;
        [, $manager] = $this->queue(1, static function () use ($fibers, &$worker): void {
            for ($turn = 0; $turn < 20; ++$turn) {
                $fibers->cooperate();
            }
            $worker?->stop();
        });
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 200.0, workerMaxSleepMs: 200.0), null, $fibers);

        $start = microtime(true);
        $worker->run(); // the run loop, not the drain, resumes the job

        self::assertSame(1, $worker->processedCount);
        self::assertLessThan(0.5, microtime(true) - $start, 'resuming is work: twenty turns, no sleep');
    }

    #[Test]
    public function atConcurrencyOneJobsRunOneAfterAnotherUntilStopped(): void
    {
        $trace = [];
        $fibers = new JobFibers();
        /** @var FiberQueueWorker|null $worker set below, before the worker runs a job */
        $worker = null;
        [$driver, $manager] = $this->queue(3, static function (JobEnvelope $envelope) use (&$trace, &$worker, $fibers): void {
            $name = $envelope->job instanceof SampleJob ? $envelope->job->payload : '?';
            $trace[] = "{$name}:1";
            $fibers->cooperate();
            $trace[] = "{$name}:2";
            if ($name === 'job-1') {
                $worker?->stop();
            }
        });
        $metrics = new InMemoryMetricsCollector();
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerConcurrency: 1, workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0), new QueueTelemetry(metrics: $metrics), $fibers);

        $worker->run();

        self::assertSame(['job-0:1', 'job-0:2', 'job-1:1', 'job-1:2'], $trace);
        self::assertSame(1, $driver->size('default'));
        $snapshot = $metrics->snapshot();
        self::assertSame([1, 1, 2], [$snapshot->counters['queue.fiber_worker.started'] ?? 0, $snapshot->counters['queue.fiber_worker.stopped'] ?? 0, $snapshot->gauges['queue.fiber_worker.jobs_processed'] ?? 0]);
    }

    #[Test]
    public function theDrainLetsAYieldingJobFinish(): void
    {
        $fibers = new JobFibers();
        [, $manager] = $this->queue(1, static function () use ($fibers): void {
            for ($turn = 0; $turn < 3; ++$turn) {
                $fibers->cooperate();
            }
        });
        $metrics = new InMemoryMetricsCollector();
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0, workerDrainTimeoutSeconds: 1.0), new QueueTelemetry(metrics: $metrics), $fibers);

        $worker->run(maxJobs: 1); // the run stops once the job is taken; the drain finishes it

        self::assertSame(1, $worker->processedCount);
        self::assertArrayNotHasKey('queue.fiber_worker.abandoned', $metrics->snapshot()->counters);
    }

    #[Test]
    public function everyFailurePathWorksWithNothingObserving(): void
    {
        $fibers = new JobFibers();
        [$driver, $manager] = $this->queue(3, static function (JobEnvelope $envelope) use ($fibers): void {
            $name = $envelope->job instanceof SampleJob ? $envelope->job->payload : '?';
            match ($name) {
                'job-0' => \Fiber::suspend('foreign'), // fails permanently
                'job-1' => (static function (): void {
                    try {
                        \Fiber::suspend('foreign');
                    } catch (\Throwable) {
                        \Fiber::suspend('again'); // abandoned
                    }
                })(),
                default => (static function () use ($fibers): void {
                    for ($turn = 0; $turn < \PHP_INT_MAX; ++$turn) {
                        $fibers->cooperate(); // outlives the drain: abandoned
                    }
                })(),
            };
        });
        $worker = new FiberQueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0, workerDrainTimeoutSeconds: 0.05), null, $fibers);

        $worker->run(maxJobs: 3);

        self::assertSame([1, 0], [$worker->failedCount, $worker->activeFiberCount]);
        self::assertCount(1, $driver->deadLettered);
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
}
