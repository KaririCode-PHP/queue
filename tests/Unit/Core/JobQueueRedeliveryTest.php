<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\AsyncPrimitives\Contract\BackoffStrategy;
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\JobResult;
use KaririCode\Queue\Core\Middleware\DeduplicationMiddleware;
use KaririCode\Queue\Core\Worker\FiberQueueWorker;
use KaririCode\Queue\Core\Worker\JobFibers;
use KaririCode\Queue\Tests\Fixture\LeasedDriver;
use KaririCode\Queue\Tests\Fixture\ManualClock;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\RecordingEvents;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\ZeroBackoff;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** A lease that expires while the job still runs in the same process. */
#[CoversClass(JobQueue::class)]
#[CoversClass(DeduplicationMiddleware::class)]
#[CoversClass(FiberQueueWorker::class)]
final class JobQueueRedeliveryTest extends TestCase
{
    use ReadsMetrics;

    private ManualClock $clock;
    private LeasedDriver $driver;
    private InMemoryMetricsCollector $metrics;
    private RecordingEvents $events;
    private ?JobQueue $queue = null;

    protected function setUp(): void
    {
        $this->clock = new ManualClock();
        $this->driver = new LeasedDriver($this->clock);
        $this->metrics = new InMemoryMetricsCollector();
        $this->events = new RecordingEvents();
    }

    #[Test]
    public function aJobThatFailsAfterItsRedeliveryWasSkippedRunsAgain(): void
    {
        $fibers = new JobFibers();
        $handler = new ScriptedHandler(failuresBeforeSuccess: 1, onHandle: function () use ($fibers, &$handler): void {
            if ($handler?->calls === 1) {
                $this->expireLease();
                $fibers->cooperate(); // the worker takes the redelivery and skips it
            }
        });
        $queue = $this->queue($handler);
        $job = $queue->dispatch(new SampleJob());
        $worker = new FiberQueueWorker($queue, new QueueConfiguration(workerConcurrency: 2, workerMinSleepMs: 1.0, workerMaxSleepMs: 1.0), null, $fibers);

        $worker->run(maxJobs: 2);

        self::assertNotNull($this->driver->find('default', $job->id->value), 'the job is still in the store');

        $this->expireLease();
        $worker->run(maxJobs: 1);

        self::assertSame(2, $handler->calls);
        self::assertNull($this->driver->find('default', $job->id->value));
        self::assertSame(0, $this->driver->status('default')->failed);
    }

    #[Test]
    public function aJobThatSucceedsAfterItsRedeliveryWasSkippedRunsOnce(): void
    {
        $handler = $this->handlerThatIsRedelivered();
        $queue = $this->queue($handler);
        $job = $queue->dispatch(new SampleJob());

        $first = $queue->processNext();
        self::assertSame('ack_uncertain', $first?->ackStatus, 'the first delivery lost its lease');
        $this->expireLease();
        $second = $queue->processNext();
        self::assertTrue($second?->success);

        self::assertSame(1, $handler->calls);
        self::assertNull($this->driver->find('default', $job->id->value));
    }

    #[Test]
    public function aSkippedRedeliveryIsNeitherASuccessNorAFailureOfTheJob(): void
    {
        $handler = $this->handlerThatIsRedelivered($redelivery);
        $queue = $this->queue($handler);
        $job = $queue->dispatch(new SampleJob());

        $queue->processNext();

        self::assertSame([false, false, 'not_attempted'], [$redelivery?->success, $redelivery?->handlerSucceeded, $redelivery?->ackStatus]);
        self::assertSame(1, self::counter($this->metrics, 'queue.job.redelivery_deferred'));
        self::assertSame(0, self::counter($this->metrics, 'queue.job.completed'));
        self::assertSame(0, self::counter($this->metrics, 'queue.job.failed'));
        self::assertSame(['dispatched'], $this->events->calls);
        self::assertSame(1, $this->driver->find('default', $job->id->value)?->attempts, 'the expired lease spent an attempt, the skip none');
    }

    #[Test]
    public function aSkippedRedeliveryWaitsTheBackoffAndNeverLessThanOneSecond(): void
    {
        $queue = $this->queue($this->handlerThatIsRedelivered(), new ZeroBackoff());
        $queue->dispatch(new SampleJob());

        $queue->processNext();

        self::assertNull($queue->processNext(), 'a worker does not take it again at once');
        $this->clock->advance(1.0);
        self::assertNotNull($queue->processNext());
    }

    #[Test]
    public function aSkippedRedeliveryThatCannotBePushedBackKeepsItsLease(): void
    {
        $handler = $this->handlerThatIsRedelivered(beforeRedelivery: function (): void {
            $this->driver->failPush = true;
        });
        $queue = $this->queue($handler);
        $job = $queue->dispatch(new SampleJob());

        $queue->processNext();
        $this->driver->failPush = false;

        self::assertSame(1, self::counter($this->metrics, 'queue.driver.push_error'));
        self::assertSame(0, self::counter($this->metrics, 'queue.job.redelivery_deferred'));
        self::assertNotNull($this->driver->find('default', $job->id->value));
        $this->expireLease();
        self::assertTrue($queue->processNext()?->success, 'the lease expired and the job came back');
    }

    #[Test]
    public function aLogicalDuplicateOfARunningJobIsStillAcknowledged(): void
    {
        $handler = new ScriptedHandler(onHandle: function (): void {
            $this->queue?->processNext();
        });
        $queue = $this->queue($handler);
        $first = $queue->dispatch(new SampleJob());
        $second = $queue->dispatch(new SampleJob());
        foreach ([$first, $second] as $envelope) {
            $this->driver->push('default', $envelope->withStamp('dedup_key', 'invoice-42'));
        }

        $queue->processNext();

        self::assertSame(1, $handler->calls);
        self::assertSame(0, $this->driver->status('default')->total);
    }

    #[Test]
    public function withoutAMiddlewareThatSkipsItTheRedeliveryRuns(): void
    {
        $handler = $this->handlerThatIsRedelivered($redelivery);
        $queue = $this->queue($handler, deduplicate: false);
        $queue->dispatch(new SampleJob());

        $queue->processNext();

        self::assertSame(2, $handler->calls);
        self::assertTrue($redelivery?->success);
        self::assertSame(0, $this->driver->status('default')->total);
    }

    #[Test]
    public function aJobThatEndedIsNoLongerRunning(): void
    {
        $handler = new ScriptedHandler(failuresBeforeSuccess: 1);
        $queue = $this->queue($handler, new ZeroBackoff(), deduplicate: false);
        $queue->addMiddleware(new class implements JobMiddleware {
            private int $calls = 0;

            public function process(JobEnvelope $envelope, callable $next): void
            {
                if (++$this->calls === 1) {
                    $next($envelope);
                }
            }
        });
        $queue->dispatch(new SampleJob());

        $queue->processNext();

        self::assertTrue($queue->processNext()?->success, 'a skip with no other run in progress ends the job');
        self::assertSame(0, $this->driver->status('default')->total);
    }

    /**
     * A handler whose first run outlives its lease, so the same process takes
     * the job again before that run ends.
     */
    private function handlerThatIsRedelivered(?JobResult &$redelivery = null, ?\Closure $beforeRedelivery = null): ScriptedHandler
    {
        $handler = null;

        return $handler = new ScriptedHandler(onHandle: function () use (&$handler, &$redelivery, $beforeRedelivery): void {
            if ($handler?->calls === 1) {
                $this->expireLease();
                $beforeRedelivery?->__invoke();
                $redelivery = $this->queue?->processNext();
            }
        });
    }

    private function queue(ScriptedHandler $handler, ?BackoffStrategy $backoff = null, bool $deduplicate = true): JobQueue
    {
        $queue = new JobQueue($this->driver, null, new QueueTelemetry(metrics: $this->metrics, events: $this->events), $backoff);
        $queue->registerHandler(SampleJob::class, $handler);
        if ($deduplicate) {
            $queue->addMiddleware(new DeduplicationMiddleware(clock: $this->clock));
        }

        return $this->queue = $queue;
    }

    private function expireLease(): void
    {
        $this->clock->advance((float) LeasedDriver::LEASE_SECONDS);
    }
}
