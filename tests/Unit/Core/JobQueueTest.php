<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\Contract\Exception\ResourceExhausted;
use KaririCode\Queue\Contract\JobMiddleware;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\JobResult;
use KaririCode\Queue\Core\Middleware\RetryMiddleware;
use KaririCode\Queue\Core\QueueMetrics;
use KaririCode\Queue\Enum\JobPriority;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\PushFailedException;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\RecordingEvents;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\ZeroBackoff;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobQueue::class)]
#[CoversClass(JobResult::class)]
#[CoversClass(QueueMetrics::class)]
#[CoversClass(DispatchOptions::class)]
final class JobQueueTest extends TestCase
{
    use ReadsMetrics;

    private FaultyDriver $driver;
    private InMemoryMetricsCollector $metrics;
    private JobQueue $manager;

    protected function setUp(): void
    {
        $this->driver = new FaultyDriver();
        $this->metrics = new InMemoryMetricsCollector();
        $this->manager = new JobQueue($this->driver, telemetry: new QueueTelemetry(metrics: $this->metrics), backoff: new ZeroBackoff());
    }

    private function queueWithBrokenMetrics(): JobQueue
    {
        $metrics = $this->createStub(MetricsCollector::class);
        foreach (['increment', 'recordLatency', 'gauge'] as $operation) {
            $metrics->method($operation)->willThrowException(new \RuntimeException('collector unavailable'));
        }
        return new JobQueue($this->driver, telemetry: new QueueTelemetry(metrics: $metrics), backoff: new ZeroBackoff());
    }

    #[Test]
    public function noSuccessMetricRunsBeforeTheDriverSettlesTheDelivery(): void
    {
        $metrics = $this->createStub(MetricsCollector::class);
        $observations = [];
        $observe = function (string $name) use (&$observations): void {
            $observations[$name] = \count($this->driver->acknowledged);
        };
        $metrics->method('increment')->willReturnCallback($observe);
        $metrics->method('recordLatency')->willReturnCallback($observe);
        $queue = new JobQueue($this->driver, telemetry: new QueueTelemetry(metrics: $metrics));
        $queue->registerHandler(SampleJob::class, new ScriptedHandler());
        $queue->dispatch(new SampleJob());
        self::assertTrue($queue->processNext()?->success);
        self::assertSame(1, $observations['queue.job.handler_succeeded'] ?? null);
        self::assertSame(1, $observations['queue.job.duration'] ?? null);
    }

    #[Test]
    public function metricsCannotHideTheOriginalFailureOrBlockTheDeadLetter(): void
    {
        $queue = $this->queueWithBrokenMetrics();
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));
        $queue->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 0));
        $result = $queue->processNext();
        self::assertSame('boom #1', $result?->exception?->getMessage());
        self::assertCount(1, $this->driver->deadLettered);
        self::assertSame([], $this->driver->acknowledged);
    }

    #[Test]
    public function aFailedCounterDoesNotSuppressTheBatchGauge(): void
    {
        $metrics = $this->createMock(MetricsCollector::class);
        $metrics->expects(self::once())->method('increment')->with('queue.batch_dispatched')->willThrowException(new \RuntimeException());
        $metrics->expects(self::once())->method('gauge')->with('queue.batch_size', 2);
        $queue = new JobQueue($this->driver, telemetry: new QueueTelemetry(metrics: $metrics));
        $queue->dispatchBatch([new SampleJob(), new SampleJob()]);
        self::assertSame(2, $this->driver->size('default'));
    }

    #[Test]
    public function metricsCannotInterruptDispatchOrChangeTheAckOutcome(): void
    {
        $queue = $this->queueWithBrokenMetrics();
        $handler = new ScriptedHandler();
        $queue->registerHandler(SampleJob::class, $handler);
        $batch = $queue->dispatchBatch([new SampleJob()]);
        self::assertSame('ack_confirmed', $queue->processNext()?->ackStatus);
        self::assertSame([$batch->envelopes[0]->id->value], $this->driver->acknowledged);
        $this->driver->failAcknowledge = true;
        $queue->dispatch(new SampleJob());
        $uncertain = $queue->processNext('default');
        self::assertNotNull($uncertain);
        self::assertSame('ack_uncertain', $uncertain->ackStatus);
        self::assertSame('acknowledgement lost', $uncertain->exception?->getMessage());
        self::assertSame(2, $handler->calls);
    }

    #[Test]
    public function metricsCannotTurnASuccessfulRetryIntoADeadLetter(): void
    {
        $queue = $this->queueWithBrokenMetrics();
        $handler = new ScriptedHandler(failuresBeforeSuccess: 1);
        $queue->registerHandler(SampleJob::class, $handler);
        $queue->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 1));
        self::assertSame('not_attempted', $queue->processNext()?->ackStatus);
        self::assertSame(1, $this->driver->size('default'));
        self::assertSame('ack_confirmed', $queue->processNext('default')?->ackStatus);
        self::assertSame([], $this->driver->deadLettered);
        self::assertSame(2, $handler->calls);
    }

    #[Test]
    public function eitherSideCanRequireIsolatedFiberStorage(): void
    {
        foreach ([[true, false], [false, true], [true, true]] as [$queueStrict, $workerStrict]) {
            $queue = new JobQueue($this->driver, new QueueConfiguration(multiTenant: $queueStrict));
            try {
                $queue->verifyFiberContext($workerStrict, null);
                self::fail('strict mode was bypassed');
            } catch (InvalidConfigurationException $failure) {
                self::assertSame('context', $failure->setting);
            }
        }
    }

    #[Test]
    public function dispatchEnqueuesAPendingEnvelopeOnTheDefaultQueue(): void
    {
        $envelope = $this->manager->dispatch(new SampleJob());

        self::assertSame(JobStatus::Pending, $envelope->status);
        self::assertSame('default', $envelope->queueName);
        self::assertSame(1, $this->driver->size('default'));
    }

    #[Test]
    public function processNextReturnsNullWhenTheQueueIsEmpty(): void
    {
        self::assertNull($this->manager->processNext());
    }

    #[Test]
    public function successfulJobIsAcknowledged(): void
    {
        $handler = $this->handler();
        $this->manager->dispatch(new SampleJob());

        $result = $this->manager->processNext();

        self::assertTrue($result?->success);
        self::assertSame(1, $handler->calls);
        self::assertSame('ack_confirmed', $result->ackStatus);
        self::assertSame(1, self::counter($this->metrics, 'queue.job.ack_confirmed'));
        self::assertTrue($result->handlerSucceeded);
        self::assertCount(1, $this->driver->acknowledged);
        self::assertSame(1, self::counter($this->metrics, 'queue.job.completed'));
    }

    #[Test]
    public function aHandlerFailureNeverClaimsToHaveAcknowledgedTheJob(): void
    {
        $this->handler(failures: 1);
        $this->manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 0));
        $result = $this->manager->processNext();
        self::assertNotNull($result);
        self::assertFalse($result->handlerSucceeded);
        self::assertFalse($result->success);
        self::assertSame('not_attempted', $result->ackStatus);
        self::assertSame([], $this->driver->acknowledged);
    }

    #[Test]
    public function failingJobRunsMaxRetriesPlusOneTimesThenDeadLetters(): void
    {
        $handler = $this->handler(failures: PHP_INT_MAX);
        $this->manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 2));

        $this->drain();

        self::assertSame(3, $handler->calls);
        self::assertCount(1, $this->driver->deadLettered);
        self::assertSame('boom #3', $this->driver->deadLettered[0]->failReason);
        self::assertSame(JobStatus::DeadLetter, $this->driver->deadLettered[0]->status);
        self::assertSame(2, self::counter($this->metrics, 'queue.job.retried'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function permanentFailureSkipsRetriesAndKeepsTheRootCause(): void
    {
        $handler = $this->handler(failures: PHP_INT_MAX);
        $this->manager->addMiddleware(new RetryMiddleware(static fn(\Throwable $e): bool => false));
        $this->manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 5));

        $this->drain();

        self::assertSame(1, $handler->calls);
        self::assertCount(1, $this->driver->deadLettered);
        self::assertSame('boom #1', $this->driver->deadLettered[0]->failReason);
        self::assertSame(1, self::counter($this->metrics, 'queue.job.permanent_failure'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function missingHandlerGoesStraightToDeadLetter(): void
    {
        $this->manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 5));

        $result = $this->manager->processNext();

        self::assertFalse($result?->success);
        self::assertSame(0, $this->driver->size('default'));
        self::assertCount(1, $this->driver->deadLettered);
    }

    #[Test]
    public function quarantinedMessagesDoNotPutTheWorkerToSleepAndPollingIsBounded(): void
    {
        $this->driver->popError = \KaririCode\Queue\Exception\PopFailedException::onQueue('default', \KaririCode\Queue\Exception\DecodeFailedException::stampNamesNotStrings());
        $this->driver->popFailures = 14;
        $this->manager->dispatch(new SampleJob());
        self::assertNotNull($this->manager->tryPop());
        self::assertSame(14, self::counter($this->metrics, 'queue.driver.pop_error'));

        $this->driver->popFailures = 33;
        self::assertNull($this->manager->tryPop());
        self::assertSame(1, $this->driver->popFailures);
    }

    #[Test]
    public function popFailureIsReportedAsNoWorkInsteadOfThrowing(): void
    {
        $handler = $this->handler();
        $this->manager->dispatch(new SampleJob());
        $this->driver->popFailures = 1;

        self::assertNull($this->manager->processNext());
        self::assertSame(1, self::counter($this->metrics, 'queue.driver.pop_error'));
        self::assertTrue($this->manager->processNext()?->success);
        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function acknowledgementFailureNeverRerunsASuccessfulJob(): void
    {
        $handler = $this->handler();
        $this->manager->dispatch(new SampleJob());
        $this->driver->failAcknowledge = true;

        $result = $this->manager->processNext();

        self::assertFalse($result?->success);
        self::assertTrue($result->handlerSucceeded);
        self::assertSame('ack_uncertain', $result->ackStatus);
        self::assertSame(1, self::counter($this->metrics, 'queue.job.ack_uncertain'));
        self::assertSame(1, self::counter($this->metrics, 'queue.job.handler_succeeded'));
        self::assertSame(0, self::counter($this->metrics, 'queue.job.completed'));
        self::assertSame(1, $handler->calls);
        self::assertSame(0, $this->driver->size('default'));
        self::assertSame(1, self::counter($this->metrics, 'queue.driver.ack_error'));
    }

    #[Test]
    public function deadLetterFailureDoesNotEscapeProcessNext(): void
    {
        $this->handler(failures: PHP_INT_MAX);
        $this->manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 0));
        $this->driver->failDeadLetter = true;

        $result = $this->manager->processNext();

        self::assertFalse($result?->success);
        self::assertSame(1, self::counter($this->metrics, 'queue.driver.dead_letter_error'));
        self::assertSame(0, self::counter($this->metrics, 'queue.job.dead_letter'));
    }

    #[Test]
    public function retryPushFailureFallsBackToDeadLetter(): void
    {
        $this->handler(failures: PHP_INT_MAX);
        $this->manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 3));
        $this->driver->pushError = new \RuntimeException('backend unavailable');

        $this->manager->processNext();

        self::assertSame(1, self::counter($this->metrics, 'queue.driver.push_error'));
        self::assertSame(0, self::counter($this->metrics, 'queue.job.retried'));
        self::assertCount(1, $this->driver->deadLettered);
    }

    #[Test]
    public function firstMiddlewareAddedIsTheOutermost(): void
    {
        $trace = [];
        $this->handler(onHandle: static function () use (&$trace): void {
            $trace[] = 'handler';
        });
        $this->manager->addMiddleware($this->tracer('a', $trace));
        $this->manager->addMiddleware($this->tracer('b', $trace));
        $this->manager->dispatch(new SampleJob());

        $this->manager->processNext();

        self::assertSame(['a:before', 'b:before', 'handler', 'b:after', 'a:after'], $trace);
    }

    #[Test]
    public function dispatchWrapsForeignDriverErrors(): void
    {
        $this->driver->pushError = new \RuntimeException('connection refused');

        $this->expectException(DriverFailureException::class);
        $this->manager->dispatch(new SampleJob());
    }

    #[Test]
    public function dispatchDoesNotWrapDriverExceptionsTwice(): void
    {
        $original = PushFailedException::onQueue('default', new \RuntimeException('down'));
        $this->driver->pushError = $original;

        try {
            $this->manager->dispatch(new SampleJob());
            self::fail('DriverFailureException expected');
        } catch (DriverFailureException $caught) {
            self::assertSame($original, $caught);
        }
    }

    #[Test]
    public function lifecycleEventsFollowTheJob(): void
    {
        $events = new RecordingEvents();
        $manager = new JobQueue($this->driver, telemetry: new QueueTelemetry(metrics: $this->metrics, events: $events), backoff: new ZeroBackoff());
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));
        $manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 1));

        while ($manager->processNext() !== null) {
        }

        self::assertSame(['dispatched', 'failed', 'retried:0', 'processed'], $events->calls);
    }

    /** ADR-018: a rate limit says when to come back, and the retry waits that long. */
    #[Test]
    public function aRateLimitedJobIsRetriedNoSoonerThanItsDelay(): void
    {
        $events = new RecordingEvents();
        $manager = new JobQueue($this->driver, telemetry: new QueueTelemetry(metrics: $this->metrics, events: $events), backoff: new ZeroBackoff());
        $calls = 0;
        $manager->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function () use (&$calls): void {
            if (++$calls === 1) {
                throw new class ('quota used up') extends \RuntimeException implements ResourceExhausted {
                    public ?int $retryAfterSeconds = 30;
                };
            }
        }));
        $manager->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 1));

        $manager->processNext();

        self::assertSame(['dispatched', 'failed', 'retried:30'], $events->calls);
    }

    #[Test]
    public function failingListenerNeverAffectsTheJob(): void
    {
        $manager = new JobQueue($this->driver, telemetry: new QueueTelemetry(metrics: $this->metrics, events: new RecordingEvents(explode: true)), backoff: new ZeroBackoff());
        $manager->registerHandler(SampleJob::class, new ScriptedHandler());
        $manager->dispatch(new SampleJob());

        self::assertTrue($manager->processNext()?->success);
        self::assertSame(2, self::counter($this->metrics, 'queue.events.listener_error'));
        self::assertSame(0, $this->driver->size('default'));
    }

    #[Test]
    public function dispatchUsesTheConfiguredDefaults(): void
    {
        $manager = new JobQueue($this->driver, config: new QueueConfiguration(
            name: 'mail',
            defaultPriority: JobPriority::High,
            defaultMaxRetries: 7,
        ));

        $envelope = $manager->dispatch(new SampleJob());

        self::assertSame('mail', $envelope->queueName);
        self::assertSame(JobPriority::High, $envelope->priority);
        self::assertSame(7, $envelope->maxRetries);
        self::assertSame(1, $this->driver->size('mail'));
    }

    #[Test]
    public function explicitArgumentsOverrideTheConfiguredDefaults(): void
    {
        $manager = new JobQueue($this->driver, config: new QueueConfiguration(defaultPriority: JobPriority::High, defaultMaxRetries: 7));

        $envelope = $manager->dispatch(new SampleJob(), new DispatchOptions(queue: 'reports', priority: JobPriority::Low, maxRetries: 0));

        self::assertSame('reports', $envelope->queueName);
        self::assertSame(JobPriority::Low, $envelope->priority);
        self::assertSame(0, $envelope->maxRetries);
    }

    private function handler(int $failures = 0, ?\Closure $onHandle = null): ScriptedHandler
    {
        $handler = new ScriptedHandler($failures, $onHandle);
        $this->manager->registerHandler(SampleJob::class, $handler);

        return $handler;
    }

    private function drain(): void
    {
        for ($guard = 0; $guard < 100 && $this->manager->processNext() !== null; ++$guard) {
        }
    }

    /**
     * @param list<string> $trace
     */
    private function tracer(string $name, array &$trace): JobMiddleware
    {
        $record = static function (string $step) use (&$trace): void {
            $trace[] = $step;
        };

        return new class ($name, $record) implements JobMiddleware {
            /** @param \Closure(string): void $record */
            public function __construct(private readonly string $name, private readonly \Closure $record) {}

            public function process(JobEnvelope $envelope, callable $next): void
            {
                ($this->record)($this->name . ':before');
                $next($envelope);
                ($this->record)($this->name . ':after');
            }
        };
    }
}
