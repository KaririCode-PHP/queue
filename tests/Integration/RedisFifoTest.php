<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\Driver\RedisDriverOptions;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifierSequence;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Tests\Fixture\ManualClock;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FIFO within one priority when every job lands in the same millisecond:
 * Redis breaks the score tie by job ID, so the IDs must follow dispatch order
 * (ADR-015). The clock never moves here, unlike the driver's FIFO test.
 */
#[CoversClass(RedisDriver::class)]
#[CoversClass(JobIdentifierSequence::class)]
final class RedisFifoTest extends TestCase
{
    use RequiresProgress;

    private \Redis $redis;

    private string $prefix;

    #[\Override]
    protected function setUp(): void
    {
        if (!\extension_loaded('redis')) {
            self::markTestSkipped('ext-redis is not installed');
        }
        $this->redis = new \Redis();
        try {
            $this->redis->connect((string) (getenv('REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('REDIS_PORT') ?: 6379), 1.0);
        } catch (\RedisException $exception) {
            self::markTestSkipped('Redis is not reachable: ' . $exception->getMessage());
        }
        $this->prefix = 'kc_fifo_' . bin2hex(random_bytes(4)) . ':';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!isset($this->redis, $this->prefix)) {
            return; // skipped before connecting
        }
        $keys = $this->redis->keys($this->prefix . '*');
        if (\is_array($keys) && $keys !== []) {
            $this->redis->del($keys);
        }
    }

    #[Test]
    public function jobsDispatchedInOneMillisecondRunInDispatchOrder(): void
    {
        $driver = $this->driver();
        $queue = new JobQueue($driver);
        $dispatched = [];
        for ($i = 0; $i < 20; ++$i) {
            $dispatched[] = $queue->dispatch(new SampleJob());
        }

        self::assertSame(self::ids($dispatched), $this->drain($driver, (string) $dispatched[0]->queueName));
    }

    #[Test]
    public function aBatchRunsInTheOrderItWasGiven(): void
    {
        $driver = $this->driver();
        $batch = (new JobQueue($driver))->dispatchBatch(array_map(static fn(int $i): SampleJob => new SampleJob(), range(1, 20)));

        self::assertSame(self::ids($batch->envelopes), $this->drain($driver, $batch->queue));
    }

    private function driver(): RedisDriver
    {
        return new RedisDriver($this->redis, options: new RedisDriverOptions(prefix: $this->prefix), clock: new ManualClock());
    }

    /**
     * @return list<string>
     */
    private function drain(RedisDriver $driver, string $queueName): array
    {
        $ids = [];
        while (($envelope = $driver->pop($queueName)) !== null) {
            $ids[] = $envelope->id->value;
        }

        return $ids;
    }

    /**
     * @param list<JobEnvelope> $envelopes
     * @return list<string>
     */
    private static function ids(array $envelopes): array
    {
        return array_map(static fn(JobEnvelope $envelope): string => $envelope->id->value, $envelopes);
    }
}
