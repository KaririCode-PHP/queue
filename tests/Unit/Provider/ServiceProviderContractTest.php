<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Provider;

use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Driver\MemoryDriver;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\Tests\Fixture\ArrayContainer;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use KaririCode\Queue\Worker\QueueWorker;
use KaririCode\Queue\Worker\WorkerPool;
use PHPUnit\Framework\TestCase;

final class ServiceProviderContractTest extends TestCase
{
    public function testImplementsTheContractProvider(): void
    {
        self::assertInstanceOf(ServiceProvider::class, new QueueServiceProvider());
    }

    public function testRegisterOnlyBinds(): void
    {
        $container = new ArrayContainer();

        (new QueueServiceProvider())->register($container);

        self::assertSame(0, $container->resolutions);
        self::assertTrue($container->has(JobQueue::class));
        self::assertTrue($container->has(QueueWorker::class));
        self::assertTrue($container->has(WorkerPool::class));
    }

    public function testTheManagerUsesTheBoundDriverAndTheProviderConfiguration(): void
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

    public function testWorkersAreBuiltPerResolutionAndThePoolIsShared(): void
    {
        $container = new ArrayContainer();
        (new QueueServiceProvider())->register($container);

        self::assertNotSame($container->get(QueueWorker::class), $container->get(QueueWorker::class));
        self::assertSame($container->get(WorkerPool::class), $container->get(WorkerPool::class));
    }
}
