<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\AsyncPrimitives\Core\Retry\FixedBackoff;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\JobResult;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\RecordingEvents;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\ZeroBackoff;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What JobQueue reports while it works, which queue it acts on when one is
 * named, and that it works the same with nothing observing it.
 */
#[CoversClass(JobQueue::class)]
final class JobQueueObservabilityTest extends TestCase
{
    use ReadsMetrics;

    #[Test]
    public function everyStepIsCountedAndTimed(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $driver = new FaultyDriver();
        $queue = new JobQueue($driver, telemetry: new QueueTelemetry(metrics: $metrics), backoff: new ZeroBackoff());
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));
        $queue->dispatch(new SampleJob('fails'), new DispatchOptions(maxRetries: 0));
        $queue->dispatchBatch([new SampleJob('a'), new SampleJob('b')]);

        $queue->processNext(); // fails with no retry left: dead-lettered
        $queue->processNext(); // succeeds

        $snapshot = $metrics->snapshot();
        self::assertSame(
            ['queue.dispatched' => 1, 'queue.batch_dispatched' => 1, 'queue.job.failed' => 1, 'queue.job.dead_letter' => 1, 'queue.job.completed' => 1],
            array_intersect_key($snapshot->counters, array_flip(['queue.dispatched', 'queue.batch_dispatched', 'queue.job.failed', 'queue.job.dead_letter', 'queue.job.completed'])),
        );
        self::assertSame(2, $snapshot->gauges['queue.batch_size'] ?? null);
        self::assertSame(1, $metrics->tracker('queue.dispatch.duration')?->count());
        self::assertSame(2, $metrics->tracker('queue.job.duration')?->count(), 'the failure and the success');

        foreach (['queue.dispatch.duration', 'queue.job.duration'] as $latency) {
            self::assertGreaterThanOrEqual(0.0, $snapshot->latencies[$latency] ?? -1.0);
            self::assertLessThan(1000.0, $snapshot->latencies[$latency] ?? 1000.0, 'milliseconds, not nanoseconds');
        }
    }

    #[Test]
    public function everyJobOfABatchIsAnnounced(): void
    {
        $events = new RecordingEvents();
        $queue = new JobQueue(new FaultyDriver(), telemetry: new QueueTelemetry(events: $events));

        $queue->dispatchBatch([new SampleJob('a'), new SampleJob('b'), new SampleJob('c')]);

        self::assertSame(['dispatched', 'dispatched', 'dispatched'], $events->calls);
    }

    #[Test]
    public function withoutListenersNothingCountsAsAListenerError(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $queue = new JobQueue(new FaultyDriver(), telemetry: new QueueTelemetry(metrics: $metrics));
        $queue->registerHandler(SampleJob::class, new ScriptedHandler());

        $queue->dispatch(new SampleJob());
        $queue->processNext();

        self::assertSame(0, self::counter($metrics, 'queue.events.listener_error'));
    }

    #[Test]
    public function everyFaultPathWorksWithNothingObserving(): void
    {
        $driver = new FaultyDriver();
        $queue = new JobQueue($driver, backoff: new ZeroBackoff());
        $handler = new ScriptedHandler(failuresBeforeSuccess: \PHP_INT_MAX);
        $queue->registerHandler(SampleJob::class, $handler);

        $driver->popFailures = 1;
        $nothing = $queue->processNext();
        self::assertNull($nothing, 'a failed pop is no work');

        $queue->dispatch(new SampleJob('retried'), new DispatchOptions(maxRetries: 1));
        $driver->pushError = new \RuntimeException('down');
        $results = [$queue->processNext()]; // the retry push fails, so it is dead-lettered
        $driver->pushError = null;
        $queue->dispatch(new SampleJob('out of retries'), new DispatchOptions(maxRetries: 0));
        $results[] = $queue->processNext(); // dead-lettered at once

        $permanent = new JobQueue($driver);
        $permanent->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function (): void {
            throw PermanentFailureException::ofJob('j', new \LogicException('bad input'));
        }));
        $permanent->dispatch(new SampleJob('permanent'));
        $results[] = $permanent->processNext();

        $driver->failDeadLetter = true;
        $permanent->dispatch(new SampleJob('lost dead letter'));
        $results[] = $permanent->processNext();
        $driver->failDeadLetter = false;

        $driver->failAcknowledge = true;
        $events = new RecordingEvents(explode: true);
        $quiet = new JobQueue($driver, telemetry: new QueueTelemetry(events: $events));
        $quiet->registerHandler(SampleJob::class, new ScriptedHandler());
        $quiet->dispatch(new SampleJob('acknowledgement lost'));
        $results[] = $quiet->processNext(); // the handler succeeded, but the ACK is uncertain
        self::assertNotContains('processed', $events->calls);
        $quiet->clearContext(); // no context storage: nothing to clear

        self::assertSame([false, false, false, false, false], array_map(static fn(?JobResult $result): ?bool => $result?->success, $results));

        self::assertCount(3, $driver->deadLettered, 'the failed retry push, the job out of retries and the permanent failure; the lost write is not');
    }

    #[Test]
    public function aNamedQueueIsUsedThroughout(): void
    {
        $queue = new JobQueue(new MemoryDriver()); // counts batches, which FaultyDriver does not
        $queue->registerHandler(SampleJob::class, new ScriptedHandler());

        $batch = $queue->dispatchBatch([new SampleJob('a'), new SampleJob('b')], new DispatchOptions(queue: 'mail', priority: JobPriority::High));
        $queue->dispatch(new SampleJob('c'), new DispatchOptions(queue: 'mail'));

        self::assertSame('mail', $batch->queue);
        self::assertSame([JobPriority::High, JobPriority::High], array_map(static fn($envelope) => $envelope->priority, $batch->envelopes));
        self::assertSame([3, 0], [$queue->status('mail')->pending, $queue->status()->pending]);
        self::assertSame(2, $queue->batch($batch->id, 'mail')?->pending);
        self::assertNull($queue->batch($batch->id), 'the default queue has no such batch');
        self::assertTrue($queue->processNext('mail')?->success);
        self::assertNotNull($queue->tryPop('mail'));
        self::assertNull($queue->tryPop());
    }

    #[Test]
    public function withoutOptionsAJobIsNotDelayed(): void
    {
        $queue = new JobQueue(new FaultyDriver());

        self::assertSame(0, $queue->dispatch(new SampleJob())->delaySeconds);
        self::assertSame([0], array_map(static fn($envelope) => $envelope->delaySeconds, $queue->dispatchBatch([new SampleJob()])->envelopes));
    }

    /** @return iterable<string, array{int, int}> */
    public static function backoffDelays(): iterable
    {
        yield 'a whole second' => [1000, 1];
        yield 'a fraction rounds up' => [1200, 2];
        yield 'just past two seconds' => [2001, 3];
    }

    #[DataProvider('backoffDelays')]
    #[Test]
    public function retryDelaysRoundUpToWholeSeconds(int $delayMs, int $seconds): void
    {
        $events = new RecordingEvents();
        $queue = new JobQueue(new FaultyDriver(), telemetry: new QueueTelemetry(events: $events), backoff: new FixedBackoff($delayMs));
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));
        $envelope = $queue->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 1));

        $queue->processNext();

        self::assertSame(['dispatched', 'failed', "retried:{$seconds}"], $events->calls);
        self::assertSame($seconds, $queue->driver->find('default', $envelope->id->value)?->delaySeconds);
    }

    #[Test]
    public function theDeadLetterCarriesTheReasonTheJobFailedWith(): void
    {
        $driver = new FaultyDriver();
        $queue = new JobQueue($driver);
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function (): void {
            throw new \RuntimeException('the printer is on fire');
        }));
        $queue->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 0));

        $queue->processNext();

        self::assertSame(['the printer is on fire'], $driver->deadLetterReasons);
    }
}
