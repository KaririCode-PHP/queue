<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Event\JobDispatched;
use KaririCode\Queue\Event\JobFailed;
use KaririCode\Queue\Event\JobProcessed;
use KaririCode\Queue\Event\JobRetried;
use KaririCode\Queue\Event\WorkerStarted;
use KaririCode\Queue\Integration\EventDispatchBridge;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\RecordingDispatcher;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\ZeroBackoff;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventDispatchBridge::class)]
#[CoversClass(JobDispatched::class)]
#[CoversClass(JobFailed::class)]
#[CoversClass(JobProcessed::class)]
#[CoversClass(JobRetried::class)]
#[CoversClass(WorkerStarted::class)]
final class EventDispatchBridgeTest extends TestCase
{
    #[Test]
    public function everyLifecycleStepReachesThePsr14Dispatcher(): void
    {
        $dispatcher = new RecordingDispatcher();
        $bridge = new EventDispatchBridge($dispatcher);
        $manager = new JobQueue(new FaultyDriver(), telemetry: new QueueTelemetry(events: $bridge), backoff: new ZeroBackoff());
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));
        $manager->dispatch(new SampleJob(), new DispatchOptions(queue: 'mail', maxRetries: 1));

        (new QueueWorker($manager, new QueueConfiguration(name: 'mail', workerMinSleepMs: 1.0, workerMaxSleepMs: 2.0), new QueueTelemetry(events: $bridge)))->run(maxJobs: 2);

        self::assertSame(
            [JobDispatched::class, WorkerStarted::class, JobFailed::class, JobRetried::class, JobProcessed::class],
            array_map(static fn(object $event): string => $event::class, $dispatcher->events),
        );

        $started = $dispatcher->events[1];
        self::assertInstanceOf(WorkerStarted::class, $started);
        self::assertSame('mail', $started->queueName);
        $dispatched = $dispatcher->events[0];
        self::assertInstanceOf(JobDispatched::class, $dispatched);
        self::assertSame('mail', $dispatched->queueName);
    }

    #[Test]
    public function aStoppedWorkerAndAnEmptyQueueDispatchNothing(): void
    {
        $dispatcher = new RecordingDispatcher();
        $bridge = new EventDispatchBridge($dispatcher);

        $bridge->onWorkerStopped('worker-1');
        $bridge->onQueueEmpty('mail');

        self::assertSame([], $dispatcher->events, 'PSR-14 listeners get job and worker-start events only');
    }
}
