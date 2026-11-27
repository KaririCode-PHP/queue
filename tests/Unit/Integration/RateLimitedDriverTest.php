<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Integration;

use KaririCode\AsyncPrimitives\Monitor\InMemoryMetricsCollector;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Integration\RateLimitedDriver;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\StubRateLimiter;
use PHPUnit\Framework\TestCase;

final class RateLimitedDriverTest extends TestCase
{
    use ReadsMetrics;

    public function testDeniedTokenLeavesTheJobQueuedAndUntouched(): void
    {
        $inner = new FaultyDriver();
        $metrics = new InMemoryMetricsCollector();
        $limiter = new StubRateLimiter(allow: false);
        $manager = new JobQueue(new RateLimitedDriver($inner, $limiter, metrics: $metrics));
        $handler = new ScriptedHandler();
        $manager->registerHandler(SampleJob::class, $handler);
        $manager->dispatch(new SampleJob());

        self::assertNull($manager->processNext());
        self::assertSame(0, $handler->calls);
        self::assertSame(1, $inner->size('default'));
        self::assertSame(1, self::counter($metrics, 'queue.rate_limited'));

        $limiter->allow = true;
        $result = $manager->processNext();

        self::assertTrue($result?->success);
        self::assertSame(1, $handler->envelopes[0]->attempts, 'throttling must not consume attempts');
    }

    public function testTokenKeyIsScopedPerQueue(): void
    {
        $limiter = new StubRateLimiter();
        $driver = new RateLimitedDriver(new FaultyDriver(), $limiter, keyPrefix: 'tenant-7:');

        $driver->pop('emails');

        self::assertSame(['tenant-7:emails'], $limiter->keys);
    }

    public function testDelegatesEverythingElseToTheInnerDriver(): void
    {
        $inner = new FaultyDriver();
        $driver = new RateLimitedDriver($inner, new StubRateLimiter());
        $manager = new JobQueue($driver);
        $manager->dispatch(new SampleJob());

        self::assertSame('faulty+rate-limited', $driver->name);
        self::assertSame($inner->supports(DriverCapability::Priority), $driver->supports(DriverCapability::Priority));
        self::assertSame(1, $driver->size('default'));
        self::assertSame(1, $driver->flush('default'));
    }
}
