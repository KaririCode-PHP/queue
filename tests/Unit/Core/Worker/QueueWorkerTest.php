<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Worker;

use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\InMemoryContextStorage;
use KaririCode\Queue\Tests\Fixture\RecordingEvents;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\ZeroBackoff;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueWorker::class)]
final class QueueWorkerTest extends TestCase
{
    use RequiresProgress;

    #[Test]
    public function runStopsAfterMaxJobs(): void
    {
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 3);
        $worker = $this->worker($manager);

        $worker->run(maxJobs: 2);

        self::assertSame(2, $worker->processedCount);
        self::assertSame(2, $handler->calls);
        self::assertSame(1, $driver->size('default'));
        self::assertFalse($worker->isRunning());
    }

    #[Test]
    public function survivesTransientDriverFaults(): void
    {
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 1);
        $driver->popFailures = 3;
        $worker = $this->worker($manager);

        $worker->run(maxJobs: 1);

        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function stopRequestedByAJobEndsTheRunLoop(): void
    {
        /** @var QueueWorker|null $worker set below, before the worker runs the job */
        $worker = null;
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 3, onHandle: static function () use (&$worker): void {
            $worker?->stop();
        });
        $worker = $this->worker($manager);

        // A broken stop must be observable as a second delivery, even without pcntl.
        // The unlimited run is exercised separately in withoutALimitTheWorkerRunsUntilStopped.
        $worker->run(maxJobs: 2);

        self::assertSame(1, $handler->calls);
        self::assertSame(2, $driver->size('default'));
    }

    #[Test]
    public function failedAttemptsAreCountedApartFromProcessedOnes(): void
    {
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver, backoff: new ZeroBackoff());
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));
        $manager->dispatch(new SampleJob('retried'), new DispatchOptions(maxRetries: 1));
        $manager->dispatch(new SampleJob('succeeds'));
        $worker = $this->worker($manager);

        $worker->run(maxJobs: 3);

        self::assertSame([3, 1], [$worker->processedCount, $worker->failedCount], 'one failed attempt, two successes');
        self::assertCount(2, $driver->acknowledged);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aWorkerOverItsMemoryLimitStopsAfterTheJobInHand(): void
    {
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 3);
        $worker = new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0, workerMemoryLimitMb: 1));

        $worker->run();

        self::assertSame(1, $handler->calls, 'the limit is checked after each job, never in the middle of one');
        self::assertSame(2, $driver->size('default'));
        self::assertFalse($worker->isRunning());
    }

    #[Test]
    public function aBusyQueueIsNotThrottledByThePollInterval(): void
    {
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 40);
        $worker = new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 200.0, workerMaxSleepMs: 200.0));

        $start = microtime(true);
        $worker->run(maxJobs: 40);

        self::assertSame(40, $handler->calls);
        self::assertSame(0, $driver->size('default'));
        self::assertLessThan(0.5, microtime(true) - $start, 'sleeping 200 ms after each job would take 8 s');
    }

    #[Test]
    public function maxJobsCountsTheJobsOfEachRun(): void
    {
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 5);
        $worker = $this->worker($manager);

        $worker->run(maxJobs: 2);
        $worker->run(maxJobs: 2);

        self::assertSame(4, $handler->calls);
        self::assertSame(4, $worker->processedCount, 'the counters keep the total');
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function aListenerThatThrowsDoesNotStopTheWorker(): void
    {
        [, $manager, $handler] = $this->setUpQueue(jobs: 1);
        $metrics = new InMemoryMetricsCollector();
        $events = new RecordingEvents(explode: true);
        $worker = new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0), new QueueTelemetry($metrics, $events));

        $worker->run(maxJobs: 1);

        self::assertSame(1, $handler->calls);
        self::assertSame(['started:default', 'stopped'], $events->calls);
        self::assertSame(2, (int) ($metrics->snapshot()->counters['queue.events.listener_error'] ?? 0));
    }

    #[Test]
    public function everyEmptyPollIsReported(): void
    {
        $events = new RecordingEvents();
        $driver = new FaultyDriver();
        $driver->popFailures = 2; // two polls find nothing, the third finds the job
        $manager = new JobQueue($driver);
        $manager->registerHandler(SampleJob::class, new ScriptedHandler());
        $manager->dispatch(new SampleJob());

        (new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0), new QueueTelemetry(events: $events)))->run(maxJobs: 1);

        self::assertSame(['started:default', 'empty', 'empty', 'stopped'], $events->calls);
    }

    #[Test]
    public function theWorkerIdNamesItsKind(): void
    {
        [, $manager] = $this->setUpQueue(jobs: 0);

        self::assertMatchesRegularExpression('/^worker-[0-9a-f]{8}$/', $this->worker($manager)->workerId);
    }

    #[Test]
    public function idlePollsBackOffFromTheMinimumInterval(): void
    {
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 1);
        $driver->popFailures = 3; // three empty polls: 10, 20 and 40 ms of sleep
        $worker = new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 10.0, workerMaxSleepMs: 1000.0, workerBackoffMultiplier: 2.0));

        $start = microtime(true);
        $worker->run(maxJobs: 1);
        $elapsed = microtime(true) - $start;

        self::assertSame(1, $handler->calls);
        self::assertGreaterThanOrEqual(0.065, $elapsed);
        self::assertLessThan(0.5, $elapsed);
    }

    #[Test]
    public function withoutALimitTheWorkerRunsUntilStopped(): void
    {
        /** @var QueueWorker|null $worker set below, before the worker runs a job */
        $worker = null;
        $runs = 0;
        [$driver, $manager] = $this->setUpQueue(jobs: 4, onHandle: static function () use (&$worker, &$runs): void {
            if (++$runs === 3) {
                $worker?->stop();
            }
        });
        $metrics = new InMemoryMetricsCollector();
        $worker = new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0), new QueueTelemetry($metrics));

        $worker->run();

        self::assertSame(3, $runs);
        self::assertSame(1, $driver->size('default'));
        $snapshot = $metrics->snapshot();
        self::assertSame([1, 1, 3], [$snapshot->counters['queue.worker.started'] ?? 0, $snapshot->counters['queue.worker.stopped'] ?? 0, $snapshot->gauges['queue.worker.jobs_processed'] ?? 0]);
    }

    #[Test]
    public function withoutListenersNothingCountsAsAListenerError(): void
    {
        [, $manager] = $this->setUpQueue(jobs: 1);
        $metrics = new InMemoryMetricsCollector();

        (new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0), new QueueTelemetry($metrics)))->run(maxJobs: 1);

        self::assertArrayNotHasKey('queue.events.listener_error', $metrics->snapshot()->counters);
    }

    #[Test]
    public function aListenerThatThrowsIsSurvivedWithoutMetrics(): void
    {
        [, $manager, $handler] = $this->setUpQueue(jobs: 1);

        (new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0), new QueueTelemetry(events: new RecordingEvents(explode: true))))->run(maxJobs: 1);

        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function eachJobLeavesAnEmptyContextBehind(): void
    {
        $storage = new InMemoryContextStorage();
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver, telemetry: new QueueTelemetry(context: $storage));
        $seen = [];
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function () use ($storage, &$seen): void {
            $seen[] = $storage->values === [];
            $storage->store(\stdClass::class, new \stdClass());
        }));
        $manager->dispatch(new SampleJob());
        $manager->dispatch(new SampleJob());

        (new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0)))->run(maxJobs: 2);

        self::assertSame([true, true], $seen, 'the second job did not see what the first stored');
        self::assertSame([], $storage->values);
    }

    /**
     * @return array{FaultyDriver, JobQueue, ScriptedHandler}
     */
    private function setUpQueue(int $jobs, ?\Closure $onHandle = null): array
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

    private function worker(JobQueue $manager): QueueWorker
    {
        return new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0));
    }
}
