<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\EventLoop\Contract\EventLoop;
use KaririCode\EventLoop\LoopDriver;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\FiberQueueWorker;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Integration\EventLoopWorker;
use KaririCode\Queue\Tests\Fixture\ContextProbeHandler;
use KaririCode\Queue\Tests\Fixture\CurrentTrace;
use KaririCode\Queue\Tests\Fixture\InMemoryContextStorage;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\TraceHeaderPropagator;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The dispatching context crosses to where the job runs, and no job's context
 * reaches the next one (ADR-016). Trace IDs are the W3C Trace Context examples.
 */
#[CoversClass(JobQueue::class)]
#[CoversClass(QueueTelemetry::class)]
final class ContextPropagationTest extends TestCase
{
    private const string TRACE_A = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    private const string TRACE_B = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private InMemoryContextStorage $storage;

    private JobQueue $queue;

    private ContextProbeHandler $handler;

    #[\Override]
    protected function setUp(): void
    {
        $this->storage = new InMemoryContextStorage();
        $this->queue = new JobQueue(new MemoryDriver(), telemetry: new QueueTelemetry(
            propagator: new TraceHeaderPropagator($this->storage),
            context: $this->storage,
        ));
        $this->handler = new ContextProbeHandler($this->storage);
        $this->queue->registerHandler(SampleJob::class, $this->handler);
    }

    #[Test]
    public function dispatchCapturesTheCurrentContext(): void
    {
        $this->storage->store(CurrentTrace::class, new CurrentTrace(self::TRACE_A));

        self::assertSame(['traceparent' => self::TRACE_A], $this->queue->dispatch(new SampleJob())->context);
    }

    #[Test]
    public function withoutAContextNothingIsCarried(): void
    {
        self::assertSame([], $this->queue->dispatch(new SampleJob())->context);
    }

    #[Test]
    public function aBatchCarriesTheContextItWasDispatchedIn(): void
    {
        $this->storage->store(CurrentTrace::class, new CurrentTrace(self::TRACE_A));

        $batch = $this->queue->dispatchBatch([new SampleJob(), new SampleJob()]);

        self::assertSame(
            [['traceparent' => self::TRACE_A], ['traceparent' => self::TRACE_A]],
            array_map(static fn(JobEnvelope $envelope): array => $envelope->context, $batch->envelopes),
        );
    }

    #[Test]
    public function eachJobRunsInTheContextItWasDispatchedIn(): void
    {
        $this->dispatchUnder(self::TRACE_A);
        $this->dispatchUnder(self::TRACE_B);

        (new QueueWorker($this->queue, new QueueConfiguration()))->run(maxJobs: 2);

        self::assertSame([self::TRACE_A, self::TRACE_B], $this->handler->seen);
    }

    #[Test]
    public function theWorkerClearsWhatAJobLeftBehind(): void
    {
        $this->dispatchUnder(self::TRACE_A);

        (new QueueWorker($this->queue, new QueueConfiguration()))->run(maxJobs: 1);

        self::assertSame([], $this->storage->values, 'neither the trace nor the tenant the job stored survive it');
    }

    #[Test]
    public function theFiberWorkerClearsInsideEachJobsFiber(): void
    {
        $this->dispatchUnder(self::TRACE_A);
        $this->dispatchUnder(self::TRACE_B);

        (new FiberQueueWorker($this->queue, new QueueConfiguration(workerConcurrency: 2)))->run(maxJobs: 2);

        self::assertEqualsCanonicalizing([self::TRACE_A, self::TRACE_B], $this->handler->seen);
        self::assertSame([], $this->storage->values);
    }

    #[Test]
    public function theEventLoopWorkerClearsAfterEachJob(): void
    {
        $this->dispatchUnder(self::TRACE_A);
        $loop = new LoopDriver();

        (new EventLoopWorker($loop, $this->queue, new QueueConfiguration(workerMinSleepMs: 1.0)))->start(maxJobs: 1);
        self::runLoop($loop);

        self::assertSame([self::TRACE_A], $this->handler->seen);
        self::assertSame([], $this->storage->values);
    }

    #[Test]
    public function runningAJobInlineLeavesTheScopeToTheCaller(): void
    {
        $this->dispatchUnder(self::TRACE_A);

        $this->queue->processNext();

        self::assertSame(self::TRACE_A, $this->storage->find(CurrentTrace::class)?->traceparent, 'JobQueue restores; only workers clear');
    }

    private function dispatchUnder(string $traceparent): void
    {
        $this->storage->store(CurrentTrace::class, new CurrentTrace($traceparent));
        $this->queue->dispatch(new SampleJob());
        $this->storage->clear(); // the dispatching request ends; the worker starts with nothing
    }

    private static function runLoop(EventLoop $loop): void
    {
        $guard = $loop->delay(5.0, static fn() => $loop->stop());
        $loop->unreference($guard);
        $loop->run();
    }
}
