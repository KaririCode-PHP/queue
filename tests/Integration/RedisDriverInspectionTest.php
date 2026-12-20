<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\Driver\RedisDriverOptions;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Tests\Fixture\RequiresProgress;
use KaririCode\Queue\Tests\Unit\Core\Driver\QueueInspectorContractTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * The inspector contract against a real Redis: the Lua scripts, the batch
 * hash in the queue's slot and the dead-letter list.
 */
#[CoversClass(RedisDriver::class)]
#[CoversClass(BatchProgress::class)]
#[CoversClass(QueueStatus::class)]
final class RedisDriverInspectionTest extends QueueInspectorContractTestCase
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
        $this->prefix = 'kc_inspect_' . bin2hex(random_bytes(4)) . ':';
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

    #[\Override]
    protected function newDriver(): QueueDriver
    {
        return new RedisDriver($this->redis, options: new RedisDriverOptions(prefix: $this->prefix));
    }

    #[Test]
    public function batchRecordsExpire(): void
    {
        $driver = new RedisDriver($this->redis, options: new RedisDriverOptions(prefix: $this->prefix, batchTtlSeconds: 120));
        $driver->pushBatch('q', [new \KaririCode\Queue\Core\JobEnvelope(job: new \KaririCode\Queue\Tests\Fixture\SampleJob(), id: \KaririCode\Queue\Core\JobIdentifier::at(new \DateTimeImmutable()), createdAt: new \DateTimeImmutable(), batchId: 'b-ttl')]);

        $ttl = $this->redis->ttl($this->prefix . '{q}:batch:b-ttl');

        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(120, $ttl);
    }

    #[Test]
    public function theDispatchContextSurvivesTheStore(): void
    {
        $storage = new \KaririCode\Queue\Tests\Fixture\InMemoryContextStorage();
        $storage->store(\KaririCode\Queue\Tests\Fixture\CurrentTrace::class, new \KaririCode\Queue\Tests\Fixture\CurrentTrace('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'));
        $driver = $this->newDriver();
        $queue = new \KaririCode\Queue\Core\JobQueue($driver, telemetry: new \KaririCode\Queue\ValueObject\QueueTelemetry(
            propagator: new \KaririCode\Queue\Tests\Fixture\TraceHeaderPropagator($storage),
        ));

        $envelope = $queue->dispatch(new \KaririCode\Queue\Tests\Fixture\SampleJob());

        self::assertSame(
            ['traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'],
            $driver->find((string) $envelope->queueName, $envelope->id->value)?->context,
        );
    }
}
