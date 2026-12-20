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
use KaririCode\Queue\Tests\Fixture\IsolatesShutdownSignals;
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
    use IsolatesShutdownSignals;

    #[Test]
    public function eventLoopWorkersOfSeveralQueuesShareOneLoopAndStopTogether(): void
    {
        $loop = new LoopDriver();
        $pool = new WorkerPool();
        $handled = 0;
        $activeAfterStop = null;
        $manager = new JobQueue(new FaultyDriver());
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function () use ($pool, $loop, &$handled, &$activeAfterStop): void {
            if (++$handled === 2) {
                try {
                    $pool->stopAll();
                    $activeAfterStop = $pool->runningCount;
                } finally {
                    // A thrown stop is caught by JobQueue. Escape the loop even in that case.
                    if ($activeAfterStop !== 0) {
                        $loop->stop();
                    }
                }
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
        self::assertSame(0, $activeAfterStop, 'stopAll must stop every worker before returning');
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

        $this->signalSelf(\SIGTERM);
        pcntl_signal_dispatch();

        self::assertSame(0, $pool->runningCount);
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

        $this->signalSelf(\SIGTERM);
        pcntl_signal_dispatch();

        self::assertSame(['the application'], $calls, 'the pool listened through the given handler');
        self::assertSame(0, $pool->runningCount);
    }
}
