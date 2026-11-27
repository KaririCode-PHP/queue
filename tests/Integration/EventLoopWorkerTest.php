<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\AsyncPrimitives\Monitor\InMemoryMetricsCollector;
use KaririCode\EventLoop\Cancellation\CancellationSource;
use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\Integration\LoopMetricsBridge;
use KaririCode\EventLoop\LoopDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Integration\CancellationBridge;
use KaririCode\Queue\Integration\EventLoopWorker;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use PHPUnit\Framework\TestCase;

final class EventLoopWorkerTest extends TestCase
{
    public function testProcessesJobsThenReleasesTheLoop(): void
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

    public function testStartIsIdempotent(): void
    {
        $loop = new LoopMetricsBridge(new LoopDriver(), new InMemoryMetricsCollector());
        [, $manager] = $this->queue(jobs: 0);
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 50.0));

        $worker->start();
        $worker->start();
        self::assertSame(1, $loop->activeTimers, 'a second start() must not create a second poll chain');

        $worker->stop();
        self::assertSame(0, $loop->activeTimers);
    }

    public function testStopRequestedFromInsideAJobIsHonoured(): void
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

    public function testStopCalledByTheJobItselfEndsThePollChain(): void
    {
        $loop = new LoopDriver();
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

    public function testJobCanAwaitAnEventLoopSuspension(): void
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

    public function testDriverFaultsDoNotBreakThePollChain(): void
    {
        $loop = new LoopDriver();
        [$driver, $manager, $handler] = $this->queue(jobs: 1);
        $driver->popFailures = 2;
        $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(workerMinSleepMs: 1.0));

        $worker->start(maxJobs: 1);
        $this->runLoop($loop);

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
