<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
use KaririCode\EventLoop\Integration\LoopMetricsBridge;
use KaririCode\EventLoop\LoopDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Integration\CancellationBridge;
use KaririCode\Queue\Integration\EventLoopWorker;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\InMemoryContextStorage;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventLoopWorker::class)]
final class EventLoopWorkerTest extends TestCase
{
    #[Test]
    public function collectorFailureDoesNotLeaveAnUnscheduledWorker(): void
    {
        $loop = new LoopDriver();
        [$driver, $queue] = $this->queue(1);
        $metrics = $this->createMock(MetricsCollector::class);
        $metrics->expects(self::exactly(2))->method('increment')->willThrowException(new \RuntimeException('counter offline'));
        $metrics->expects(self::once())->method('gauge')->willThrowException(new \RuntimeException('gauge offline'));
        $worker = new EventLoopWorker($loop, $queue, telemetry: new QueueTelemetry(metrics: $metrics));
        $worker->start(maxJobs: 1);
        $this->runLoop($loop);
        self::assertFalse($worker->isRunning());
        self::assertCount(1, $driver->acknowledged);
    }

    #[Test]
    public function processesJobsThenReleasesTheLoop(): void
    {
        $loop = new LoopDriver();
        [, $manager, $handler] = $this->queue(jobs: 3);
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));

        $worker->start(maxJobs: 3);
        $this->runLoop($loop);

        self::assertSame(3, $handler->calls);
        self::assertSame(3, $worker->processedCount);
        self::assertFalse($worker->isRunning());
    }

    #[Test]
    public function startIsIdempotent(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $loop = new LoopMetricsBridge(new LoopDriver(), $metrics);
        [, $manager] = $this->queue(jobs: 0);
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 50.0));

        $worker->start();
        $worker->start();
        self::assertSame(1, $metrics->snapshot()->gauges['eventloop.timer.active'] ?? null, 'a second start() must not create a second poll chain');

        $worker->stop();
        self::assertSame(0, $metrics->snapshot()->gauges['eventloop.timer.active'] ?? null);
    }

    #[Test]
    public function stopRequestedFromInsideAJobIsHonoured(): void
    {
        $loop = new LoopDriver();
        $source = new CancellationSource();
        [$driver, $manager, $handler] = $this->queue(jobs: 3, onHandle: static function () use ($source): void {
            $source->cancel();
        });
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));
        CancellationBridge::bind($worker, $source->token);

        $worker->start();
        $this->runLoop($loop);

        self::assertSame(1, $handler->calls);
        self::assertFalse($worker->isRunning());
        self::assertSame(2, $driver->size('default'));
    }

    #[Test]
    public function stopCalledByTheJobItselfEndsThePollChain(): void
    {
        $loop = new LoopDriver();
        /** @var EventLoopWorker|null $worker set below, before the loop runs the job */
        $worker = null;
        [$driver, $manager, $handler] = $this->queue(jobs: 3, onHandle: static function () use (&$worker): void {
            $worker?->stop();
        });
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));

        $worker->start();
        $this->runLoop($loop);

        self::assertSame(1, $handler->calls, 'no poll may be scheduled after stop()');
        self::assertSame(2, $driver->size('default'));
    }

    #[Test]
    public function jobCanAwaitAnEventLoopSuspension(): void
    {
        $loop = new LoopDriver();
        $received = null;
        [, $manager, $handler] = $this->queue(jobs: 1, onHandle: static function () use ($loop, &$received): void {
            $suspension = $loop->createSuspension();
            $loop->delay(0.01, static fn() => $suspension->resume('io-ready'));
            $received = $suspension->suspend();
        });
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));

        $worker->start(maxJobs: 1);
        $this->runLoop($loop);

        self::assertSame('io-ready', $received);
        self::assertSame(0, $worker->failedCount);
    }

    #[Test]
    public function driverFaultsDoNotBreakThePollChain(): void
    {
        $loop = new LoopDriver();
        [$driver, $manager, $handler] = $this->queue(jobs: 1);
        $driver->popFailures = 2;
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));

        $worker->start(maxJobs: 1);
        $this->runLoop($loop);

        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function aStopAndStartWhileAJobWaitsKeepsOnePollChain(): void
    {
        $driver = new LoopDriver();
        $metrics = new InMemoryMetricsCollector();
        $loop = new LoopMetricsBridge($driver, $metrics); // counts the worker's timers only
        $suspension = null;
        [, $manager, $handler] = $this->queue(jobs: 1, onHandle: static function () use ($loop, &$suspension): void {
            $suspension = $loop->createSuspension();
            $suspension->suspend(); // the job waits on the loop
        });
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 5.0, workerMaxSleepMs: 5.0));
        $timers = null;

        $worker->start();
        $driver->delay(0.02, static function () use ($worker): void {
            $worker->stop();
            $worker->start(); // a new chain while the job still waits
        });
        $driver->delay(0.04, static function () use (&$suspension): void {
            $suspension?->resume(); // the job ends; its chain must not go on
        });
        $driver->delay(0.08, static function () use ($worker, $metrics, &$timers): void {
            $timers = $metrics->snapshot()->gauges['eventloop.timer.active'] ?? null;
            $worker->stop();
        });
        $this->runLoop($driver);

        self::assertSame(1, $handler->calls);
        self::assertSame(1, $timers, 'one poll chain, so one timer pending');
    }

    #[Test]
    public function stopIsIdempotent(): void
    {
        $metrics = new InMemoryMetricsCollector();
        [, $manager] = $this->queue(jobs: 0);
        $worker = new EventLoopWorker(new LoopDriver(), $manager, new QueueConfiguration(workerMinSleepMs: 50.0), new QueueTelemetry(metrics: $metrics));

        $worker->stop(); // never started
        $worker->start();
        $worker->stop();
        $worker->stop();

        self::assertSame(1, $metrics->snapshot()->counters['queue.evloop_worker.stopped'] ?? null);
        self::assertFalse($worker->isRunning());
    }

    #[Test]
    public function aRunThatItsLastJobStopsIsReportedOnce(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $loop = new LoopDriver();
        /** @var EventLoopWorker|null $worker set below, before the loop runs the job */
        $worker = null;
        [, $manager] = $this->queue(jobs: 1, onHandle: static function () use (&$worker): void {
            $worker?->stop();
        });
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0), new QueueTelemetry(metrics: $metrics));

        $worker->start(maxJobs: 1);
        $this->runLoop($loop);

        self::assertSame(1, $worker->processedCount);
        self::assertSame(1, $metrics->snapshot()->counters['queue.evloop_worker.stopped'] ?? null);
    }

    #[Test]
    public function failedJobsAreCountedApartFromProcessedOnes(): void
    {
        $loop = new LoopDriver();
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver);
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));
        $manager->dispatch(new SampleJob('fails'), new DispatchOptions(maxRetries: 0));
        $manager->dispatch(new SampleJob('succeeds'));
        $manager->dispatch(new SampleJob('succeeds too'));
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));

        $worker->start(maxJobs: 3);
        $this->runLoop($loop);

        self::assertSame([3, 1], [$worker->processedCount, $worker->failedCount]);
        self::assertCount(1, $driver->deadLettered);
    }

    #[Test]
    public function aBusyQueueIsNotThrottledByThePollInterval(): void
    {
        $loop = new LoopDriver();
        [$driver, $manager, $handler] = $this->queue(jobs: 20);
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 200.0, workerMaxSleepMs: 200.0));

        $start = microtime(true);
        $worker->start(maxJobs: 20);
        $this->runLoop($loop);

        self::assertSame(20, $handler->calls);
        self::assertSame(0, $driver->size('default'));
        self::assertLessThan(0.5, microtime(true) - $start, 'a 200 ms timer after each job would take 4 s');
    }

    #[Test]
    public function maxJobsCountsTheJobsOfEachStart(): void
    {
        $loop = new LoopDriver();
        [$driver, $manager, $handler] = $this->queue(jobs: 5);
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));

        $worker->start(maxJobs: 2);
        $this->runLoop($loop);
        $worker->start(maxJobs: 2);
        $this->runLoop($loop);

        self::assertSame(4, $handler->calls);
        self::assertSame(4, $worker->processedCount, 'the counters keep the total');
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function theWorkerIdNamesItsKind(): void
    {
        [, $manager] = $this->queue(jobs: 0);

        self::assertMatchesRegularExpression('/^evloop-worker-[0-9a-f]{8}$/', (new EventLoopWorker(new LoopDriver(), $manager))->workerId);
    }

    #[Test]
    public function itConsumesTheQueueItIsConfiguredFor(): void
    {
        $loop = new LoopDriver();
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver);
        $handler = new ScriptedHandler();
        $manager->registerHandler(SampleJob::class, $handler);
        $manager->dispatch(new SampleJob(), new DispatchOptions(queue: 'mail'));
        $manager->dispatch(new SampleJob());
        $metrics = new InMemoryMetricsCollector();
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(name: 'mail', workerMinSleepMs: 1.0), new QueueTelemetry(metrics: $metrics));

        $worker->start(maxJobs: 1);
        $this->runLoop($loop);

        self::assertSame([0, 1], [$driver->size('mail'), $driver->size('default')]);
        $snapshot = $metrics->snapshot();
        self::assertSame([1, 1, 1], [$snapshot->counters['queue.evloop_worker.started'] ?? 0, $snapshot->counters['queue.evloop_worker.stopped'] ?? 0, $snapshot->gauges['queue.evloop_worker.processed'] ?? 0]);
    }

    #[Test]
    public function idlePollsBackOffFromTheMinimumInterval(): void
    {
        $loop = new LoopDriver();
        [$driver, $manager, $handler] = $this->queue(jobs: 1);
        $driver->popFailures = 3; // three empty polls: 40, 80 and 160 ms apart
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 40.0, workerMaxSleepMs: 1000.0, workerBackoffMultiplier: 2.0));

        $start = microtime(true);
        $worker->start(maxJobs: 1);
        $this->runLoop($loop);
        $elapsed = microtime(true) - $start;

        self::assertSame(1, $handler->calls);
        self::assertGreaterThanOrEqual(0.27, $elapsed);
        self::assertLessThan(1.0, $elapsed);
    }

    #[Test]
    public function withoutALimitTheWorkerRunsUntilStopped(): void
    {
        $loop = new LoopDriver();
        $runs = 0;
        /** @var EventLoopWorker|null $worker set below, before the loop runs a job */
        $worker = null;
        [$driver, $manager] = $this->queue(jobs: 4, onHandle: static function () use (&$worker, &$runs): void {
            if (++$runs === 3) {
                $worker?->stop();
            }
        });
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));

        $worker->start();
        $this->runLoop($loop);

        self::assertSame(3, $runs);
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function eachJobLeavesAnEmptyContextBehind(): void
    {
        $loop = new LoopDriver();
        $storage = new InMemoryContextStorage();
        $manager = new JobQueue(new FaultyDriver(), telemetry: new QueueTelemetry(context: $storage));
        $seen = [];
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function () use ($storage, &$seen): void {
            $seen[] = $storage->values === [];
            $storage->store(\stdClass::class, new \stdClass());
        }));
        $manager->dispatch(new SampleJob());
        $manager->dispatch(new SampleJob());

        (new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0)))->start(maxJobs: 2);
        $this->runLoop($loop);

        self::assertSame([true, true], $seen);
        self::assertSame([], $storage->values);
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
            $manager->dispatch(new SampleJob());
        }

        return [$driver, $manager, $handler];
    }

    private function runLoop(EventLoop $loop): void
    {
        // Safety net: an unreferenced watcher never keeps the loop alive by itself
        $guard = $loop->delay(5.0, static fn() => $loop->stop());
        $loop->unreference($guard);
        $loop->run();
    }
}
