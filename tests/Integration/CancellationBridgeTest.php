<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\EventLoop\Cancellation\CancellationSource;
use KaririCode\Queue\Contract\Stoppable;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Integration\CancellationBridge;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Worker\QueueWorker;
use PHPUnit\Framework\TestCase;

final class CancellationBridgeTest extends TestCase
{
    public function testAlreadyCancelledTokenStopsImmediately(): void
    {
        $source = new CancellationSource();
        $source->cancel();
        $worker = $this->spy();

        CancellationBridge::bind($worker, $source->token);

        self::assertSame(1, $worker->stops);
    }

    public function testCancellationStopsTheBoundWorker(): void
    {
        $source = new CancellationSource();
        $worker = $this->spy();
        CancellationBridge::bind($worker, $source->token);

        self::assertSame(0, $worker->stops);
        $source->cancel();
        self::assertSame(1, $worker->stops);
    }

    public function testBlockingWorkerFinishesTheCurrentJobThenStops(): void
    {
        $source = new CancellationSource();
        $driver = new FaultyDriver();
        $manager = new JobQueue($driver);
        $handler = new ScriptedHandler(onHandle: static function () use ($source): void {
            $source->cancel();
        });
        $manager->registerHandler(SampleJob::class, $handler);
        $manager->dispatch(new SampleJob());
        $manager->dispatch(new SampleJob());

        $worker = new QueueWorker($manager, new QueueConfiguration(workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0));
        CancellationBridge::bind($worker, $source->token);
        $worker->run();

        self::assertSame(1, $handler->calls);
        self::assertSame(1, $driver->size('default'));
    }

    private function spy(): Stoppable
    {
        return new class implements Stoppable {
            public int $stops = 0;

            public function stop(): void
            {
                ++$this->stops;
            }

            public function isRunning(): bool
            {
                return $this->stops === 0;
            }
        };
    }
}
