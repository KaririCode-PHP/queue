<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Integration;

use KaririCode\AsyncPrimitives\Contract\MetricsCollector;
use KaririCode\AsyncPrimitives\Core\Monitor\InMemoryMetricsCollector;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Integration\RateLimitedDriver;
use KaririCode\Queue\Tests\Fixture\FaultyDriver;
use KaririCode\Queue\Tests\Fixture\ReadsContractDefaults;
use KaririCode\Queue\Tests\Fixture\ReadsMetrics;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use KaririCode\Queue\Tests\Fixture\StubRateLimiter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateLimitedDriver::class)]
final class RateLimitedDriverTest extends TestCase
{
    use ReadsContractDefaults;
    use ReadsMetrics;

    #[Test]
    #[Group('fail-closed')]
    public function collectorFailurePreservesRateLimitDenial(): void
    {
        $metrics = $this->createMock(MetricsCollector::class);
        $metrics->expects(self::once())->method('increment')->with('queue.rate_limited')->willThrowException(new \RuntimeException());
        $inner = new FaultyDriver();
        $driver = new RateLimitedDriver($inner, new StubRateLimiter(allow: false), metrics: $metrics);
        (new JobQueue($driver))->dispatch(new SampleJob());
        self::assertNull($driver->pop('default'));
        self::assertSame(1, $inner->size('default'));
    }

    #[Test]
    public function deniedTokenLeavesTheJobQueuedAndUntouched(): void
    {
        $inner = new FaultyDriver();
        $metrics = new InMemoryMetricsCollector();
        $limiter = new StubRateLimiter(allow: false);
        $manager = new JobQueue(new RateLimitedDriver($inner, $limiter, metrics: $metrics));
        $handler = new ScriptedHandler();
        $manager->registerHandler(SampleJob::class, $handler);
        $manager->dispatch(new SampleJob());

        $throttled = $manager->processNext();
        self::assertNull($throttled);
        self::assertSame(0, $handler->calls);
        self::assertSame(1, $inner->size('default'));
        self::assertSame(1, self::counter($metrics, 'queue.rate_limited'));

        $limiter->allow = true;
        $result = $manager->processNext();

        self::assertTrue($result?->success);
        self::assertSame(1, $handler->envelopes[0]->attempts, 'throttling must not consume attempts');
    }

    #[Test]
    public function tokenKeyIsScopedPerQueue(): void
    {
        $limiter = new StubRateLimiter();
        $driver = new RateLimitedDriver(new FaultyDriver(), $limiter, keyPrefix: 'tenant-7:');

        $driver->pop('emails');

        self::assertSame(['tenant-7:emails'], $limiter->keys);
    }

    #[Test]
    public function delegatesEverythingElseToTheInnerDriver(): void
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

    #[Test]
    public function everythingButPopGoesStraightToTheInnerDriver(): void
    {
        $inner = new MemoryDriver();
        $driver = new RateLimitedDriver($inner, new StubRateLimiter(allow: false));
        $queue = new JobQueue($driver);
        $single = $queue->dispatch(new SampleJob('single'));
        $batch = $queue->dispatchBatch([new SampleJob('member')]);

        self::assertSame(2, $driver->size('default'));
        self::assertSame($inner->supports(DriverCapability::Priority), $driver->supports(DriverCapability::Priority));
        self::assertSame('memory+rate-limited', $driver->name);
        self::assertSame($inner->clock, $driver->clock);
        self::assertCount(2, $driver->peek('default'));
        self::assertSame($single->id->value, $driver->find('default', $single->id->value)?->id->value);
        self::assertSame(1, $driver->batch('default', $batch->id)?->total);
        self::assertSame(2, $driver->status('default')->pending);
        self::assertTrue($driver->move($single->id->value, 'default', 'other'));
        self::assertTrue($driver->remove('default', $batch->envelopes[0]->id->value));
        self::assertNull($driver->pop('default'), 'the limiter still says no');

        $reserved = $inner->pop('other');
        self::assertNotNull($reserved);
        $driver->fail('other', $reserved, 'boom');
        self::assertCount(1, $driver->failed('other'));
        self::assertTrue($driver->retryFailed('other', $single->id->value));
        $again = $inner->pop('other');
        self::assertNotNull($again);
        $driver->acknowledge('other', $again);
        self::assertNull($driver->find('other', $single->id->value), 'acknowledged');
        self::assertSame(0, $driver->flush('other'));
    }

    #[Test]
    public function optionalArgumentsKeepTheContractsDefaults(): void
    {
        $inner = new MemoryDriver();
        $driver = new RateLimitedDriver($inner, new StubRateLimiter(allow: true));
        $queue = new JobQueue($driver);

        for ($i = 0; $i < 52; ++$i) {
            $queue->dispatch(new SampleJob("job-{$i}"));
        }

        self::assertSame(self::optionalArguments(), self::optionalArguments(RateLimitedDriver::class));
        self::assertCount(50, $driver->peek('default'), 'the inner driver got the default page size');

        for ($i = 0; $i < 52; ++$i) {
            $popped = $driver->pop('default');
            self::assertNotNull($popped);
            $driver->fail('default', $popped, 'boom');
        }

        self::assertCount(50, $driver->failed('default'));
    }
}
