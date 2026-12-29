<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Provider;

use KaririCode\AsyncPrimitives\Contract\BackoffStrategy;
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\AsyncPrimitives\Core\Retry\FixedBackoff;
use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Contract\QueueInspector;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\Core\Worker\WorkerPool;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\Tests\Fixture\ArrayContainer;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\ValueObject\QueueTelemetry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueServiceProvider::class)]
final class ServiceProviderContractTest extends TestCase
{
    use RequiresProgress;

    use ReadsMetrics;

    #[Test]
    public function implementsTheContractProvider(): void
    {
        self::assertInstanceOf(ServiceProvider::class, new QueueServiceProvider());
    }

    #[Test]
    public function registerOnlyBinds(): void
    {
        $container = new ArrayContainer();

        (new QueueServiceProvider())->register($container);

        self::assertSame(0, $container->resolutions);
        self::assertTrue($container->has(JobQueue::class));
        self::assertTrue($container->has(QueueWorker::class));
        self::assertTrue($container->has(WorkerPool::class));
    }

    #[Test]
    public function theManagerUsesTheBoundDriverAndTheProviderConfiguration(): void
    {
        $container = new ArrayContainer();
        $driver = new MemoryDriver();
        $container->instance(QueueDriver::class, $driver);
        (new QueueServiceProvider(new QueueConfiguration(name: 'mail')))->register($container);

        $manager = $container->get(JobQueue::class);
        self::assertInstanceOf(JobQueue::class, $manager);
        self::assertSame($manager, $container->get(JobQueue::class));

        $envelope = $manager->dispatch(new SampleJob());

        self::assertSame('mail', $envelope->queueName);
        self::assertSame(1, $driver->size('mail'));
    }

    /** @return iterable<string, array{class-string}> */
    public static function collaborators(): iterable
    {
        yield 'driver' => [QueueDriver::class];
        yield 'configuration' => [QueueConfiguration::class];
        yield 'telemetry' => [QueueTelemetry::class];
        yield 'backoff' => [BackoffStrategy::class];
    }

    /** @param class-string $id */
    #[Test]
    #[DataProvider('collaborators')]
    #[Group('fail-closed')]
    public function anEntryOfAnotherTypeIsRefusedInsteadOfReplacedByADefault(string $id): void
    {
        $container = new ArrayContainer();
        (new QueueServiceProvider())->register($container);
        $container->instance($id, new \stdClass());

        try {
            $container->get(JobQueue::class);
            self::fail('A queue was built without the entry the application bound.');
        } catch (\Throwable $refused) {
            self::assertInstanceOf(InvalidConfigurationException::class, $refused);
            self::assertSame($id, $refused->setting);
            self::assertSame('stdClass', $refused->givenType);
        }
    }

    #[Test]
    public function workersAreBuiltPerResolutionAndThePoolIsShared(): void
    {
        $container = new ArrayContainer();
        (new QueueServiceProvider())->register($container);

        self::assertNotSame($container->get(QueueWorker::class), $container->get(QueueWorker::class));
        self::assertSame($container->get(WorkerPool::class), $container->get(WorkerPool::class));
    }

    #[Test]
    public function theInspectorIsTheQueueDriverAndBootDoesNothing(): void
    {
        $container = new ArrayContainer();
        $driver = new MemoryDriver();
        $container->instance(QueueDriver::class, $driver);
        $provider = new QueueServiceProvider();
        $provider->register($container);
        $provider->boot();

        self::assertSame(0, $container->resolutions);
        self::assertSame($driver, $container->get(QueueInspector::class));
    }

    #[Test]
    public function theStaticFactoriesBuildWorkersAPoolAndAQueueWithoutLogging(): void
    {
        $queue = QueueServiceProvider::create(config: new QueueConfiguration(name: 'mail'));
        $worker = QueueServiceProvider::createWorker($queue, new QueueConfiguration(name: 'mail'));

        self::assertSame(0, QueueServiceProvider::createPool()->workerCount);
        self::assertFalse($worker->isRunning());
        self::assertSame('mail', $queue->dispatch(new SampleJob())->queueName);
        self::assertSame(1, $queue->driver->size('mail'));
    }

    #[Test]
    public function theWorkerRunsTheBoundQueueWithItsHandlers(): void
    {
        $container = new ArrayContainer();
        $container->instance(QueueDriver::class, new MemoryDriver());
        (new QueueServiceProvider())->register($container);
        $queue = $container->get(JobQueue::class);
        self::assertInstanceOf(JobQueue::class, $queue);
        $handler = new ScriptedHandler();
        $queue->registerHandler(SampleJob::class, $handler);
        $queue->dispatch(new SampleJob());

        $worker = $container->get(QueueWorker::class);
        self::assertInstanceOf(QueueWorker::class, $worker);
        $worker->run(maxJobs: 1);

        self::assertSame(1, $handler->calls, 'the handler registered on the bound queue ran');
    }

    #[Test]
    public function createKeepsTheTelemetryAndTheBackoffItIsGiven(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $queue = QueueServiceProvider::create(telemetry: new QueueTelemetry(metrics: $metrics), backoff: new FixedBackoff(3000));
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(failuresBeforeSuccess: 1));
        $envelope = $queue->dispatch(new SampleJob(), new DispatchOptions(maxRetries: 1));

        $queue->processNext();

        self::assertSame([1, 1], [self::counter($metrics, 'queue.dispatched'), self::counter($metrics, 'queue.job.retried')]);
        self::assertSame(3, $queue->driver->find('default', $envelope->id->value)?->delaySeconds);
    }

    #[Test]
    public function createClassifiesFailuresAndTimesJobs(): void
    {
        $metrics = new InMemoryMetricsCollector();
        $queue = QueueServiceProvider::create(config: new QueueConfiguration(jobTimeoutSeconds: 0.01), telemetry: new QueueTelemetry(metrics: $metrics));
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function (JobEnvelope $envelope): void {
            if ($envelope->job instanceof SampleJob && $envelope->job->payload === 'bug') {
                throw new \LogicException('a bug, not an outage');
            }
            usleep(20_000);
        }));
        $queue->dispatch(new SampleJob('bug'));
        $queue->dispatch(new SampleJob('slow'));

        $queue->processNext();
        (new \Fiber(static fn() => $queue->processNext()))->start(); // in a fiber the timeout cannot interrupt: it counts the overrun

        self::assertSame(1, $queue->status()->failed, 'a LogicException is permanent: dead-lettered with retries left');
        self::assertSame(1, self::counter($metrics, 'queue.job.permanent_failure'));
        self::assertSame(1, self::counter($metrics, 'queue.job.timeout_overrun'));
    }
}
