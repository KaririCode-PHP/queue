<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\EventLoop\LoopDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Exception\DriverException;
use KaririCode\Queue\Integration\PromiseDispatcher;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\TestCase;

final class PromiseDispatcherTest extends TestCase
{
    public function testResolvesWithTheEnvelopeOnceEnqueued(): void
    {
        $loop = new LoopDriver();
        $driver = new FaultyDriver();
        $dispatcher = new PromiseDispatcher(new JobQueue($driver), $loop);
        $captured = null;

        $dispatcher->dispatch(new SampleJob('hello'))->then(static function (JobEnvelope $envelope) use (&$captured): void {
            $captured = $envelope;
        });
        $loop->run();

        self::assertInstanceOf(JobEnvelope::class, $captured);
        self::assertSame(1, $driver->size('default'));
    }

    public function testRejectsWhenTheDriverFails(): void
    {
        $loop = new LoopDriver();
        $driver = new FaultyDriver();
        $driver->pushError = new \RuntimeException('connection refused');
        $dispatcher = new PromiseDispatcher(new JobQueue($driver), $loop);
        $caught = null;

        $dispatcher->dispatch(new SampleJob())->catch(static function (\Throwable $error) use (&$caught): void {
            $caught = $error;
        });
        $loop->run();

        self::assertInstanceOf(DriverException::class, $caught);
    }
}
