<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Event\JobDispatched;
use KaririCode\Queue\Event\JobFailed;
use KaririCode\Queue\Event\JobProcessed;
use KaririCode\Queue\Event\JobRetried;
use KaririCode\Queue\Event\WorkerStarted;
use KaririCode\Queue\Integration\EventDispatchBridge;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\ZeroBackoff;
use KaririCode\Queue\Worker\QueueWorker;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

final class EventDispatchBridgeTest extends TestCase
{
    public function testEveryLifecycleStepReachesThePsr14Dispatcher(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<object> */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };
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
    }
}
