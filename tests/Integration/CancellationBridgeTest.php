<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\EventLoop\Core\Cancellation\CancellationSource;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Integration\CancellationBridge;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\StopCounter;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CancellationBridge::class)]
final class CancellationBridgeTest extends TestCase
{
    #[Test]
    public function alreadyCancelledTokenStopsImmediately(): void
    {
        $source = new CancellationSource();
        $source->cancel();
        $worker = $this->spy();

        CancellationBridge::bind($worker, $source->token);

        self::assertSame(1, $worker->stops);
    }

    #[Test]
    public function cancellationStopsTheBoundWorker(): void
    {
        $source = new CancellationSource();
        $worker = $this->spy();
        CancellationBridge::bind($worker, $source->token);

        self::assertSame(0, $worker->stops);
        $source->cancel();
        self::assertSame(1, $worker->stops);
    }

    #[Test]
    public function blockingWorkerFinishesTheCurrentJobThenStops(): void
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

    private function spy(): StopCounter
    {
        return new StopCounter();
    }
}
