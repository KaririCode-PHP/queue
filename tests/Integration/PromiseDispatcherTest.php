<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\EventLoop\LoopDriver;
use KaririCode\Queue\Core\DispatchedBatch;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Integration\PromiseDispatcher;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PromiseDispatcher::class)]
final class PromiseDispatcherTest extends TestCase
{
    #[Test]
    public function resolvesWithTheEnvelopeOnceEnqueued(): void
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

    #[Test]
    public function rejectsWhenTheDriverFails(): void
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

        self::assertInstanceOf(DriverFailureException::class, $caught);
    }

    #[Test]
    public function aBatchResolvesWithWhatWasDispatched(): void
    {
        $loop = new LoopDriver();
        $driver = new FaultyDriver();
        $dispatcher = new PromiseDispatcher(new JobQueue($driver), $loop);
        $failing = new FaultyDriver();
        $failing->pushError = new \RuntimeException('connection refused');
        $batch = null;
        $error = null;

        $dispatcher->dispatchBatch([new SampleJob('a'), new SampleJob('b')])->then(static function (DispatchedBatch $dispatched) use (&$batch): void {
            $batch = $dispatched;
        });
        (new PromiseDispatcher(new JobQueue($failing), $loop))->dispatchBatch([new SampleJob()])->catch(static function (\Throwable $caught) use (&$error): void {
            $error = $caught;
        });
        $loop->run();

        self::assertInstanceOf(DispatchedBatch::class, $batch);
        self::assertCount(2, $batch->envelopes);
        self::assertSame(2, $driver->size('default'));
        self::assertInstanceOf(DriverFailureException::class, $error);
    }
}
