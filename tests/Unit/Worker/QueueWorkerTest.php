<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Worker;

use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Worker\QueueWorker;
use PHPUnit\Framework\TestCase;

final class QueueWorkerTest extends TestCase
{
    public function testRunStopsAfterMaxJobs(): void
    {
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 3);
        $worker = $this->worker($manager);

        $worker->run(maxJobs: 2);

        self::assertSame(2, $worker->processedCount);
        self::assertSame(2, $handler->calls);
        self::assertSame(1, $driver->size('default'));
        self::assertFalse($worker->isRunning());
    }

    public function testSurvivesTransientDriverFaults(): void
    {
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 1);
        $driver->popFailures = 3;
        $worker = $this->worker($manager);

        $worker->run(maxJobs: 1);

        self::assertSame(1, $handler->calls);
    }

    public function testStopRequestedByAJobEndsTheRunLoop(): void
    {
        $worker = null;
        [$driver, $manager, $handler] = $this->setUpQueue(jobs: 3, onHandle: static function () use (&$worker): void {
            $worker?->stop();
        });
        $worker = $this->worker($manager);

        $worker->run();

        self::assertSame(1, $handler->calls);
        self::assertSame(2, $driver->size('default'));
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
