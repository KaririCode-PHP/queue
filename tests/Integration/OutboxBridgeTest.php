<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Queue\Contract\Inbox;
use KaririCode\Queue\Core\Driver\RedisDriver;
use KaririCode\Queue\Core\Driver\RedisDriverOptions;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\Exception\TransactionFailedException;
use KaririCode\Queue\Integration\OutboxConsumer;
use KaririCode\Queue\Integration\OutboxJob;
use KaririCode\Queue\Integration\OutboxPublisher;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\ValueObject\DispatchOptions;
use KaririCode\Queue\ValueObject\InboxKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OutboxPublisher::class)]
#[CoversClass(OutboxJob::class)]
#[CoversClass(OutboxConsumer::class)]
final class OutboxBridgeTest extends TestCase
{
    private const string JSON = '{"eventId":"e1","eventType":"paid","tenantId":"A","correlationId":"c1","queue":"untrusted"}';
    private \Redis $redis;
    private string $prefix;
    private RedisDriver $driver;

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            self::markTestSkipped('requires ext-redis');
        }
        $this->redis = new \Redis();
        $this->prefix = 'outbox_test_' . bin2hex(random_bytes(8)) . ':';
        try {
            $this->redis->connect((string) (getenv('REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('REDIS_PORT') ?: 6379), 1.0);
        } catch (\RedisException) {
            self::markTestSkipped('requires Redis');
        }
        $this->driver = new RedisDriver($this->redis, new JsonJobSerializer([OutboxJob::class]), new RedisDriverOptions(prefix: $this->prefix));
    }

    protected function tearDown(): void
    {
        if (isset($this->redis) && $this->redis->isConnected()) {
            $keys = $this->redis->keys($this->prefix . '*');
            if (is_array($keys) && $keys !== []) {
                $this->redis->del($keys);
            }
        }
    }

    private function publisher(): OutboxPublisher
    {
        return new OutboxPublisher($this->driver, ['paid' => new DispatchOptions(queue: 'billing', maxRetries: 0)]);
    }

    #[Test]
    public function whitespaceCannotNameAnEventRoute(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        new OutboxPublisher($this->driver, [" \t " => new DispatchOptions(queue: 'billing')]);
    }

    #[Test]
    public function aForeignJobCannotUseAnAuthenticatedOutboxEnvelope(): void
    {
        $this->publisher()->publish('e1', 'paid', self::JSON);
        $envelope = $this->driver->pop('billing');
        self::assertNotNull($envelope);
        $inbox = $this->createMock(Inbox::class);
        $inbox->expects(self::never())->method('once');
        $consumer = new OutboxConsumer($inbox, 'ledger', ['paid' => static function (OutboxJob $job): void {}]);
        $this->expectException(PermanentFailureException::class);
        $consumer->handle(new SampleJob(), $envelope);
    }

    #[Test]
    public function redisAcceptanceCanRepeatButTheEffectCommitsOnce(): void
    {
        $publish = $this->publisher()->publish(...);
        $publish('e1', 'paid', self::JSON);
        $publish('e1', 'paid', self::JSON);
        self::assertSame(0, $this->driver->size('untrusted'));
        $pending = $this->driver->peek('billing');
        self::assertCount(2, $pending);
        self::assertNotSame($pending[0]->id->value, $pending[1]->id->value);
        self::assertSame(0, $pending[0]->maxRetries);
        self::assertSame(['tenant_id' => 'A', 'correlation_id' => 'c1'], $pending[0]->context);
        $inbox = new class implements Inbox {
            public ?InboxKey $key = null;

            public function once(InboxKey $key, \Closure $effect): bool
            {
                if ($this->key == $key) {
                    return false;
                }
                $effect();
                $this->key = $key;
                return true;
            }
        };
        $payloads = [];
        $consumer = new OutboxConsumer($inbox, 'projection', ['paid' => static function (OutboxJob $job) use (&$payloads): void {
            $payloads[] = $job->payload;
        }]);
        $queue = new JobQueue($this->driver);
        $queue->registerHandler(OutboxJob::class, $consumer);
        $first = $queue->processNext('billing');
        $second = $queue->processNext('billing');
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertTrue($first->success);
        self::assertTrue($second->success);
        self::assertNull($queue->processNext('billing'));
        self::assertSame([self::JSON], $payloads);
        self::assertEquals(new InboxKey('A', 'projection', 'paid', 'e1'), $inbox->key);
    }

    #[Test]
    public function failureReachesRelayAndLaterTenantUsesItsOwnHeaders(): void
    {
        $publisher = $this->publisher();
        $key = $this->prefix . '{billing}:ready';
        $this->redis->set($key, 'fault');
        try {
            $publisher->publish('e1', 'paid', self::JSON);
            self::fail('relay would mark published');
        } catch (TransactionFailedException $failure) {
            self::assertStringContainsString('WRONGTYPE', $failure->redisError);
        }
        $this->redis->del($key);
        $publisher->publish('e2', 'paid', str_replace(['e1', 'A', 'c1'], ['e2', 'B', 'c2'], self::JSON));
        self::assertSame(['tenant_id' => 'B', 'correlation_id' => 'c2'], $this->driver->pop('billing')?->context);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidRows(): iterable
    {
        yield 'unknown route with matching payload' => ['e1', 'refund', str_replace('paid', 'refund', self::JSON)];
        yield 'unknown route' => ['e1', 'refund', self::JSON];
        yield 'invalid JSON' => ['e1', 'paid', '{'];
        yield 'array' => ['e1', 'paid', '[]'];
        yield 'missing fields' => ['e1', 'paid', '{}'];
        yield 'identity' => ['e2', 'paid', self::JSON];
        yield 'type' => ['e1', 'paid', str_replace('paid', 'other', self::JSON)];
        yield 'blank tenant' => ['e1', 'paid', str_replace('"A"', '"  "', self::JSON)];
        yield 'numeric tenant' => ['e1', 'paid', str_replace('"A"', '42', self::JSON)];
        yield 'missing correlation' => ['e1', 'paid', str_replace('correlationId', 'other', self::JSON)];
    }

    #[Test]
    #[DataProvider('invalidRows')]
    #[Group('fail-closed')]
    public function badRowsCannotBePublished(string $id, string $type, string $payload): void
    {
        try {
            $this->publisher()->publish($id, $type, $payload);
            self::fail('invalid publication');
        } catch (DecodeFailedException) {
            self::assertSame(0, $this->driver->size('billing'));
        }
    }

    #[Test]
    public function noWhitespaceDestination(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        new OutboxPublisher($this->driver, ['paid' => new DispatchOptions(queue: '   ')]);
    }

    #[Test]
    public function noImplicitDefaultQueue(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        new OutboxPublisher($this->driver, ['paid' => new DispatchOptions()]);
    }

    #[Test]
    public function emptyRoutingTableIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        new OutboxPublisher($this->driver, []);
    }

    #[Test]
    #[Group('fail-closed')]
    public function wrongEnvelopeOrMissingConsumerRouteCannotReachInbox(): void
    {
        $inbox = $this->createMock(Inbox::class);
        $inbox->expects(self::never())->method('once');
        $job = new OutboxJob('e1', 'paid', self::JSON);
        $queue = new JobQueue($this->driver);
        $envelope = $queue->dispatch($job);
        foreach (['paid', 'refund'] as $route) {
            $consumer = new OutboxConsumer($inbox, 'ledger', [$route => static function (OutboxJob $job): void {}]);
            try {
                $consumer->handle($job, $envelope);
                self::fail('invalid envelope');
            } catch (PermanentFailureException $failure) {
                self::assertSame($envelope->id->value, $failure->jobId);
            }
        }
    }

    #[Test]
    public function noConsumerWithoutAStableName(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        new OutboxConsumer($this->createStub(Inbox::class), ' ', ['paid' => static function (OutboxJob $job): void {}]);
    }

    #[Test]
    public function emptyEffectsAreInvalid(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        new OutboxConsumer($this->createStub(Inbox::class), 'ledger', []);
    }

    #[Test]
    #[Group('fail-closed')]
    public function rejectForeignCorrelationEvenWhenTenantMatches(): void
    {
        $this->publisher()->publish('e1', 'paid', self::JSON);
        $envelope = $this->driver->pop('billing');
        self::assertNotNull($envelope);
        $job = new OutboxJob('e1', 'paid', str_replace('c1', 'c2', self::JSON));
        $inbox = $this->createMock(Inbox::class);
        $inbox->expects(self::never())->method('once');
        $consumer = new OutboxConsumer($inbox, 'ledger', ['paid' => static function (OutboxJob $job): void {}]);
        $this->expectException(PermanentFailureException::class);
        $consumer->handle($job, $envelope);
    }
}
