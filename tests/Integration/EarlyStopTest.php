<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
use KaririCode\EventLoop\LoopDriver;
use KaririCode\Queue\Contract\ObservableWorker;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\FiberQueueWorker;
use KaririCode\Queue\Core\Worker\JobFibers;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Core\Worker\StopRequest;
use KaririCode\Queue\Integration\CancellationBridge;
use KaririCode\Queue\Integration\EventLoopWorker;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** A stop() that comes while the worker is not running. */
#[CoversClass(StopRequest::class)]
#[CoversClass(QueueWorker::class)]
#[CoversClass(FiberQueueWorker::class)]
#[CoversClass(EventLoopWorker::class)]
#[CoversClass(CancellationBridge::class)]
final class EarlyStopTest extends TestCase
{
    private FaultyDriver $driver;
    private JobQueue $queue;

    protected function setUp(): void
    {
        $this->driver = new FaultyDriver();
        $this->queue = new JobQueue($this->driver);
        $this->queue->registerHandler(SampleJob::class, new ScriptedHandler());
        for ($i = 0; $i < 3; ++$i) {
            $this->queue->dispatch(new SampleJob("job-{$i}"));
        }
    }

    /** @return iterable<string, array{class-string<ObservableWorker>}> */
    public static function workers(): iterable
    {
        yield 'blocking' => [QueueWorker::class];
        yield 'fibers' => [FiberQueueWorker::class];
        yield 'event loop' => [EventLoopWorker::class];
    }

    /** @param class-string<ObservableWorker> $kind */
    #[Test]
    #[DataProvider('workers')]
    public function aStopBeforeTheFirstRunEndsItBeforeAJobIsTaken(string $kind): void
    {
        [$worker, $run] = $this->worker($kind);

        $worker->stop();
        self::assertFalse($worker->isRunning());
        $run();

        self::assertSame(0, $worker->processedCount);
        self::assertSame(3, $this->driver->size('default'));
        self::assertFalse($worker->isRunning());
    }

    /** @param class-string<ObservableWorker> $kind */
    #[Test]
    #[DataProvider('workers')]
    public function aTokenCancelledBeforeTheBindStopsTheNextRun(string $kind): void
    {
        [$worker, $run] = $this->worker($kind);
        $source = new CancellationSource();
        $source->cancel();

        CancellationBridge::bind($worker, $source->token);
        $run();

        self::assertSame(0, $worker->processedCount);
    }

    /** @param class-string<ObservableWorker> $kind */
    #[Test]
    #[DataProvider('workers')]
    public function anEarlyStopEndsOneRunHoweverOftenItIsRepeated(string $kind): void
    {
        [$worker, $run] = $this->worker($kind);

        $worker->stop();
        $worker->stop();
        $run();
        $worker->stop();
        $run();

        self::assertSame(1, $worker->processedCount, 'the second run is an ordinary one');
    }

    /** @param class-string<ObservableWorker> $kind */
    #[Test]
    #[DataProvider('workers')]
    public function aStopAfterARunThatReachedItsLimitEndsTheNextOne(string $kind): void
    {
        [$worker, $run] = $this->worker($kind);

        $run();
        $worker->stop();
        $run();
        self::assertSame(1, $worker->processedCount);

        $run();
        self::assertSame(2, $worker->processedCount);
    }

    /** @param class-string<ObservableWorker> $kind */
    #[Test]
    #[DataProvider('workers')]
    public function aWorkerStoppedByAJobRunsAgainEvenWhenTheStopIsRepeated(string $kind): void
    {
        [$worker, $run] = $this->worker($kind);
        $this->queue->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: $worker->stop(...)));

        $run(2);
        self::assertSame(1, $worker->processedCount, 'the job stopped the run');
        $worker->stop();
        $run(2);

        self::assertSame(2, $worker->processedCount);
    }

    #[Test]
    public function aStopWhileTheLastJobsDrainEndsTheNextRun(): void
    {
        $fibers = new JobFibers();
        $worker = new FiberQueueWorker($this->queue, $this->configuration(), jobFibers: $fibers);
        $this->queue->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function () use ($fibers, $worker): void {
            $fibers->cooperate(); // resumed by the drain: maxJobs already ended the run
            $worker->stop();
        }));

        $worker->run(maxJobs: 1);
        $worker->run(maxJobs: 1);

        self::assertSame(1, $worker->processedCount);
    }

    /**
     * @param class-string<ObservableWorker> $kind
     *
     * @return array{ObservableWorker, \Closure(int=): void} the worker, and a run of it that ends by itself
     */
    private function worker(string $kind): array
    {
        if ($kind === EventLoopWorker::class) {
            $loop = new LoopDriver();
            $polling = new EventLoopWorker($loop, $this->queue, $this->configuration());

            return [$polling, static function (int $maxJobs = 1) use ($loop, $polling): void {
                $polling->start($maxJobs);
                $loop->run();
            }];
        }

        $worker = $kind === FiberQueueWorker::class
            ? new FiberQueueWorker($this->queue, $this->configuration())
            : new QueueWorker($this->queue, $this->configuration());

        return [$worker, static function (int $maxJobs = 1) use ($worker): void {
            $worker->run($maxJobs);
        }];
    }

    private function configuration(): QueueConfiguration
    {
        return new QueueConfiguration(workerConcurrency: 1, workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0);
    }
}
