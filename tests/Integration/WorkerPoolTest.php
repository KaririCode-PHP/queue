<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\AsyncPrimitives\Core\Process\SignalHandler;
use KaririCode\EventLoop\LoopDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\GracefulShutdown;
use KaririCode\Queue\Core\Worker\WorkerPool;
use KaririCode\Queue\Integration\EventLoopWorker;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkerPool::class)]
#[CoversClass(GracefulShutdown::class)]
final class WorkerPoolTest extends TestCase
{
    #[Test]
    public function eventLoopWorkersOfSeveralQueuesShareOneLoopAndStopTogether(): void
    {
        $loop = new LoopDriver();
        $pool = new WorkerPool();
        $handled = 0;
        $manager = new JobQueue(new FaultyDriver());
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function () use ($pool, &$handled): void {
            if (++$handled === 2) {
                $pool->stopAll();
            }
        }));
        $manager->dispatch(new SampleJob(), new DispatchOptions(queue: 'mail'));
        $manager->dispatch(new SampleJob(), new DispatchOptions(queue: 'reports'));

        foreach (['mail', 'reports'] as $queue) {
            $worker = new EventLoopWorker($loop, $manager, new QueueConfiguration(name: $queue, workerMinSleepMs: 1.0));
            $pool->attach($worker);
            $worker->start();
        }

        $guard = $loop->delay(5.0, static fn() => $loop->stop());
        $loop->unreference($guard);
        $loop->run();

        self::assertSame(2, $handled);
        self::assertSame(2, $pool->workerCount);
        self::assertSame(0, $pool->runningCount);
        self::assertSame(2, $pool->totalProcessed);
        self::assertCount(2, array_unique($pool->workerIds));
    }

    #[RequiresFunction('posix_kill')]
    #[RequiresFunction('pcntl_signal')]
    #[Test]
    public function terminationSignalStopsEveryWorker(): void
    {
        $pool = new WorkerPool(new GracefulShutdown());
        $loop = new LoopDriver();
        $worker = new EventLoopWorker($loop, new JobQueue(new FaultyDriver()), new QueueConfiguration(workerMinSleepMs: 50.0));
        $pool->attach($worker);
        $worker->start();
        $pool->registerSignalHandlers();

        try {
            posix_kill(posix_getpid(), \SIGTERM);
            pcntl_signal_dispatch();

            self::assertSame(0, $pool->runningCount);
        } finally {
            pcntl_signal(\SIGTERM, \SIG_DFL);
        }
    }

    #[RequiresFunction('posix_kill')]
    #[RequiresFunction('pcntl_signal')]
    #[Test]
    public function theShutdownGivenIsTheOneRegistered(): void
    {
        $calls = [];
        $handler = (new SignalHandler())->on(\SIGTERM, static function () use (&$calls): void {
            $calls[] = 'the application';
        });
        $pool = new WorkerPool(new GracefulShutdown($handler));
        $worker = new EventLoopWorker(new LoopDriver(), new JobQueue(new FaultyDriver()), new QueueConfiguration(workerMinSleepMs: 50.0));
        $pool->attach($worker);
        $worker->start();
        $pool->registerSignalHandlers();

        try {
            posix_kill(posix_getpid(), \SIGTERM);
            pcntl_signal_dispatch();

            self::assertSame(['the application'], $calls, 'the pool listened through the given handler');
            self::assertSame(0, $pool->runningCount);
        } finally {
            pcntl_signal(\SIGTERM, \SIG_DFL);
        }
    }
}
